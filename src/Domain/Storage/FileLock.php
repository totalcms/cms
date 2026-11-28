<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage;

use TotalCMS\Infrastructure\Filesystem\FileUtils;
use TotalCMS\Infrastructure\Filesystem\PathUtils;
use TotalCMS\Infrastructure\Filesystem\UnsafePathException;

/**
 * The site's locks: an exclusive flock on an empty file, held for the whole
 * of a read → change → write cycle so two processes changing the same thing
 * cannot each overwrite the other's change. Atomic writes alone stop torn
 * reads, not lost updates.
 *
 * A lock is named by what it guards, as a path relative to the datadir
 * (`blog/.meta.json`, `.system/apikeys.json`), and every lock file is kept
 * under DIR in a folder tree that mirrors those paths. None sits beside the
 * file it guards: a collection folder holds a collection, and one place holds
 * what backups, sync and exports have no use for.
 *
 * DIR is inside the data folder, not the temp folder: servers that share the
 * data must share its locks.
 *
 * A lock file is not deleted when its lock is released: deleting one while
 * another process waits on it would hand the two of them different locks.
 * Those nobody holds are removed once a day, safely, by {@see sweep()}.
 */
final readonly class FileLock
{
	/** Where every lock file is kept, relative to the datadir. */
	public const string DIR = '.system/locks/';

	/** The lock a job run holds: one runner at a time. For {@see file()}. */
	public const string JOBS = '.system/processJobs';

	/** The lock an automations tick holds. For {@see file()}. */
	public const string AUTOMATIONS = '.system/processAutomations';

	/** Written in DIR when the unused lock files were last removed. */
	private const string SWEEP_MARKER = '.swept';

	private const int SWEEP_INTERVAL = 86400;

	/** Opening again after a file was deleted under the lock; once is the case that happens. */
	private const int ATTEMPTS = 5;

	public function __construct(private string $datadir)
	{
	}

	/**
	 * Run $fn while holding the lock for $path (relative to the datadir).
	 *
	 * @template T
	 *
	 * @param callable(): T $fn
	 *
	 * @return T
	 */
	public function withLock(string $path, callable $fn): mixed
	{
		$handle = $this->acquire($path);

		try {
			return $fn();
		} finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	/**
	 * The absolute path of the lock file for $path, its folder made. For a
	 * caller that takes the lock its own way: a cron run that must not wait
	 * for the run before it (ProcessLock), or a check of whether one is
	 * running.
	 */
	public function file(string $path): string
	{
		$lockPath = PathUtils::absolutePath($this->datadir, self::lockPath($path));

		if (!FileUtils::ensureDirectory(dirname($lockPath))) {
			throw new \RuntimeException("Unable to create the directory for the lock of {$path}");
		}

		return $lockPath;
	}

	/**
	 * Where the lock file for $path is, relative to the datadir. A path
	 * inside `.system` is filed under `system`, so the tree has no hidden
	 * folder in it.
	 */
	public static function lockPath(string $path): string
	{
		$path = ltrim(str_replace('\\', '/', $path), '/');
		if (str_starts_with($path, '.system/')) {
			$path = 'system/' . substr($path, 8);
		}

		return self::DIR . $path . '.lock';
	}

	/**
	 * Run $fn while holding the lock for one record of a collection, held
	 * for a read → change → write of that record. Two records never wait on
	 * each other. A collection or an id that is not one path segment is
	 * refused with an UnsafePathException; whatever $fn throws passes through.
	 *
	 * @template T
	 *
	 * @param callable(): T $fn
	 *
	 * @return T
	 */
	public function withRecordLock(string $collection, string $id, callable $fn): mixed
	{
		foreach ([$collection, $id] as $segment) {
			if ($segment === '') {
				throw new UnsafePathException('Invalid filename');
			}
			PathUtils::assertSegment($segment);
		}

		return $this->withLock($collection . '/' . $id, $fn);
	}

	/**
	 * Delete the lock files nobody holds, at most once a day. A lock file is
	 * made for every order, cart and upload and nothing else removes one, so
	 * without this their number only grows. The job runner calls it.
	 *
	 * A file is deleted only while this holds its lock, and whoever takes a
	 * lock checks afterwards that its file is still the one on disk
	 * ({@see acquire()}), so a request that opened a file a moment before it
	 * was deleted does not end up alone with a lock nobody else can see.
	 * Folders are kept: there is one per collection, and removing one could
	 * pull it from under a request about to make a file in it.
	 *
	 * Never throws: a sweep that fails is tried again tomorrow.
	 *
	 * @return int how many lock files were removed
	 */
	public function sweep(): int
	{
		try {
			$root   = rtrim(PathUtils::absolutePath($this->datadir, self::DIR), '/');
			$marker = $root . '/' . self::SWEEP_MARKER;
			if (!is_dir($root) || (is_file($marker) && time() - (int)filemtime($marker) < self::SWEEP_INTERVAL)) {
				return 0;
			}

			// Marked first: a sweep that fails part-way waits a day like any other.
			touch($marker);

			// The cron entry points take these their own way, with no check
			// after it (ProcessLock), and there are only ever the two.
			$kept    = [$this->file(self::JOBS), $this->file(self::AUTOMATIONS)];
			$removed = 0;
			$files   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

			foreach ($files as $file) {
				if (!$file instanceof \SplFileInfo || !$file->isFile() || !str_ends_with($file->getFilename(), '.lock') || in_array($file->getPathname(), $kept, true)) {
					continue;
				}
				$removed += $this->removeIfFree($file->getPathname());
			}

			return $removed;
		} catch (\Throwable) {
			return 0;
		}
	}

	private function removeIfFree(string $lockPath): int
	{
		$handle = @fopen($lockPath, 'r');
		if ($handle === false) {
			return 0;
		}

		try {
			// Not waiting: a lock somebody holds is in use.
			if (!flock($handle, LOCK_EX | LOCK_NB)) {
				return 0;
			}

			return self::isCurrent($handle, $lockPath) && @unlink($lockPath) ? 1 : 0;
		} finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	/**
	 * The open file is the one at the path now. False when the file was
	 * deleted (and perhaps made again) after it was opened: a lock on it
	 * would be a lock nobody else can take.
	 *
	 * @param resource $handle
	 */
	private static function isCurrent($handle, string $lockPath): bool
	{
		clearstatcache(true, $lockPath);
		$open   = fstat($handle);
		$onDisk = @stat($lockPath);

		return $open !== false && $onDisk !== false && $open['ino'] === $onDisk['ino'] && $open['dev'] === $onDisk['dev'];
	}

	/**
	 * Open the lock file for $path and wait for its lock.
	 *
	 * The file is checked once the lock is held: {@see sweep()} may have
	 * deleted it between the open and the lock, and then the lock is on a
	 * file no other process will ever open. It is opened again, and that
	 * one is the lock.
	 *
	 * @return resource
	 */
	private function acquire(string $path)
	{
		$lockPath = $this->file($path);

		for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
			// A lock file another user made (root, running `tcms` or cron) can be
			// read but not written. Reading is enough: the lock is on the file,
			// not in it. Without this every save in the collection failed.
			$handle = @fopen($lockPath, 'c');
			if ($handle === false) {
				$handle = @fopen($lockPath, 'r');
			}
			if ($handle === false) {
				throw new \RuntimeException("Unable to open the lock file for {$path}");
			}
			if (!flock($handle, LOCK_EX)) {
				fclose($handle);

				throw new \RuntimeException("Unable to lock {$path}");
			}
			if (self::isCurrent($handle, $lockPath)) {
				return $handle;
			}

			flock($handle, LOCK_UN);
			fclose($handle);
		}

		throw new \RuntimeException("Unable to lock {$path}");
	}
}
