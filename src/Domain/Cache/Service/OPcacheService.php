<?php

namespace TotalCMS\Domain\Cache\Service;

/**
 * OPcache service for bytecode caching.
 * OPcache is controlled by PHP configuration (php.ini), not application config.
 */
class OPcacheService implements CacheInterface
{
	// No configuration needed - OPcache runs automatically when enabled in PHP

	private const array SETTINGS = [
		'opcache.enable',
		'opcache.memory_consumption',
		'opcache.max_accelerated_files',
		'opcache.interned_strings_buffer',
		'opcache.validate_timestamps',
		'opcache.revalidate_freq',
		'opcache.file_cache',
	];

	#[\Override]
	public function isAvailable(): bool
	{
		if (!function_exists('opcache_get_status')) {
			return false;
		}

		// Normal shared-memory mode reports a status array.
		if (opcache_get_status(false) !== false) {
			return true;
		}

		// File-cache-only mode (no shared memory — common on shared hosting
		// like IONOS): opcode caching runs, but opcache_get_status() returns
		// false because the status API only reports shared memory.
		return $this->isFileCacheOnly();
	}

	/**
	 * OPcache running purely from its file cache (opcache.file_cache_only=1).
	 * In this mode there are no SHM statistics and opcache_reset() is a no-op.
	 */
	public function isFileCacheOnly(): bool
	{
		$enabled = PHP_SAPI === 'cli'
			? filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL)
			: filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL);

		return $enabled && filter_var(ini_get('opcache.file_cache_only'), FILTER_VALIDATE_BOOL);
	}

	#[\Override]
	public function isInstalled(): bool
	{
		return function_exists('opcache_get_status');
	}

	/**
	 * What OPcache reports about its shared memory, or null when there is
	 * nothing to read: no OPcache, a host that blocks the call
	 * (opcache.restrict_api), or file-cache-only mode.
	 *
	 * The figures cover every site under the same PHP-FPM master. The file
	 * list ($withScripts) costs about 0.8 KB of PHP memory for each cached
	 * file, so ask for it only on a server known to cache few enough.
	 *
	 * @return array<string,mixed>|null
	 */
	public function status(bool $withScripts = false): ?array
	{
		if (!function_exists('opcache_get_status')) {
			return null;
		}

		$status = @opcache_get_status($withScripts);

		return is_array($status) ? $status : null;
	}

	/**
	 * The OPcache settings PHP runs with. Read with ini_get(), which works on
	 * hosts that block opcache_get_configuration().
	 *
	 * @return array<string,string>
	 */
	public function settings(): array
	{
		$settings = [];
		foreach (self::SETTINGS as $name) {
			$value           = ini_get($name);
			$settings[$name] = $value === false ? '' : $value;
		}

		return $settings;
	}

	#[\Override]
	public function isActive(): bool
	{
		return $this->isAvailable();
	}

	#[\Override]
	public function get(string $key): mixed
	{
		// OPcache doesn't support key-value storage
		return null;
	}

	#[\Override]
	public function set(string $key, mixed $value, int $ttl = 0): bool
	{
		// OPcache doesn't support key-value storage
		return false;
	}

	#[\Override]
	public function delete(string $key): bool
	{
		// OPcache can invalidate specific files
		if (file_exists($key)) {
			return opcache_invalidate($key, true);
		}

		return false;
	}

	/**
	 * Make PHP look for edits to every file it includes from here on, in this
	 * request only. Both settings may be changed at runtime.
	 *
	 * This is what Dev Mode needs, without opcache_reset(): the shared memory
	 * belongs to every site under the same PHP-FPM master, and a reset also
	 * keeps OPcache off for all of them until the requests using it are done.
	 *
	 * On a host with opcache.validate_timestamps=0 it works for files compiled
	 * after that host's cache was last cleared, which enabling Dev Mode does.
	 */
	public function checkFilesThisRequest(): void
	{
		if (!function_exists('ini_set')) {
			return;
		}

		@ini_set('opcache.validate_timestamps', '1');
		@ini_set('opcache.revalidate_freq', '0');
	}

	/**
	 * Drop one file's compiled code if the file has changed since, whatever
	 * opcache.revalidate_freq says. With timestamps off PHP cannot tell, and
	 * drops it. Not forced, because each dropped copy wastes shared memory
	 * until the next restart, and a site stuck on a fault asks on every request.
	 */
	public function refreshFile(string $file): bool
	{
		return function_exists('opcache_invalidate') && @is_file($file) && @opcache_invalidate($file);
	}

	/**
	 * Empties the cache of EVERY site under the same PHP-FPM master, not just
	 * this one. Never call it per request: see checkFilesThisRequest() and
	 * refreshFile().
	 */
	#[\Override]
	public function clear(): bool
	{
		if (!$this->isAvailable()) {
			return false;
		}

		return opcache_reset();
	}

	/**
	 * OPcache holds compiled bytecode, not keyed data, so no pattern can match
	 * anything here. Never falls back to opcache_reset(): that is pool-wide
	 * and would flush every co-located site for a data-key clear.
	 */
	#[\Override]
	public function clearByPattern(string $pattern): bool
	{
		return true;
	}

	#[\Override]
	public function getStats(): array
	{
		if (!$this->isAvailable()) {
			return ['available' => false];
		}

		$status = opcache_get_status(false);
		if ($status === false) {
			// isAvailable() passed but there is no SHM status: file-cache-only mode.
			return [
				'available'       => true,
				'opcache_enabled' => true,
				'file_cache_only' => true,
				'cache_full'      => false,
				'memory_usage'    => [],
				'hit_rate'        => 0,
				'scripts_cached'  => 0,
			];
		}

		return [
			'available'       => true,
			'opcache_enabled' => $status['opcache_enabled'] ?? false,
			'cache_full'      => $status['cache_full'] ?? false,
			'memory_usage'    => $status['memory_usage'] ?? [],
			'hit_rate'        => isset($status['opcache_statistics']['opcache_hit_rate'])
				? round($status['opcache_statistics']['opcache_hit_rate'], 1)
				: 0,
			'scripts_cached' => $status['opcache_statistics']['num_cached_scripts'] ?? 0,
		];
	}

	#[\Override]
	public function getName(): string
	{
		return 'OPcache';
	}

	#[\Override]
	public function getRecommendations(): array
	{
		if (!$this->isAvailable()) {
			return ['❌ OPcache not available - consider enabling for 2-5x performance improvement'];
		}

		$stats           = $this->getStats();
		$recommendations = [];

		if ($stats['file_cache_only'] ?? false) {
			return ['✅ OPcache is active in file-cache mode (no shared memory) — compiled Twig templates are still accelerated'];
		}

		if (($stats['available'] ?? false) && ($stats['opcache_enabled'] ?? false)) {
			$recommendations[] = '✅ OPcache is enabled and will accelerate compiled Twig templates';

			$hitRate = $stats['hit_rate'] ?? 0;
			if ($hitRate < 90) {
				$recommendations[] = '⚠️ OPcache hit rate is low (' . $hitRate . '%), consider increasing memory';
			}
		} else {
			$recommendations[] = '❌ OPcache is available but not enabled - enable for better performance';
		}

		return $recommendations;
	}
}
