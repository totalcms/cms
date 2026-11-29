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
 * It is now a table in `{collection}/.collection.db`, built from the
 * object files. This queues a build of the table for every collection that
 * still has the old file, so the next job run builds them.
 *
 * Nothing waits for that build: a collection read before it has run builds
 * its table on that read, as a missing index always did. Queueing only moves
 * the cost of the first build off a visitor's request where it can.
 *
 * The old file is not removed here. The build removes it when the table is
 * complete (IndexBuilder), and until then its presence is what says the
 * table cannot be trusted: a site that is updated, rolled back to a version
 * that writes `.index.json` and no rows, and updated again has tables that
 * call themselves built and are missing rows. This migration runs once, so
 * it could not catch that; the file does, every time.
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

	#[\Override]
	public function id(): string
	{
		return 'sqlite-index';
	}

	#[\Override]
	public function description(): string
	{
		return 'Replace each collection\'s .index.json with its table.';
	}

	#[\Override]
	public function run(): int
	{
		$changed = 0;

		foreach ($this->collectionLister->listAllCollections() as $collection) {
			$oldIndex = PathUtils::buildPath(collection: $collection->id, filename: self::OLD_INDEX);
			if (!$this->filesystem->fileExists($oldIndex)) {
				continue;
			}

			$this->jobQueuer->queueBuildIndex($collection->id);
			$this->logger->info('Queued a build of the collection table to replace the old index file', [
				'collection' => $collection->id,
			]);
			$changed++;
		}

		return $changed;
	}
}
