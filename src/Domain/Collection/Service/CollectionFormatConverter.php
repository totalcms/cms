<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Collection\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Repository\CollectionRepository;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Repository\ObjectFiles;
use TotalCMS\Domain\Object\Repository\ObjectRepository;
use TotalCMS\Domain\Storage\Sqlite\TableSync;

/**
 * Rewrite every object of a collection in another storage format.
 *
 * Between json and markdown the collection's format flag flips FIRST, so
 * ObjectRepository starts writing the target extension at once. Both are
 * files, every object loads throughout, and a run that was interrupted is
 * finished by running it again: which objects still need converting is
 * decided by each file's extension, not by the flag.
 *
 * To and from sqlite the flag flips LAST. One side of that conversion is the
 * only copy of the objects, so the other side is written and checked in
 * full while the collection still is what it was, and a run that stops
 * anywhere before the flag leaves the collection exactly as it was.
 */
readonly class CollectionFormatConverter
{
	/** How often a conversion out of sqlite starts over when the collection was written to meanwhile. */
	private const int ATTEMPTS = 3;

	public function __construct(
		private CollectionFetcher $collectionFetcher,
		private CollectionRepository $collections,
		private ObjectRepository $objects,
		private IndexRepository $index,
		private IndexBuilder $indexBuilder,
		private CollectionFormatGuard $formatGuard,
		private ObjectFiles $files,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @throws \DomainException for an unknown format, a data folder that cannot hold a database, a schema
	 *                          that cannot be a sqlite collection's or has lost a parent, or a collection
	 *                          written to while it converts
	 * @throws \UnexpectedValueException for an unknown collection
	 */
	public function convert(string $collectionId, string $to, bool $dryRun = false): ConversionReport
	{
		$to = strtolower(trim($to));
		if (!in_array($to, CollectionData::FORMATS, true)) {
			throw new \DomainException(sprintf("Unknown storage format '%s'. Use one of: %s.", $to, implode(', ', CollectionData::FORMATS)));
		}
		$collection = $this->collectionFetcher->fetchCollection($collectionId);
		if (!$collection instanceof CollectionData) {
			throw new \UnexpectedValueException("Collection not found: {$collectionId}");
		}
		$this->formatGuard->assertSchemaComplete($collectionId, $collection->schema);
		$from = $collection->format;

		if ($from === $to) {
			return $from === CollectionData::FORMAT_SQLITE
				? new ConversionReport($collectionId, $from, $to, 0, count($this->index->fetchObjectIdsFromTable($collectionId)), [], $dryRun)
				: $this->convertFiles($collection, $to, $dryRun);
		}

		return match (true) {
			$to === CollectionData::FORMAT_SQLITE   => $this->intoSqlite($collection, $dryRun),
			$from === CollectionData::FORMAT_SQLITE => $this->outOfSqlite($collection, $to, $dryRun),
			default                                 => $this->convertFiles($collection, $to, $dryRun),
		};
	}

	/**
	 * Between json and markdown: each object is written in the new format
	 * and its old file removed.
	 */
	private function convertFiles(CollectionData $collection, string $to, bool $dryRun): ConversionReport
	{
		$collectionId = $collection->id;
		$from         = $collection->format;

		if (!$dryRun && $from !== $to) {
			// Flip first so ObjectRepository writes the target extension; the
			// old files still resolve by existence while we work through them.
			// Which objects still need converting is decided below by each
			// file's actual extension, not by this flag — so a re-run (after
			// an interruption, or simply run again) finishes whatever is left.
			$this->setFormat($collectionId, $to);
		}

		$converted = 0;
		$skipped   = 0;
		/** @var array<string,string> $failed id => reason ('read' or 'write') */
		$failed = [];
		$ids    = $this->index->fetchObjectIdsFromDisk($collectionId);

		foreach ($ids as $id) {
			$oldPath = $this->objects->objectPath($collectionId, $id);
			if ($oldPath === null) {
				$failed[$id] = 'read';
				$this->logger->error('collection:convert could not read an object; left as is', ['collection' => $collectionId, 'id' => $id, 'reason' => 'read']);
				continue;
			}
			if ($this->formatOfPath($oldPath) === $to) {
				$skipped++;
				continue;
			}
			$object = $this->objects->fetchObjectFromDisk($collectionId, $id);
			if (!$object instanceof ObjectData) {
				$failed[$id] = 'read';
				$this->logger->error('collection:convert could not read an object; left as is', ['collection' => $collectionId, 'id' => $id, 'reason' => 'read']);
				continue;
			}
			if ($dryRun) {
				$converted++;
				continue;
			}
			try {
				$this->objects->saveObject($collectionId, $object);
			} catch (\Throwable $e) {
				$failed[$id] = 'write';
				$this->logger->error('collection:convert could not write an object; left as is', ['collection' => $collectionId, 'id' => $id, 'reason' => 'write', 'error' => $e->getMessage()]);
				continue;
			}
			$converted++;
			$newPath = $this->objects->objectPath($collectionId, $id);
			if ($newPath !== null && $newPath !== $oldPath) {
				$this->objects->deleteObjectFile($oldPath);
			}
		}

		if (!$dryRun && $converted > 0) {
			$this->indexBuilder->buildIndex($collectionId);
		}

		return new ConversionReport($collectionId, $from, $to, $converted, $skipped, $failed, $dryRun);
	}

	/**
	 * From object files into the table.
	 *
	 * Nothing is removed until everything is known to be in the table. The
	 * table is rebuilt from the files. Then every row is compared with its
	 * file, written again from the file when it differs, and read back: what
	 * is checked is that the table holds exactly what the file says. Only
	 * when all of them do, and the collection has the same objects it had
	 * when this began, does it become sqlite and its object files go.
	 *
	 * @throws \DomainException when the data folder cannot hold a database, the schema has two properties
	 *                          that differ only by case, or objects came or went while this ran
	 */
	private function intoSqlite(CollectionData $collection, bool $dryRun): ConversionReport
	{
		$collectionId = $collection->id;
		$from         = $collection->format;
		$to           = CollectionData::FORMAT_SQLITE;

		$this->formatGuard->assertSiteSupportsSqlite();
		$this->formatGuard->assertSchemaFitsSqlite($collection->schema, array_keys($this->index->database($collectionId)->layout()->columns));

		$ids = $this->index->fetchObjectIdsFromDisk($collectionId);
		if ($dryRun) {
			return new ConversionReport($collectionId, $from, $to, count($ids), 0, [], true);
		}

		$this->indexBuilder->buildIndex($collectionId);

		/** @var array<string,string> $failed id => 'read' (the file) or 'verify' (the row) */
		$failed = [];
		$paths  = [];
		foreach ($ids as $id) {
			$stored = $this->objects->fetchStored($collectionId, $id);
			if ($stored === null) {
				$failed[$id] = 'read';
				$this->logger->error('collection:convert could not read an object; nothing was converted', ['collection' => $collectionId, 'id' => $id, 'reason' => 'read']);
				continue;
			}
			if (!$this->rowHolds($collectionId, $id, $stored)) {
				$failed[$id] = 'verify';
				$this->logger->error('collection:convert found a row that does not hold what its object file says; nothing was converted', ['collection' => $collectionId, 'id' => $id, 'reason' => 'verify']);
				continue;
			}
			$paths[$id] = $this->objects->objectPath($collectionId, $id);
		}

		if ($failed !== []) {
			return new ConversionReport($collectionId, $from, $to, 0, 0, $failed, false);
		}

		// Under the lock every save takes: from the moment the objects are
		// counted to the moment the rows are the objects, nothing is saved.
		$flipped = $this->index->withIndexLock($collectionId, function () use ($collectionId, $ids, $to): bool {
			if (!$this->sameIds($ids, $this->index->fetchObjectIdsFromDisk($collectionId)) || !$this->sameIds($ids, $this->index->fetchObjectIdsFromTable($collectionId))) {
				return false;
			}
			$this->setFormat($collectionId, $to);

			return true;
		});
		if (!$flipped) {
			throw new \DomainException(sprintf("'%s' changed while it was being converted: objects were added or removed. Nothing was converted. Run it again when nothing is writing to the collection.", $collectionId));
		}

		// The rows were written as a copy, which does not wait for the disk.
		// Before the files go, the rows are made to be on it.
		$this->index->database($collectionId)->connection()->checkpoint();

		foreach ($paths as $path) {
			if ($path !== null) {
				$this->objects->deleteObjectFile($path);
			}
		}
		// A request that was already under way when the format changed may
		// have written a file as well as its row.
		$this->files->removeExcept($collectionId, [], $from);

		return new ConversionReport($collectionId, $from, $to, count($paths), 0, [], false);
	}

	/**
	 * The collection's row for the object is exactly $stored, after being
	 * written from it if it was not.
	 *
	 * Written and read back, not only compared: a file read twice is not
	 * always the same twice. A property the object has no value for can get
	 * one made at read time (an image's upload date, a date that defaults to
	 * now), and the row built a second ago holds the value made then.
	 *
	 * @param array<string,mixed> $stored
	 */
	private function rowHolds(string $collectionId, string $id, array $stored): bool
	{
		if ($this->index->getObject($collectionId, $id) === $stored) {
			return true;
		}

		try {
			$this->index->putObject($collectionId, $stored);

			return $this->index->getObject($collectionId, $id) === $stored;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * @param array<int|string> $one
	 * @param array<int|string> $other
	 */
	private function sameIds(array $one, array $other): bool
	{
		$one   = array_map(strval(...), $one);
		$other = array_map(strval(...), $other);
		sort($one, SORT_STRING);
		sort($other, SORT_STRING);

		return $one === $other;
	}

	/**
	 * From the table back into object files.
	 *
	 * Every row is written as a file while the collection is still sqlite,
	 * where an object file means nothing. Rows are only read: no object is
	 * saved again, so one an ordinary save would refuse still gets its file,
	 * and nothing a request writes meanwhile is written over. Then, under the
	 * lock every save takes, and only if no other process changed the table
	 * since the first row was read, the stray files go and the collection
	 * takes its new format. If the table did change, the files are written
	 * again. The rows stay, as the copy of the files.
	 *
	 * @throws \DomainException when the collection was written to during every attempt
	 */
	private function outOfSqlite(CollectionData $collection, string $to, bool $dryRun): ConversionReport
	{
		$collectionId = $collection->id;
		$from         = CollectionData::FORMAT_SQLITE;

		if ($dryRun) {
			return new ConversionReport($collectionId, $from, $to, count($this->index->fetchObjectIdsFromTable($collectionId)), 0, [], true);
		}

		$database   = $this->index->database($collectionId);
		$connection = $database->connection();
		$sync       = new TableSync($database->layout());

		for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
			$version        = $connection->dataVersion();
			[$ids, $failed] = $this->writeFiles($collectionId, $to);

			if ($failed !== []) {
				$this->files->removeExcept($collectionId, [], $to);

				return new ConversionReport($collectionId, $from, $to, 0, 0, $failed, false);
			}

			$flipped = $this->index->withIndexLock($collectionId, function () use ($collectionId, $connection, $sync, $version, $ids, $to): bool {
				if ($connection->dataVersion() !== $version) {
					return false;
				}

				// Files left by an earlier run, or by a request under way
				// when the collection became sqlite: an object since deleted
				// must not come back as a file.
				$this->files->removeExcept($collectionId, $ids, $to);
				// The mark goes before the format: stopped between the two,
				// the collection is still sqlite and marks itself again.
				$sync->clearMeta($connection, TableSync::DATA_MARK);
				$this->setFormat($collectionId, $to);

				return true;
			});

			if ($flipped) {
				return new ConversionReport($collectionId, $from, $to, count($ids), 0, [], false);
			}
		}

		$this->files->removeExcept($collectionId, [], $to);

		throw new \DomainException(sprintf("'%s' was written to each time it was being converted. Nothing was converted. Run it again when nothing is writing to the collection.", $collectionId));
	}

	/**
	 * Write every row of a sqlite collection as an object file.
	 *
	 * @return array{list<string>, array<string,string>} the ids written, and id => 'read' or 'write' for those that failed
	 */
	private function writeFiles(string $collectionId, string $format): array
	{
		$ids    = [];
		$failed = [];

		foreach ($this->index->fetchObjectIdsFromTable($collectionId) as $id) {
			$id  = (string)$id;
			$row = $this->index->getObject($collectionId, $id);
			if ($row === null) {
				// Deleted since the ids were listed. The check under the lock
				// sees that the table changed.
				continue;
			}

			try {
				$this->files->write($collectionId, $row, $format);
				$ids[] = $id;
			} catch (\Throwable $e) {
				$failed[$id] = 'write';
				$this->logger->error('collection:convert could not write an object; the collection stays sqlite', ['collection' => $collectionId, 'id' => $id, 'reason' => 'write', 'error' => $e->getMessage()]);
			}
		}

		return [$ids, $failed];
	}

	/**
	 * Change the collection's stored format. Only here: CollectionSaver
	 * refuses to. The record is read again under its own lock and only its
	 * format changed: the copy this conversion started with is as old as the
	 * conversion is long, and its object counter may be behind by now. The
	 * database is reopened, since a table that is the data syncs every
	 * commit to disk and a copy does not.
	 */
	private function setFormat(string $collectionId, string $format): void
	{
		$this->collections->withMetaLock($collectionId, function () use ($collectionId, $format): void {
			$collection = $this->collections->fetchCollection($collectionId);
			if (!$collection instanceof CollectionData) {
				throw new \UnexpectedValueException("Collection not found: {$collectionId}");
			}
			$collection->format = $format;
			$this->collections->saveCollection($collection);
		});
		$this->collectionFetcher->clearCache($collectionId);
		$this->index->reopenDatabase($collectionId);
	}

	/** The storage format of an existing object file, from its extension. */
	private function formatOfPath(string $path): string
	{
		return str_ends_with($path, '.md') ? CollectionData::FORMAT_MARKDOWN : CollectionData::FORMAT_JSON;
	}
}
