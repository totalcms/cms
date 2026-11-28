<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Migration\Migration;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\JobQueue\Service\JobQueuer;
use TotalCMS\Domain\Migration\Contract\MigrationInterface;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Infrastructure\Filesystem\PathUtils;

/**
 * Moves a site from `.index.json` to the collection table.
 *
 * Each collection's index used to be one JSON file, read and rewritten whole.
 * It is now a table in `{collection}/.collection.sqlite`, built from the
 * object files. This removes the old file, which nothing reads any more, and
 * queues a build of the table for the next job run.
 *
 * Nothing waits for that build: a collection read before it has run builds
 * its table on that read, as a missing index always did. Queueing only moves
 * the cost of the first build off a visitor's request where it can.
 *
 * The old lock file (`.index.json.lock`) is left where it is. A lock file is
 * never deleted: a process waiting on it would be handed a different lock
 * from the one the holder has.
 */
final readonly class SqliteIndexMigration implements MigrationInterface
{
	private const string OLD_INDEX = '.index.json';

	public function __construct(
		private CollectionLister $collectionLister,
		private StorageAdapterInterface $filesystem,
		private JobQueuer $jobQueuer,
		private LoggerInterface $logger,
	) {
	}

	public function id(): string
	{
		return 'sqlite-index';
	}

	public function description(): string
	{
		return 'Replace each collection\'s .index.json with its table.';
	}

	public function run(): int
	{
		$changed = 0;

		foreach ($this->collectionLister->listAllCollections() as $collection) {
			$oldIndex = PathUtils::buildPath(collection: $collection->id, filename: self::OLD_INDEX);
			if (!$this->filesystem->fileExists($oldIndex)) {
				continue;
			}

			$this->filesystem->delete($oldIndex);
			$this->jobQueuer->queueBuildIndex($collection->id);
			$this->logger->info('Removed the old index file and queued a build of the collection table', [
				'collection' => $collection->id,
			]);
			$changed++;
		}

		return $changed;
	}
}
