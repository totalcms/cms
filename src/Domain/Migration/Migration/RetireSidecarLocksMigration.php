<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Migration\Migration;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Migration\Contract\MigrationInterface;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Infrastructure\Filesystem\PathUtils;

/**
 * Removes the lock files of versions that kept each one beside the file it
 * guarded (`blog/.meta.json.lock`, `.system/apikeys.json.lock`).
 *
 * Every lock file is under `.system/locks` now (FileLock), so the old ones
 * lock nothing and would sit in every collection folder for good. Only names
 * this app itself made are removed: a file a user uploaded that ends in
 * `.lock` is theirs, and ImageWorks' render slots are still in use.
 *
 * Safe while the site is serving: once this version's code runs, nothing
 * opens these files again.
 */
final readonly class RetireSidecarLocksMigration implements MigrationInterface
{
	/** Beside a collection's settings, its old index, and the guard on making an object. */
	private const array IN_COLLECTION = ['.meta.json.lock', '.index.json.lock', '.create.lock', '.collection.db.lock', '.collection.db.rebuild.lock'];

	/** What the cron entry points held. */
	private const array PROCESS = ['.processJobs.lock', '.processAutomations.lock'];

	private const string SYSTEM = '.system';

	public function __construct(
		private CollectionLister $collectionLister,
		private string $datadir,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function id(): string
	{
		return 'retire-sidecar-locks';
	}

	#[\Override]
	public function description(): string
	{
		return 'Remove the lock files kept beside the files they guarded; locks are in .system/locks now.';
	}

	#[\Override]
	public function run(): int
	{
		$removed = 0;

		foreach ($this->collectionLister->listAllCollections() as $collection) {
			foreach (self::IN_COLLECTION as $name) {
				$removed += $this->remove(PathUtils::absolutePath($this->datadir, PathUtils::buildPath(collection: $collection->id, filename: $name)));
			}
		}

		$removed += $this->removeFromSystem();

		if ($removed > 0) {
			$this->logger->info('Removed lock files that are no longer used', ['count' => $removed]);
		}

		return $removed;
	}

	/**
	 * The locks of the JSON stores anywhere under `.system` (`*.json.lock`),
	 * and the two the cron entry points held.
	 */
	private function removeFromSystem(): int
	{
		$system = PathUtils::absolutePath($this->datadir, self::SYSTEM);
		if (!is_dir($system)) {
			return 0;
		}

		$locks   = rtrim(PathUtils::absolutePath($this->datadir, FileLock::DIR), '/');
		$removed = 0;
		$files   = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
			new \RecursiveDirectoryIterator($system, \FilesystemIterator::SKIP_DOTS),
			static fn (\SplFileInfo $entry): bool => $entry->getPathname() !== $locks,
		));

		foreach ($files as $file) {
			if (!$file instanceof \SplFileInfo || !$file->isFile()) {
				continue;
			}
			$name = $file->getFilename();
			if (str_ends_with($name, '.json.lock') || ($file->getPath() === $system && in_array($name, self::PROCESS, true))) {
				$removed += $this->remove($file->getPathname());
			}
		}

		return $removed;
	}

	private function remove(string $path): int
	{
		return is_file($path) && @unlink($path) ? 1 : 0;
	}
}
