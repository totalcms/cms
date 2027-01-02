<?php

namespace TotalCMS\Domain\Cache\Service;

use TotalCMS\Infrastructure\Filesystem\PathUtils;
use TotalCMS\Support\Config;
use TotalCMS\Support\QuietCall;

/**
 * Filesystem cache service.
 */
readonly class FilesystemService implements CacheInterface
{
	/**
	 * Files at the top of the cache folder that a clear leaves: the site
	 * address a web request remembered for the command line (see
	 * SiteOrigin). It is not a cache entry, and a clear run from the command
	 * line cannot put it back: until someone loaded a page, every command ran
	 * as the site 'unknown', unlicensed and with no address for its links.
	 */
	private const array KEPT = ['.siteurl'];

	private bool $enabled;
	private string $cacheDir;

	/**
	 * The project cache directory. Same as `cacheDir` in normal operation; in
	 * shared mode `cacheDir` moves into tcms-data and this still points at the
	 * project directory, which Twig uses for compiled templates.
	 */
	private string $localDir;

	public function __construct(
		Config $config,
	) {
		$this->enabled  = $config->cache['filesystem'] ?? true;
		$this->localDir = $config->cachedir;

		// Installs sharing one tcms-data share the disk layer too. Without this
		// a shared key namespace still lets each install answer from its own
		// stale file, because reads fall through to the filesystem last.
		$domainScoped   = ($config->cache['domainScoped'] ?? true) === true;
		$this->cacheDir = $domainScoped
			? $config->cachedir
			: PathUtils::absolutePath($config->systemDir(), 'cache');

		$this->createCacheDir();
	}

	#[\Override]
	public function isAvailable(): bool
	{
		if (!$this->enabled) {
			return false;
		}

		return $this->isWritable();
	}

	#[\Override]
	public function isInstalled(): bool
	{
		// Filesystem is always available in PHP
		return true;
	}

	#[\Override]
	public function isActive(): bool
	{
		return $this->enabled && $this->isAvailable();
	}

	/**
	 * Whether the cache directory exists and is writable, irrespective of
	 * the `cache.filesystem` enabled flag. Used by mandatory cache paths
	 * (e.g. license caching) that must continue working even when the user
	 * has explicitly disabled filesystem caching.
	 */
	private function isWritable(): bool
	{
		if ($this->cacheDir === '') {
			return false;
		}

		return $this->createCacheDir();
	}

	private function createCacheDir(): bool
	{
		if ($this->cacheDir === '') {
			return false;
		}

		// Try to create cache directory if it doesn't exist. The `@` swallows
		// the "File exists" warning when a concurrent request wins the race
		// between this check and mkdir() — the trailing is_dir() re-check is
		// the real success test, so the race is benign and must stay silent.
		if (!is_dir($this->cacheDir)) {
			try {
				if (!@mkdir($this->cacheDir, 0755, true) && !is_dir($this->cacheDir)) {
					return false;
				}
			} catch (\Exception) {
				return false;
			}
		}

		return is_writable($this->cacheDir);
	}

	public function getCachDir(): string
	{
		return $this->cacheDir;
	}

	/**
	 * The project cache directory, which never moves into tcms-data.
	 *
	 * Callers storing state that describes THIS INSTALL rather than the shared
	 * content — the running T3 version, compiled artifacts — must anchor to this
	 * instead of {@see getCachDir()}. In shared mode the entry directory is
	 * common to every install on the data folder, so install-specific state
	 * written there would be fought over.
	 */
	public function getLocalDir(): string
	{
		return $this->localDir;
	}

	#[\Override]
	public function get(string $key): mixed
	{
		if (!$this->isAvailable()) {
			return null;
		}

		return $this->readEntry($key);
	}

	#[\Override]
	public function set(string $key, mixed $value, int $ttl = 0): bool
	{
		if (!$this->isAvailable()) {
			return false;
		}

		return $this->writeEntry($key, $value, $ttl);
	}

	/**
	 * Read a cache entry while bypassing the `cache.filesystem` enabled flag.
	 *
	 * Used for mandatory cache paths (license validation) that must keep
	 * working even when filesystem caching is disabled — without this,
	 * disabling all cache backends in dev would cause license calls to hit
	 * the API on every request and trip the upstream rate limiter.
	 */
	public function getMandatory(string $key): mixed
	{
		if (!$this->isWritable()) {
			return null;
		}

		return $this->readEntry($key);
	}

	/**
	 * Counterpart to {@see getMandatory()} — write a cache entry while
	 * bypassing the `cache.filesystem` enabled flag.
	 */
	public function setMandatory(string $key, mixed $value, int $ttl = 0): bool
	{
		if (!$this->isWritable()) {
			return false;
		}

		return $this->writeEntry($key, $value, $ttl);
	}

	private function readEntry(string $key): mixed
	{
		$filePath = $this->getFilePath($key);
		if (!file_exists($filePath)) {
			return null;
		}

		try {
			$content = file_get_contents($filePath);
			if ($content === false) {
				return null;
			}
		} catch (\Exception) {
			return null;
		}

		$data = self::entry($content);
		if (!isset($data['expires'], $data['value'])) {
			return null;
		}

		// Check if expired
		if ($data['expires'] > 0 && time() > $data['expires']) {
			try {
				unlink($filePath);
			} catch (\Exception) {
				// Ignore unlink failures for expired files
			}

			return null;
		}

		return $data['value'];
	}

	private function writeEntry(string $key, mixed $value, int $ttl): bool
	{
		$filePath = $this->getFilePath($key);
		$expires  = $ttl > 0 ? time() + $ttl : 0;

		$data = [
			'key'     => $key,
			'expires' => $expires,
			'value'   => $value,
		];

		// Write beside the file, then rename over it, so a request that reads
		// while this one writes gets the old entry or the new one, never a
		// part of one. Writing in place emptied the file first (LOCK_EX is
		// taken after the file is opened for writing, and a reader takes no
		// lock), and a reader that met it empty raised a warning from
		// unserialize(): on a server that prints warnings it landed at the
		// top of whatever was being served, a script included. The pid keeps
		// the name unique; the extension keeps it out of what the clears read.
		$tmp = $filePath . '.' . getmypid() . '.tmp';

		try {
			if (QuietCall::run(static fn (): bool => file_put_contents($tmp, serialize($data)) !== false && rename($tmp, $filePath))) {
				return true;
			}
			QuietCall::run(static fn (): bool => unlink($tmp));

			// In place as a fallback: an entry a reader may meet half written still beats none.
			return file_put_contents($filePath, serialize($data), LOCK_EX) !== false;
		} catch (\Exception) {
			return false;
		}
	}

	/**
	 * What a cache file holds, or an empty array for one that is empty or
	 * cut short: a miss, and no warning. Such a file is left by a write that
	 * was interrupted, or by a version that wrote in place.
	 *
	 * @return array<string,mixed>
	 */
	private static function entry(string $content): array
	{
		$data = $content === '' ? false : QuietCall::run(static fn (): mixed => unserialize($content, ['allowed_classes' => false]));

		return is_array($data) ? $data : [];
	}

	#[\Override]
	public function delete(string $key): bool
	{
		if (!$this->isAvailable()) {
			return false;
		}

		return $this->deleteEntry($key);
	}

	/**
	 * Counterpart to {@see getMandatory()} / {@see setMandatory()} — delete a
	 * cache entry while bypassing the `cache.filesystem` enabled flag.
	 * Without this, clearing license data while filesystem caching is
	 * disabled would silently fail and leave a stale entry on disk.
	 */
	public function deleteMandatory(string $key): bool
	{
		if (!$this->isWritable()) {
			return false;
		}

		return $this->deleteEntry($key);
	}

	private function deleteEntry(string $key): bool
	{
		$filePath = $this->getFilePath($key);

		// Another process may delete the file first, which is the result we
		// wanted. Checking beforehand can't rule that out, so check afterwards.
		return QuietCall::run(static fn (): bool => unlink($filePath)) || !file_exists($filePath);
	}

	#[\Override]
	public function clear(): bool
	{
		if (!$this->isAvailable()) {
			return false;
		}

		// Each is emptied but for KEPT; see there.
		$cleared = $this->deleteDirectory($this->cacheDir, true);

		// In shared mode the entry directory lives in tcms-data, but Twig still
		// compiles templates into the project cache directory with auto_reload
		// off in production. Clearing only the entry directory would leave
		// compiled templates stale and edits to shared builder templates would
		// never go live.
		if ($this->localDir !== '' && $this->localDir !== $this->cacheDir) {
			return $this->deleteDirectory($this->localDir, true) && $cleared;
		}

		return $cleared;
	}

	/**
	 * Clear cache entries by pattern (`*` is the wildcard, e.g. "ns:api:*").
	 *
	 * Files are sharded by `{namespace}:{type}` ({@see shardFor()}), so a
	 * pattern with a fixed type only walks that shard, and a whole-type
	 * pattern drops the shard directory without reading a single file. The
	 * `api` type is cleared on every collection write, so this is the
	 * difference between an rmdir and unserializing the entire cache.
	 */
	#[\Override]
	public function clearByPattern(string $pattern): bool
	{
		if (!$this->isAvailable()) {
			return false;
		}

		$segments  = explode(':', $pattern, 3);
		$fixedType = count($segments) === 3 && !str_contains($segments[0] . $segments[1], '*');

		if ($fixedType && $segments[2] === '*') {
			return $this->deleteDirectory($this->cacheDir . '/' . $this->shardFor($pattern));
		}

		$dir = $fixedType ? $this->cacheDir . '/' . $this->shardFor($pattern) : $this->cacheDir;
		if (!is_dir($dir)) {
			return true;
		}

		try {
			// Convert glob-style pattern to regex
			$regex = '/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/';

			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
			);

			foreach ($iterator as $file) {
				if (!$file->isFile() || $file->getExtension() !== 'cache') {
					continue;
				}

				// `@` swallows the warning when another request (or an expiring
				// read) unlinks the file between the iterator listing it and
				// this read — a benign race during a concurrent pattern clear.
				$content = @file_get_contents($file->getPathname());
				if ($content === false) {
					continue;
				}

				$data = self::entry($content);
				if (!isset($data['key'])) {
					continue;
				}

				if (preg_match($regex, (string)$data['key'])) {
					unlink($file->getPathname());
				}
			}

			return true;
		} catch (\Exception) {
			return false;
		}
	}

	#[\Override]
	public function getStats(): array
	{
		if (!$this->isAvailable()) {
			return [
				'available' => false,
				'enabled'   => $this->enabled,
				'directory' => $this->cacheDir,
			];
		}

		$size  = 0;
		$files = 0;

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->cacheDir)
		);

		foreach ($iterator as $file) {
			if ($file->isFile()) {
				$size += $file->getSize();
				$files++;
			}
		}

		return [
			'available' => true,
			'enabled'   => $this->enabled,
			'directory' => $this->cacheDir,
			'size'      => $size,
			'files'     => $files,
			'size_mb'   => round($size / 1024 / 1024, 2),
		];
	}

	#[\Override]
	public function getName(): string
	{
		return 'Filesystem';
	}

	#[\Override]
	public function getRecommendations(): array
	{
		if (!$this->isAvailable()) {
			return ['❌ Filesystem caching is disabled or directory not writable'];
		}

		return ['✅ Filesystem caching is available for template storage'];
	}

	private function getFilePath(string $key): string
	{
		$dir = $this->cacheDir . '/' . $this->shardFor($key);

		// `@` swallows the "File exists" warning from the check-then-mkdir race
		// when a concurrent request creates the same shard dir first (TOCTOU).
		// A genuine failure (e.g. permissions) is harmless here — the cache
		// write that follows fails gracefully in writeEntry().
		if (!is_dir($dir)) {
			@mkdir($dir, 0755, true);
		}

		return $dir . '/' . hash('sha256', $key) . '.cache';
	}

	/**
	 * Shard directory for a key: its first two segments, `{namespace}:{type}`
	 * (`abc123:api`, `abc123:computed`), hashed. Every key of one type lands
	 * in one directory so {@see clearByPattern()} can scope its walk to it.
	 */
	private function shardFor(string $key): string
	{
		$type = implode(':', array_slice(explode(':', $key, 3), 0, 2));

		return substr(hash('sha256', $type), 0, 16);
	}

	/**
	 * @param bool $preserveRoot empty the directory and keep it, and keep the files in KEPT at its top
	 */
	private function deleteDirectory(string $dir, bool $preserveRoot = false): bool
	{
		if (!file_exists($dir)) {
			return true;
		}

		if (!is_dir($dir)) {
			// `@` swallows the warning when another request (or an expiring
			// entry) removed the file between file_exists() and here. A cache
			// entry that is already gone is the outcome we wanted.
			return @unlink($dir);
		}

		try {
			$items = scandir($dir);
			if ($items === false) {
				return false;
			}
		} catch (\Exception) {
			return false;
		}

		foreach ($items as $item) {
			if ($item === '.' || $item === '..' || ($preserveRoot && in_array($item, self::KEPT, true))) {
				continue;
			}

			$path = $dir . DIRECTORY_SEPARATOR . $item;
			if (!$this->deleteDirectory($path)) {
				return false;
			}
		}

		if ($preserveRoot) {
			return true;
		}

		// Same race as above one level up: a concurrent clear can drop the
		// directory, or refill it between our scandir() and this rmdir().
		// Either way there is nothing to page an operator about.
		return @rmdir($dir);
	}
}
