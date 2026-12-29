<?php

declare(strict_types=1);

namespace TotalCMS\Domain\ImageWorks\Cache\Service;

use TotalCMS\Infrastructure\Filesystem\PathUtils;
use TotalCMS\Support\Config;

/**
 * When each cached render was last served, kept in the file's own access
 * time.
 *
 * The disk cannot be trusted with it: a `noatime` mount never records a
 * read, and macOS records only the first one after a write. So the render
 * path says when it serves a cached file ({@see served()}), and that sets
 * the access time, at most once a day for each file.
 *
 * Nothing is known about the days before that began. {@see since()} is when
 * it did, and no render counts as used earlier: without it, the first
 * cleanup on a disk that never recorded reads would find every render
 * unused and delete the whole cache.
 */
final readonly class ImageCacheUsage
{
	public const int DAY = 86400;

	/** In the system folder: the time recording began, as a Unix timestamp. */
	private const string SINCE_FILE = 'imageworks-cache/since';

	public function __construct(
		private Config $config,
	) {
	}

	/**
	 * A cached render is being served. `$path` is its path in the data
	 * folder, as Glide gives it.
	 *
	 * Never throws and never warns: a file this cannot mark only looks
	 * unused, is cleared one day and is made again when it is asked for.
	 */
	public function served(string $path): void
	{
		try {
			$file  = PathUtils::absolutePath($this->config->datadir, $path);
			$atime = @fileatime($file);
			if ($atime === false || time() - $atime < self::DAY) {
				return;
			}

			// The modification time stays: it is when the render was made.
			$mtime = @filemtime($file);
			if ($mtime !== false) {
				@touch($file, $mtime, time());
			}

			// A site with no cron, and nobody on the Image Cache page, starts
			// its clock here.
			$this->since();
		} catch (\Throwable) {
			// Serving the image matters more than noting that it was served.
		}
	}

	/**
	 * When this site began to record what it serves, started now when it
	 * has not been yet.
	 */
	public function since(): int
	{
		$file  = $this->config->systemDir() . '/' . self::SINCE_FILE;
		$since = is_file($file) ? (int)@file_get_contents($file) : 0;
		if ($since > 0) {
			return $since;
		}

		// Unwritable: the answer is "now" on every call, so nothing is ever
		// found unused, which is the safe way to be wrong.
		$since = time();
		if (!is_dir(dirname($file))) {
			@mkdir(dirname($file), 0755, true);
		}
		@file_put_contents($file, (string)$since, LOCK_EX);

		return $since;
	}

	/**
	 * When a render was last served, or made if it never was: never earlier
	 * than `$since`.
	 */
	public function lastUsed(\SplFileInfo $render, int $since): int
	{
		return max((int)$render->getATime(), (int)$render->getMTime(), $since);
	}
}
