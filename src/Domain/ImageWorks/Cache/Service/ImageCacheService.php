<?php

namespace TotalCMS\Domain\ImageWorks\Cache\Service;

use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Infrastructure\Filesystem\PathUtils;
use TotalCMS\Support\Config;

/**
 * Service for managing ImageWorks cache files.
 * Handles clearing and analyzing .cache directories within collections.
 */
readonly class ImageCacheService
{
	/** The ages, in days, the statistics count unused renders for. */
	public const array UNUSED_DAYS = [30, 60, 90];

	private const string CACHE_STATS_KEY = 'image_cache_stats';
	private const CACHE_STATS_TTL        = 3 * 60 * 60; // 3 hours

	/** In the system folder: when the daily clearing of unused renders last ran. */
	private const string SWEEP_MARKER = 'imageworks-cache/swept';

	public function __construct(
		private Config $config,
		private CacheManager $cacheManager,
		private ImageCacheUsage $usage,
	) {
	}

	/**
	 * Clear all image cache files for a specific collection.
	 * This clears all .cache directories within the collection folder.
	 *
	 * @throws \RuntimeException if collection doesn't exist or cache clearing fails
	 */
	public function clearCollectionImageCache(string $collection): bool
	{
		$this->removeCacheDirectories($collection);

		// Clear the cached stats since the image cache has changed
		$this->clearCachedStats();

		return true;
	}

	/**
	 * Remove every .cache directory beneath a collection and report how many
	 * were removed.
	 *
	 * Split out of clearCollectionImageCache() so the all-collections summary
	 * can total the directories it cleared. That method returns a bool, which
	 * left `cache_directories_cleared` reporting 0 however much was removed.
	 *
	 * @throws \RuntimeException if the collection does not exist or cannot be scanned
	 */
	private function removeCacheDirectories(string $collection): int
	{
		$cachesCleared = 0;
		foreach ($this->cacheDirectories($collection) as $cachePath) {
			if (is_dir($cachePath)) {
				$this->removeDirectory($cachePath);
				$cachesCleared++;
			}
		}

		return $cachesCleared;
	}

	/**
	 * Every .cache directory beneath a collection.
	 *
	 * Collected before anything is deleted: removing directories while the
	 * iterator is walking them is what this ordering avoids.
	 *
	 * @return list<string>
	 *
	 * @throws \RuntimeException if the collection does not exist or cannot be scanned
	 */
	private function cacheDirectories(string $collection): array
	{
		$collectionPath = $this->collectionPath($collection);

		if (!is_dir($collectionPath)) {
			throw new \RuntimeException("Collection directory does not exist: {$collectionPath}");
		}

		$cacheDirectories = [];

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($collectionPath, \RecursiveDirectoryIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ($iterator as $file) {
				if ($file->isDir() && $file->getFilename() === '.cache') {
					$cacheDirectories[] = $file->getPathname();
				}
			}
		} catch (\Exception $e) {
			throw new \RuntimeException('Failed to scan collection directory: ' . $e->getMessage(), $e->getCode(), $e);
		}

		return $cacheDirectories;
	}

	/**
	 * Clear the renders nobody has asked for in `$days` days: in one
	 * collection, or in all of them. A render is made again the next time it
	 * is asked for, so the cost of clearing one that was wanted is a slower
	 * first view.
	 *
	 * "Asked for" is what {@see ImageCacheUsage} has recorded, so nothing is
	 * found until it has been recording for `$days` days: `ready_at` says
	 * when that is. With `$dryRun` it counts and deletes nothing.
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 *
	 * @return array{days: int, files: int, bytes: int, collections: array<string,array{files: int, bytes: int}>, since: int, ready_at: int, errors: list<string>}
	 *
	 * @throws \InvalidArgumentException when `$days` is under 1 or the collection is not a single segment
	 * @throws \RuntimeException when the named collection does not exist
	 */
	public function clearUnused(int $days, ?string $collection = null, bool $dryRun = false): array
	{
		if ($days < 1) {
			throw new \InvalidArgumentException('Days must be 1 or more');
		}

		$since  = $this->usage->since();
		$cutoff = time() - $days * ImageCacheUsage::DAY;
		$result = [
			'days'        => $days,
			'files'       => 0,
			'bytes'       => 0,
			'collections' => [],
			'since'       => $since,
			'ready_at'    => $since + $days * ImageCacheUsage::DAY,
			'errors'      => [],
		];

		foreach ($collection === null ? $this->collections() : [$collection] as $name) {
			try {
				$cleared = ['files' => 0, 'bytes' => 0];
				foreach ($this->cacheDirectories($name) as $cachePath) {
					$inDir = $this->clearUnusedIn($cachePath, $cutoff, $since, $dryRun);
					$cleared['files'] += $inDir['files'];
					$cleared['bytes'] += $inDir['bytes'];
				}
			} catch (\RuntimeException $e) {
				// One named collection that is missing is the caller's mistake;
				// one of many that cannot be read does not stop the rest.
				if ($collection !== null) {
					throw $e;
				}
				$result['errors'][] = "Failed to clear unused renders for collection '{$name}': " . $e->getMessage();
				continue;
			}

			if ($cleared['files'] > 0) {
				$result['collections'][$name] = $cleared;
				$result['files'] += $cleared['files'];
				$result['bytes'] += $cleared['bytes'];
			}
		}

		if (!$dryRun && $result['files'] > 0) {
			$this->clearCachedStats();
		}

		return $result;
	}

	/**
	 * The unused renders of one .cache directory, and then the folders that
	 * leaves empty, the directory itself among them.
	 *
	 * @return array{files: int, bytes: int}
	 */
	private function clearUnusedIn(string $cachePath, int $cutoff, int $since, bool $dryRun): array
	{
		$cleared = ['files' => 0, 'bytes' => 0];
		$folders = [];

		try {
			// Children first, so a folder comes after everything in it.
			$entries = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($cachePath, \RecursiveDirectoryIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::CHILD_FIRST
			);

			$unused = [];
			foreach ($entries as $entry) {
				if ($entry->isDir()) {
					$folders[] = $entry->getPathname();
				} elseif ($entry->isFile() && $this->usage->lastUsed($entry, $since) < $cutoff) {
					$unused[$entry->getPathname()] = $entry->getSize();
				}
			}
		} catch (\Exception) {
			// A folder that went away, or cannot be read, has nothing to clear.
			return $cleared;
		}

		foreach ($unused as $file => $size) {
			if ($dryRun || @unlink($file)) {
				$cleared['files']++;
				$cleared['bytes'] += $size;
			}
		}

		if (!$dryRun && $cleared['files'] > 0) {
			// rmdir only removes an empty folder, which is the test wanted.
			foreach ([...$folders, $cachePath] as $folder) {
				@rmdir($folder);
			}
		}

		return $cleared;
	}

	/**
	 * At most once a day, clear the renders unused for the number of days in
	 * the `imageworks.cacheUnusedDays` setting. 0, the default, clears
	 * nothing. The job runner calls it (`tcms jobs:process` and the cron URL).
	 *
	 * Never throws: a sweep that fails is tried again tomorrow.
	 *
	 * @return int how many renders were cleared
	 */
	public function sweep(): int
	{
		try {
			// Also what starts the recording on a site nobody has looked at.
			$this->usage->since();

			$days = (int)($this->config->imageworks['cacheUnusedDays'] ?? 0);
			if ($days < 1) {
				return 0;
			}

			$marker = $this->config->systemDir() . '/' . self::SWEEP_MARKER;
			if (is_file($marker) && time() - (int)@file_get_contents($marker) < ImageCacheUsage::DAY) {
				return 0;
			}

			// Marked first: a sweep that fails part-way waits a day like any other.
			// Unmarked it would run on every tick of the cron, so it does not run.
			if (@file_put_contents($marker, (string)time(), LOCK_EX) === false) {
				return 0;
			}

			return $this->clearUnused($days)['files'];
		} catch (\Throwable) {
			return 0;
		}
	}

	/**
	 * Get image cache statistics for a collection.
	 *
	 * @return array<string,mixed>
	 */
	public function getCollectionImageCacheStats(string $collection): array
	{
		$collectionPath = $this->collectionPath($collection);

		$stats = [
			'collection'        => $collection,
			'cache_directories' => 0,
			'cached_files'      => 0,
			'total_size_bytes'  => 0,
			'exists'            => false,
			// Days => what a clearing of renders unused that long would free.
			'unused'            => array_fill_keys(self::UNUSED_DAYS, ['files' => 0, 'bytes' => 0, 'mb' => 0.0]),
		];

		if (!is_dir($collectionPath)) {
			return $stats;
		}

		$stats['exists'] = true;
		$since           = $this->usage->since();
		$now             = time();

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator($collectionPath, \RecursiveDirectoryIterator::SKIP_DOTS),
				\RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ($iterator as $file) {
				if ($file->isDir() && $file->getFilename() === '.cache') {
					$stats['cache_directories']++;

					// Count files and size in this cache directory
					$cacheIterator = new \RecursiveIteratorIterator(
						new \RecursiveDirectoryIterator($file->getPathname(), \RecursiveDirectoryIterator::SKIP_DOTS)
					);

					foreach ($cacheIterator as $cacheFile) {
						if ($cacheFile->isFile()) {
							$stats['cached_files']++;
							$stats['total_size_bytes'] += $cacheFile->getSize();

							$idle = $now - $this->usage->lastUsed($cacheFile, $since);
							foreach (self::UNUSED_DAYS as $days) {
								if ($idle > $days * ImageCacheUsage::DAY) {
									$stats['unused'][$days]['files']++;
									$stats['unused'][$days]['bytes'] += $cacheFile->getSize();
								}
							}
						}
					}
				}
			}
		} catch (\Exception) {
			// If we can't read the directory, just return basic stats
			// This prevents errors from breaking the stats collection
		}

		$stats['total_size_mb'] = round($stats['total_size_bytes'] / 1024 / 1024, 2);
		foreach (self::UNUSED_DAYS as $days) {
			$stats['unused'][$days]['mb'] = round($stats['unused'][$days]['bytes'] / 1024 / 1024, 2);
		}

		return $stats;
	}

	/**
	 * Get image cache statistics for all collections.
	 * Results are cached for performance and refreshed every 5 minutes.
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 *
	 * @param bool $forceRefresh Force refresh by bypassing cache
	 *
	 * @return array<array<string,mixed>> Array of collection cache statistics
	 */
	public function getAllCollectionImageCacheStats(bool $forceRefresh = false): array
	{
		// If force refresh is requested, clear cached stats first
		if ($forceRefresh) {
			$this->clearCachedStats();
		}

		// Try to get cached stats first (unless force refresh)
		if (!$forceRefresh) {
			$cachedStats = $this->cacheManager->getComputedData(self::CACHE_STATS_KEY);
			if ($cachedStats !== null && is_array($cachedStats)) {
				return $cachedStats;
			}
		}

		// Calculate fresh stats
		$results = $this->calculateAllCollectionImageCacheStats();

		// Cache the results
		$this->cacheManager->storeComputedData(self::CACHE_STATS_KEY, $results, self::CACHE_STATS_TTL);

		return $results;
	}

	/**
	 * Calculate fresh image cache statistics for all collections (bypassing cache).
	 *
	 * @return array<array<string,mixed>> Array of collection cache statistics
	 */
	private function calculateAllCollectionImageCacheStats(): array
	{
		$datadir = $this->config->datadir;
		$results = [];

		if (!is_dir($datadir)) {
			return $results;
		}

		foreach ($this->collections() as $collection) {
			$stats = $this->getCollectionImageCacheStats($collection);
			// Only include collections that have cached files
			if ($stats['exists'] && $stats['cached_files'] > 0) {
				$results[] = $stats;
			}
		}

		// Sort by collection name
		usort($results, fn (array $a, array $b): int => strcmp((string)$a['collection'], (string)$b['collection']));

		return $results;
	}

	/**
	 * Clear image cache for all collections.
	 *
	 * @return array<string,mixed> Summary of clearing operation
	 */
	public function clearAllCollectionImageCaches(): array
	{
		$datadir = $this->config->datadir;
		$results = [
			'collections_processed'     => 0,
			'cache_directories_cleared' => 0,
			'errors'                    => [],
		];

		if (!is_dir($datadir)) {
			throw new \RuntimeException("Data directory does not exist: {$datadir}");
		}

		foreach ($this->collections() as $collection) {
			try {
				$results['cache_directories_cleared'] += $this->removeCacheDirectories($collection);
				$results['collections_processed']++;
			} catch (\RuntimeException $e) {
				$results['errors'][] = "Failed to clear cache for collection '{$collection}': " . $e->getMessage();
			}
		}

		// Clear the cached stats since image caches have changed
		$this->clearCachedStats();

		return $results;
	}

	/**
	 * Every collection folder in the data dir. Dot folders (.system, .cache)
	 * are not collections.
	 *
	 * @return list<string>
	 */
	private function collections(): array
	{
		$datadir = $this->config->datadir;

		return array_values(array_filter(
			is_dir($datadir) ? (scandir($datadir) ?: []) : [],
			fn (string $item): bool => !str_starts_with($item, '.') && is_dir(PathUtils::absolutePath($datadir, $item))
		));
	}

	/**
	 * When the site began to record which renders it serves: no render can
	 * be found unused for longer than this has been going.
	 */
	public function recordingSince(): int
	{
		return $this->usage->since();
	}

	/**
	 * Clear the cached statistics.
	 */
	public function clearCachedStats(): bool
	{
		return $this->cacheManager->clearComputedData(self::CACHE_STATS_KEY);
	}

	/**
	 * Recursively remove a directory and all its contents.
	 *
	 * @throws \RuntimeException if directory removal fails
	 */
	private function removeDirectory(string $path): void
	{
		if (!is_dir($path)) {
			return;
		}

		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($files as $file) {
			$realPath = $file->getRealPath();
			if ($file->isDir()) {
				if (!rmdir($realPath)) {
					throw new \RuntimeException("Failed to remove directory: {$realPath}");
				}
			} elseif (!unlink($realPath)) {
				throw new \RuntimeException("Failed to remove file: {$realPath}");
			}
		}

		if (!rmdir($path)) {
			throw new \RuntimeException("Failed to remove root directory: {$path}");
		}
	}

	/**
	 * The collection's folder in the data dir. The name can come straight
	 * from a request body, and the path used to be a plain join, so `../`
	 * cleared every .cache folder under the data dir's parent and `../../..`
	 * walked the disk (security scan, 2026-10-30). A collection id is a slug:
	 * one path segment, never a dot name.
	 *
	 * @throws \InvalidArgumentException when the name is not a single segment
	 */
	private function collectionPath(string $collection): string
	{
		if ($collection === '' || $collection[0] === '.' || strpbrk($collection, '/\\') !== false) {
			throw new \InvalidArgumentException('Invalid collection: ' . $collection);
		}

		return PathUtils::absolutePath($this->config->datadir, $collection);
	}
}
