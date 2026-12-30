<?php

namespace TotalCMS\Infrastructure\Diagnostics;

use Memcached;
use Redis;
use TotalCMS\Domain\Bundle\Service\BundleChecker;
use TotalCMS\Domain\Cache\Service\OPcacheService;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Domain\Mailer\Service\InkyStatus;
use TotalCMS\Domain\Mcp\Server\Service\McpConnectionChecker;
use TotalCMS\Domain\Media\Service\HeicConverter;
use TotalCMS\Domain\Media\Service\ImagickSupport;
use TotalCMS\Domain\Media\Service\VipsSupport;
use TotalCMS\Domain\Security\Request\ClientIpResolver;
use TotalCMS\Domain\Security\Request\CloudflareIpRanges;
use TotalCMS\Infrastructure\Filesystem\FileUtils;
use TotalCMS\Support\Config;
use TotalCMS\Support\Version;

/**
 * Run tests against the system to.
 */
class ServerChecker
{
	private const array REQUIRED_SOFTWARE = [
		'curl',
		'exif',
		'fileinfo',
		'gd',
		// 'intl',
		'json',
		'mbstring',
		'openssl',
		// Every collection's index is a SQLite table, and so are the job queue
		// (imports, automations, bulk mail) and the bulk mailer's send log.
		// Hosts commonly build the cron PHP without it while the web PHP has
		// it: then jobs:process fails every minute, and the CLI cannot list a
		// collection.
		'pdo_sqlite',
	];
	private const array OPTIONAL_SOFTWARE = [
		'intl',
		'imagick',
		'vips',
		'opcache',
		'apcu',
		'redis',
		'memcached',
	];
	private const string PHP_VERSION = '8.4.1';

	public function __construct(
		private readonly BundleChecker $bundleChecker,
		private readonly Config $config,
		private readonly LicenseValidator $licenseValidator,
		private readonly OPcacheService $opcacheService,
		private readonly McpConnectionChecker $mcpChecker,
		private readonly ClientIpResolver $clientIpResolver,
		private readonly InkyStatus $inky,
	) {
	}

	/**
	 * @SuppressWarnings("PHPMD.Superglobals")
	 *
	 * @return array<string,mixed>
	 * */
	public function serverInfo(): array
	{
		// Get the server information
		$info = [
			'Total CMS Version'  => $this->getVersion(),
			'PHP Version'        => PHP_VERSION,
			// The SAPI is the first thing worth knowing when a header goes
			// missing: `cgi-fcgi` drops the Authorization header unless the
			// vhost passes it explicitly, which silently turns every
			// Bearer-authenticated MCP/API client anonymous. Switching a cPanel
			// domain to PHP-FPM changes this to `fpm-fcgi` and usually fixes it.
			'PHP SAPI'           => PHP_SAPI,
			'Operating System'   => PHP_OS,
			// The two $_SERVER rows below are only known to a web request. The
			// CLI (`tcms check`) leaves them out rather than print "Unknown".
			'Web Server'         => $_SERVER['SERVER_SOFTWARE'] ?? null,
			'Domain'             => $this->config->domain,
			'Document Root'      => $_SERVER['DOCUMENT_ROOT'] ?? null,
			'Max POST Size'      => ini_get('post_max_size'),
			'Max Upload Size'    => ini_get('upload_max_filesize'),
			'Max Execution Time' => ini_get('max_execution_time'),
			'Memory Limit'       => ini_get('memory_limit'),
			'Timezone'           => date_default_timezone_get(),
			'Total Space'        => $this->totalspace(),
			'Free Space'         => $this->freespace(),
			// @phpstan-ignore argument.type
			'Locale' => setlocale(LC_ALL, 0),
		];

		// Add session-specific information
		$info = array_merge($info, $this->getSessionInfo());

		// Add cache-specific information
		$info = array_merge($info, $this->getCacheInfo());

		// Add GD-specific information
		$info = array_merge($info, $this->getGDInfo());

		// Add HEIC/HEIF conversion capability (real decode probe)
		$info = array_merge($info, $this->getHeicInfo());

		// Add license information
		$info = array_merge($info, $this->licenseInfo());

		// How this install is treating proxy client-IP headers. Worth showing
		// even when it is working, because the broken case looks like a rate
		// limiter misbehaving rather than a setting being wrong.
		$info['Proxy Headers'] = $this->clientIpResolver->diagnosticSummary($_SERVER);
		// Shown unconditionally: if a release ever ships without refreshing
		// these, the date is the only visible sign until a request happens to
		// arrive from a range this build does not know.
		$info['Cloudflare IP Ranges'] = 'last verified ' . CloudflareIpRanges::LAST_VERIFIED;

		// Whether Inky 2 lays out email, why not when it is installed, and
		// which mailer templates then carry Inky tags nothing reads. True of
		// this PHP process: a web request and the cron job that sends queued
		// mail can differ, since FFI is often on for the CLI only.
		$info['Email Layout Engine'] = $this->inky->summary();

		// MCP connection check summary (last run of Settings → MCP → Test connection)
		$last = $this->mcpChecker->lastRun();
		if ($last !== null) {
			$statuses = array_count_values(array_map(
				static fn (array $r): string => (string)($r['status'] ?? ''),
				$last['results'],
			));
			$bad                          = ($statuses['fail'] ?? 0);
			$warn                         = ($statuses['warn'] ?? 0);
			$info['MCP Connection Check'] = $bad > 0
				? "$bad failing"
				: ($warn > 0 ? "$warn warnings" : 'All checks passing');
			$info['MCP Connection Check Age'] = $this->formatDuration(time() - $last['time']);
		} else {
			$info['MCP Connection Check'] = 'Never run — see Settings → MCP → Test connection';
		}

		return array_filter($info, static fn (mixed $value): bool => $value !== null);
	}

	public function totalspace(): string
	{
		return FileUtils::formatBytes(intval(disk_total_space(__DIR__)), 2);
	}

	public function freespace(): string
	{
		return FileUtils::formatBytes(intval(disk_free_space(__DIR__)), 2);
	}

	public function cacheDirSize(): string
	{
		$dir  = $this->config->cachedir;
		$size = 0;
		if (file_exists($dir)) {
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir)) as $file) {
				$size += $file->getSize();
			}
		}

		return FileUtils::formatBytes($size, 2);
	}

	/** @return array<string,mixed> */
	public function getConfig(): array
	{
		$config = $this->config->toArray();

		// Redact sensitive values to prevent credential exposure
		$config = $this->redactSensitiveValues($config);

		return $config;
	}

	/**
	 * Recursively redact sensitive keys from config arrays. Everything under a
	 * sensitive key is redacted too, so a block such as `automations.secrets`
	 * stays hidden whatever its own keys are called.
	 *
	 * @template TKey of array-key
	 *
	 * @param array<TKey,mixed> $data
	 *
	 * @return array<TKey,mixed>
	 */
	private function redactSensitiveValues(array $data, bool $redactAll = false): array
	{
		foreach ($data as $k => $v) {
			$sensitive = $redactAll || (is_string($k) && $this->isSensitiveKey($k));
			if (is_array($v)) {
				$data[$k] = $this->redactSensitiveValues($v, $sensitive);
			} elseif ($sensitive && $v !== null && $v !== '') {
				$data[$k] = '********';
			}
		}

		return $data;
	}

	private function isSensitiveKey(string $key): bool
	{
		return array_any(['password', 'secret', 'token', 'key', 'credentials'], fn (string $sensitive): bool => stripos($key, $sensitive) !== false);
	}

	/** @return array<string,bool> */
	public function checkRequiredSoftware(): array
	{
		$software = [
			'Total CMS App Integrity'        => $this->bundleCheck(),
			'PHP ' . self::PHP_VERSION . '+' => version_compare(PHP_VERSION, self::PHP_VERSION, '>='),
		];
		foreach (self::REQUIRED_SOFTWARE as $requiredSoftware) {
			$software["PHP Extension: $requiredSoftware"] = extension_loaded($requiredSoftware);
		}

		// Check for GD with FreeType support
		if (extension_loaded('gd')) {
			$software['GD FreeType Support'] = function_exists('imageftbbox') && function_exists('imagettftext');
		}

		return $software;
	}

	/** @return array<string,bool> */
	public function checkOptionalSoftware(): array
	{
		$software = [];
		foreach (self::OPTIONAL_SOFTWARE as $optionalSoftware) {
			$software["PHP Extension: $optionalSoftware"] = $this->checkExtension($optionalSoftware);
		}

		return $software;
	}

	/**
	 * Get detailed information about optional software including recommendations.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function getOptionalSoftwareDetails(): array
	{
		$details = [];

		foreach (self::OPTIONAL_SOFTWARE as $extension) {
			$details[$extension] = [
				'name'               => "PHP Extension: $extension",
				'available'          => $this->checkExtension($extension),
				'description'        => $this->getExtensionDescription($extension),
				'recommendation'     => $this->getExtensionRecommendation($extension),
				'performance_impact' => $this->getExtensionPerformanceImpact($extension),
			];
		}

		return $details;
	}

	/**
	 * What each optional extension is, when to install it, and what it buys.
	 * One row per extension so the three admin columns cannot drift apart.
	 */
	private const array EXTENSIONS = [
		'intl' => [
			'Internationalization extension for locale-aware formatting of dates, numbers, and currencies',
			'Recommended for multilingual sites or sites needing locale-aware date, number, and currency formatting',
			'Low impact: Enables Twig intl filters (format_date, format_number, format_currency)',
		],
		'imagick' => [
			'Advanced image processing library with support for 200+ image formats',
			'Recommended for sites with heavy image processing, advanced image effects, or PDF generation needs',
			'High impact for image operations, no impact if not used',
		],
		'vips' => [
			'libvips, reached through PHP\'s FFI extension: makes resized images several times faster than Imagick with far less memory',
			'Recommended for sites with many or large photos. Needs the libvips library and ffi.enable=true in php.ini',
			'High impact for image resizing; filters and watermarks still use Imagick or GD',
		],
		'opcache' => [
			'PHP bytecode cache that dramatically improves performance',
			'Recommended for all production sites - provides 2-5x performance improvement with no downsides',
			'Very high impact: 2-5x faster page loads, 50% less memory usage',
		],
		'apcu' => [
			'Fast in-memory user cache for single-server applications',
			'Recommended for most sites - zero-config caching that works immediately on single-server setups',
			'Medium-high impact: Much faster than filesystem cache, instant setup',
		],
		'redis' => [
			'In-memory data structure store for caching and session storage',
			'Recommended for high-traffic sites needing advanced caching, session clustering, or real-time features',
			'Medium-high impact: Fast caching, improved session performance',
		],
		'memcached' => [
			'High-performance, distributed memory object caching system',
			'Recommended for high-traffic sites (1000+ daily visitors) or multi-server setups requiring shared caching',
			'Medium impact: Faster template caching, reduced database load',
		],
	];

	private function getExtensionDescription(string $extension): string
	{
		return self::EXTENSIONS[$extension][0] ?? 'Optional PHP extension';
	}

	private function getExtensionRecommendation(string $extension): string
	{
		return self::EXTENSIONS[$extension][1] ?? 'Check documentation for specific use cases';
	}

	private function getExtensionPerformanceImpact(string $extension): string
	{
		return self::EXTENSIONS[$extension][2] ?? 'Varies by usage';
	}

	/**
	 * Enhanced extension checking with specific logic for cache extensions.
	 */
	private function checkExtension(string $extension): bool
	{
		return match ($extension) {
			// OPcache detection (incl. file-cache-only hosts) lives in the service
			'opcache'   => $this->opcacheService->isAvailable(),
			'intl'      => extension_loaded('intl') && class_exists('Locale') && class_exists('NumberFormatter'),
			// Presence is not capability. A host was found whose Imagick loaded
			// but had no coders registered at all, so this page reported
			// "Installed / High impact for image operations" while the site
			// could not render a single JPEG. Report what it can actually do.
			'imagick'   => ImagickSupport::isUsable(),
			// FFI loaded is not libvips usable: it must be allowed for web
			// requests, and the library must be there.
			'vips'      => VipsSupport::isUsable(),
			'apcu'      => extension_loaded('apcu') && function_exists('apcu_store') && function_exists('apcu_fetch'),
			'redis'     => extension_loaded('redis') && class_exists('Redis'),
			'memcached' => extension_loaded('memcached') && class_exists('Memcached'),
			default     => extension_loaded($extension),
		};
	}

	/**
	 * Get session-specific server information.
	 *
	 * @return array<string,string>
	 */
	private function getSessionInfo(): array
	{
		$gcMaxlifetime     = (int)ini_get('session.gc_maxlifetime');
		$configMaxlifetime = $this->config->session['gc_maxlifetime'] ?? 7200;

		$formatDuration = fn (int $seconds): string => $this->formatDuration($seconds) . " ({$seconds}s)";

		$sessionInfo = [
			'Session Timeout (Runtime)' => $formatDuration($gcMaxlifetime),
			'Session Timeout (Config)'  => $formatDuration($configMaxlifetime),
		];

		// Warn if runtime doesn't match config
		if ($gcMaxlifetime !== $configMaxlifetime) {
			$sessionInfo['Session Timeout Status'] = '⚠️ Runtime value differs from config (check .htaccess or php.ini)';
		} else {
			$sessionInfo['Session Timeout Status'] = '✓ Runtime matches config';
		}

		// Additional session info
		$sessionInfo['Session Save Path']       = (string)ini_get('session.save_path') ?: 'default';
		$sessionInfo['Session Cookie Lifetime'] = $formatDuration((int)ini_get('session.cookie_lifetime'));

		return $sessionInfo;
	}

	/**
	 * Get cache-specific server information.
	 *
	 * @return array<string,string>
	 */
	private function getCacheInfo(): array
	{
		$cacheInfo = [];

		// OPcache information
		if (function_exists('opcache_get_status')) {
			$cacheInfo['OPcache Status'] = 'Available but not functioning';

			$status = opcache_get_status(false);
			if ($status !== false) {
				$cacheInfo['OPcache Status'] = $status['opcache_enabled'] ? 'Enabled' : 'Disabled';
				if (isset($status['opcache_statistics']['opcache_hit_rate'])) {
					$hitRate                       = round($status['opcache_statistics']['opcache_hit_rate'], 2);
					$cacheInfo['OPcache Hit Rate'] = $hitRate . '%';
				}
				if (isset($status['memory_usage']['used_memory'])) {
					$usedMemory                       = round($status['memory_usage']['used_memory'] / 1024 / 1024, 2);
					$cacheInfo['OPcache Memory Used'] = $usedMemory . ' MB';
				}
			} elseif ($this->opcacheService->isFileCacheOnly()) {
				// No SHM status on file-cache-only hosts, but opcode caching runs.
				$cacheInfo['OPcache Status'] = 'Enabled (file cache only)';
			}
		}

		// APCu information
		if ($this->checkExtension('apcu')) {
			try {
				$testKey   = 'tcms_server_check_' . uniqid();
				$testValue = 'test';

				$cacheInfo['APCu Status'] = 'Extension available, store failed';

				if (apcu_store($testKey, $testValue, 1)) {
					$retrieved = apcu_fetch($testKey, $success);
					apcu_delete($testKey);

					$cacheInfo['APCu Status'] = 'Extension available, functionality failed';

					if ($success && $retrieved === $testValue) {
						$cacheInfo['APCu Status'] = 'Working';

						// Get APCu cache info if available
						if (function_exists('apcu_cache_info')) {
							$info = apcu_cache_info(true); // Get info without entries list
							if (is_array($info) && isset($info['num_hits'], $info['num_misses'])) {
								$total = (int)$info['num_hits'] + (int)$info['num_misses'];
								if ($total > 0) {
									$hitRate                    = round(((int)$info['num_hits'] / $total) * 100, 2);
									$cacheInfo['APCu Hit Rate'] = $hitRate . '%';
								}
							}
						}
					}
				}
			} catch (\Exception) {
				$cacheInfo['APCu Status'] = 'Extension available, test failed';
			}
		}

		// Redis information
		if ($this->checkExtension('redis')) {
			try {
				$redis = new \Redis();
				$redis->connect('127.0.0.1', 6379, 1);
				$redis->ping();
				$cacheInfo['Redis Connection'] = 'Connected';
				$redis->close();
			} catch (\Exception) {
				$cacheInfo['Redis Connection'] = 'Extension available, connection failed';
			}
		}

		// Memcached information
		if ($this->checkExtension('memcached')) {
			try {
				$cacheInfo['Memcached Connection'] = 'Extension available, connection failed';
				$memcached                         = new \Memcached();
				$memcached->addServer('127.0.0.1', 11211);
				$memcached->set('test', 'test', 1);
				if ($memcached->get('test') === 'test') {
					$cacheInfo['Memcached Connection'] = 'Connected';
				}
			} catch (\Exception) {
				$cacheInfo['Memcached Connection'] = 'Extension available, connection failed';
			}
		}

		return $cacheInfo;
	}

	/**
	 * Get GD-specific information including FreeType support.
	 *
	 * @return array<string,string>
	 */
	private function getGDInfo(): array
	{
		$gdInfo = [];

		if (function_exists('gd_info')) {
			$info                 = gd_info();
			$gdInfo['GD Version'] = $info['GD Version'] ?? 'Unknown';

			// Check FreeType support
			if (isset($info['FreeType Support'])) {
				$gdInfo['GD FreeType Support'] = $info['FreeType Support'] ? 'Yes' : 'No';
			}

			// Check specific functions that Total CMS uses
			$gdInfo['GD imageftbbox Function']  = function_exists('imageftbbox') ? 'Available' : 'Not Available';
			$gdInfo['GD imagettftext Function'] = function_exists('imagettftext') ? 'Available' : 'Not Available';

			// If FreeType is not available, explain the impact
			if (!function_exists('imageftbbox')) {
				$gdInfo['GD FreeType Impact'] = 'Image text generation will use basic fonts with limited sizing';
			}
		}

		return $gdInfo;
	}

	/**
	 * Get HEIC/HEIF conversion capability by actually decoding a probe image.
	 *
	 * A simple `extension_loaded('imagick')` (or `queryFormats('HEIC')`) check is
	 * NOT enough: ImageMagick advertises HEIC while libheif lacks the HEVC
	 * decoder plugin (libde265), so iPhone HEIC uploads decode-fail at runtime.
	 * This runs a genuine decode and reports the actionable fix when it can't.
	 *
	 * @return array<string,string>
	 */
	private function getHeicInfo(): array
	{
		$result = new HeicConverter()->selfTest();

		if ($result->success) {
			return ['HEIC/HEIF Conversion' => 'Working'];
		}

		$info                          = [];
		$info['HEIC/HEIF Conversion']  = 'Not available';
		$info['HEIC/HEIF Detail']      = $result->message;

		$message      = strtolower($result->message);
		$execBlocked  = !function_exists('exec') || str_contains((string)ini_get('disable_functions'), 'exec');
		$hasImagick   = extension_loaded('imagick');
		$decodeFailed = str_contains($message, 'codec')
			|| str_contains($message, 'delegate')
			|| str_contains($message, 'decode')
			|| str_contains($message, 'unsupported');

		if ($hasImagick && $decodeFailed) {
			// The exact case from production: coder registered, HEVC decoder absent.
			$info['HEIC/HEIF Fix'] = 'ImageMagick reports HEIC support but cannot decode HEVC-encoded files (iPhone photos). '
				. 'Install the libheif HEVC decoder — package "libheif-plugin-libde265" (or "libde265") — and restart PHP.';
		} elseif (!$hasImagick && $execBlocked) {
			$info['HEIC/HEIF Fix'] = 'Install the Imagick PHP extension with HEIC/libheif support. '
				. 'The ImageMagick CLI fallback is unavailable because exec() is disabled.';
		} else {
			$info['HEIC/HEIF Fix'] = 'Install Imagick (with libheif + the libde265 HEVC decoder) or make the ImageMagick CLI available.';
		}

		return $info;
	}

	/**
	 * Get cache directory writability status.
	 */
	private function getCacheWritable(): ?bool
	{
		$cacheDir = $this->config->cachedir;

		if ($cacheDir === 'false' || $cacheDir === '') {
			return null; // Cache is disabled
		}

		return is_writable($cacheDir);
	}

	/** @return array<string,bool> */
	public function checkPermissions(): array
	{
		// Only a disabled cache (null) drops out: a plain array_filter() also
		// dropped every false, so a directory that was not writable vanished
		// from the Server Checker instead of showing as failed
		return array_filter([
			'tcms-data' => is_writable($this->config->datadir),
			'cache'     => $this->getCacheWritable(),
			'logs'      => is_writable($this->config->logger['path']),
			'tmp'       => is_writable($this->config->tmpdir),
		], static fn (?bool $writable): bool => $writable !== null);
	}

	public function bundleCheck(): bool
	{
		try {
			$this->bundleChecker->check();
		} catch (\Exception) {
			return false;
		}

		return true;
	}

	/**
	 * Get license information for display in server checker.
	 *
	 * @return array<string,mixed>
	 */
	public function licenseInfo(): array
	{
		$info = [];

		try {
			$licenseData = $this->licenseValidator->validateLicense();

			$info['License Status']  = $licenseData->valid ? 'Valid' : 'Invalid';
			$info['License Type']    = $licenseData->trial ? 'Trial' : 'Licensed';
			$info['License Edition'] = ucfirst($licenseData->edition);
			$info['Licensed Domain'] = $licenseData->domain ?: 'Not Set';
			$info['Updates Valid']   = $licenseData->updatesValid ? 'Yes' : 'No';
			$info['Has JWT Token']   = $licenseData->validationToken ? 'Yes' : 'No';

			if ($licenseData->trial && $licenseData->trialDaysRemaining !== null) {
				$info['Trial Days Remaining'] = $licenseData->trialDaysRemaining;
			}

			// Cache information
			$info['License Cache Valid'] = $licenseData->isCacheValid() ? 'Yes' : 'No';
			$cacheAge                    = time() - $licenseData->timestamp;
			$info['License Cache Age']   = $this->formatDuration($cacheAge);

			if ($licenseData->message !== '') {
				$info['License Message'] = $licenseData->message;
			}

			// Note to direct users to license manager for detailed information
			$info['Note'] = 'Visit License Manager for detailed license information';
		} catch (\Exception $e) {
			$info['License Status'] = 'Error';
			$info['License Error']  = $e->getMessage();
		}

		return $info;
	}

	/**
	 * Format duration in seconds to human readable format.
	 */
	private function formatDuration(int $seconds): string
	{
		if ($seconds < 60) {
			return $seconds . ' seconds';
		}

		$minutes = floor($seconds / 60);
		if ($minutes < 60) {
			return $minutes . ' minutes';
		}

		$hours            = floor($minutes / 60);
		$remainingMinutes = $minutes % 60;

		if ($hours < 24) {
			return $hours . ' hours' . ($remainingMinutes > 0 ? ', ' . $remainingMinutes . ' minutes' : '');
		}

		$days           = floor($hours / 24);
		$remainingHours = $hours % 24;

		return $days . ' days' . ($remainingHours > 0 ? ', ' . $remainingHours . ' hours' : '');
	}

	public function getVersion(): string
	{
		return Version::get();
	}
}
