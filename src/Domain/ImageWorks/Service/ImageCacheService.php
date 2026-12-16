<?php

namespace TotalCMS\Domain\ImageWorks\Service;

use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Infrastructure\Filesystem\PathUtils;
use TotalCMS\Support\Config;

/**
 * Service for managing ImageWorks cache files.
 * Handles clearing and analyzing .cache directories within collections.
 */
readonly class ImageCacheService
{
	private const string CACHE_STATS_KEY = 'image_cache_stats';
	private const CACHE_STATS_TTL        = 3 * 60 * 60; // 3 hours

	public function __construct(
		private Config $config,
		private CacheManager $cacheManager,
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
		$collectionPath = $this->collectionPath($collection);

		if (!is_dir($collectionPath)) {
			throw new \RuntimeException("Collection directory does not exist: {$collectionPath}");
		}

		// Collect first, delete after: removing directories while the iterator
		// is walking them is what this ordering avoids.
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

		$cachesCleared = 0;
		foreach ($cacheDirectories as $cachePath) {
			if (is_dir($cachePath)) {
				$this->removeDirectory($cachePath);
				$cachesCleared++;
			}
		}

		return $cachesCleared;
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
		];

		if (!is_dir($collectionPath)) {
			return $stats;
		}

		$stats['exists'] = true;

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
						}
					}
				}
			}
		} catch (\Exception) {
			// If we can't read the directory, just return basic stats
			// This prevents errors from breaking the stats collection
		}

		$stats['total_size_mb'] = round($stats['total_size_bytes'] / 1024 / 1024, 2);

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

		// Get all collection directories; dot folders (.system, .cache) are not collections
		$collections = array_filter(
			scandir($datadir) ?: [],
			fn (string $item): bool => !str_starts_with($item, '.') && is_dir(PathUtils::absolutePath($datadir, $item))
		);

		foreach ($collections as $collection) {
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

		// Get all collection directories; dot folders (.system, .cache) are not collections
		$collections = array_filter(
			scandir($datadir) ?: [],
			fn (string $item): bool => !str_starts_with($item, '.') && is_dir(PathUtils::absolutePath($datadir, $item))
		);

		foreach ($collections as $collection) {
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
