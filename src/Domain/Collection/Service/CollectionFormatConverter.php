<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Collection\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Repository\CollectionRepository;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Repository\ObjectRepository;
use TotalCMS\Domain\Storage\Sqlite\SqliteSupportCheck;

/**
 * Rewrite every object of a collection in the other storage format.
 *
 * Order matters for safety: the collection's format flag flips FIRST — before
 * any object is rewritten — so ObjectRepository starts writing the target
 * extension immediately, and only through the repository (CollectionSaver
 * refuses to change it). A run is resumable: which objects still need
 * conversion is decided by each file's actual extension, not by the flag, so
 * an interrupted run (or one restarted after a crash) picks up exactly where
 * it left off — objects already in the target format are skipped, and every
 * object still loads throughout because the new file is written before the
 * old one is deleted.
 */
readonly class CollectionFormatConverter
{
	public function __construct(
		private CollectionFetcher $collectionFetcher,
		private CollectionRepository $collections,
		private ObjectRepository $objects,
		private IndexRepository $index,
		private IndexBuilder $indexBuilder,
		private SqliteSupportCheck $sqliteSupport,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @throws \DomainException for an unknown format, or a data folder that cannot hold a database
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
			$this->setFormat($collection, $to);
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
	 * Nothing is removed until everything is known to be in the table: the
	 * table is rebuilt from the files, every row is read back and compared
	 * with its file, and only when all of them match does the collection
	 * become sqlite and its object files go. One object that cannot be read,
	 * or one row that differs, and the collection is left exactly as it was.
	 *
	 * @throws \DomainException when the data folder cannot hold a database
	 */
	private function intoSqlite(CollectionData $collection, bool $dryRun): ConversionReport
	{
		$collectionId = $collection->id;
		$from         = $collection->format;
		$to           = CollectionData::FORMAT_SQLITE;

		$failure = $this->sqliteSupport->failure();
		if ($failure !== null) {
			throw new \DomainException('This site cannot use the SQLite storage format. ' . $failure);
		}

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
			if ($this->index->getObject($collectionId, $id) !== $stored) {
				$failed[$id] = 'verify';
				$this->logger->error('collection:convert found a row that differs from its object file; nothing was converted', ['collection' => $collectionId, 'id' => $id, 'reason' => 'verify']);
				continue;
			}
			$paths[$id] = $this->objects->objectPath($collectionId, $id);
		}

		if ($failed !== [] || count($this->index->fetchObjectIdsFromTable($collectionId)) !== count($ids)) {
			return new ConversionReport($collectionId, $from, $to, 0, 0, $failed, false);
		}

		// From here the rows are the objects.
		$this->setFormat($collection, $to);

		foreach ($paths as $path) {
			if ($path !== null) {
				$this->objects->deleteObjectFile($path);
			}
		}
		// An object created between the listing above and the change of
		// format has a row (its save wrote one) and a file nobody listed.
		foreach ($this->index->fetchObjectIdsFromDisk($collectionId) as $id) {
			$path = $this->objects->objectFile($collectionId, $id, $from);
			if ($path !== null && $this->index->hasObject($collectionId, $id)) {
				$this->objects->deleteObjectFile($path);
			}
		}

		return new ConversionReport($collectionId, $from, $to, count($paths), 0, [], false);
	}

	/**
	 * From the table back into object files.
	 *
	 * The collection takes its new format first, so each object is saved as
	 * a file by the ordinary save. If any object cannot be written, the
	 * files written so far are removed and the collection is sqlite again:
	 * its rows were never touched, so nothing is lost and nothing is half
	 * converted. On success the rows stay, as the copy of the files.
	 */
	private function outOfSqlite(CollectionData $collection, string $to, bool $dryRun): ConversionReport
	{
		$collectionId = $collection->id;
		$from         = CollectionData::FORMAT_SQLITE;
		$ids          = $this->index->fetchObjectIdsFromTable($collectionId);

		if ($dryRun) {
			return new ConversionReport($collectionId, $from, $to, count($ids), 0, [], true);
		}

		// Read every row before the format changes: afterwards the object
		// services look for files.
		$rows = [];
		foreach ($ids as $id) {
			$rows[$id] = $this->index->getObject($collectionId, $id);
		}

		$this->setFormat($collection, $to);

		/** @var array<string,string> $failed */
		$failed  = [];
		$written = [];
		foreach ($rows as $id => $row) {
			try {
				if ($row === null) {
					throw new \UnexpectedValueException('The row could not be read.');
				}
				$this->objects->saveObject($collectionId, $this->objects->objectFromStored($collectionId, $row));
				$written[] = (string)$id;
			} catch (\Throwable $e) {
				$failed[(string)$id] = 'write';
				$this->logger->error('collection:convert could not write an object; the collection stays sqlite', ['collection' => $collectionId, 'id' => $id, 'reason' => 'write', 'error' => $e->getMessage()]);
			}
		}

		if ($failed !== []) {
			foreach ($written as $id) {
				$path = $this->objects->objectPath($collectionId, $id);
				if ($path !== null) {
					$this->objects->deleteObjectFile($path);
				}
			}
			$this->setFormat($collection, $from);

			return new ConversionReport($collectionId, $from, $to, 0, 0, $failed, false);
		}

		return new ConversionReport($collectionId, $from, $to, count($written), 0, [], false);
	}

	/**
	 * Change the collection's stored format. Only here: CollectionSaver
	 * refuses to. The database is reopened, since a table that is the data
	 * syncs every commit to disk and a copy does not.
	 */
	private function setFormat(CollectionData $collection, string $format): void
	{
		$collection->format = $format;
		$this->collections->saveCollection($collection);
		$this->collectionFetcher->clearCache($collection->id);
		$this->index->reopenDatabase($collection->id);
	}

	/** The storage format of an existing object file, from its extension. */
	private function formatOfPath(string $path): string
	{
		return str_ends_with($path, '.md') ? CollectionData::FORMAT_MARKDOWN : CollectionData::FORMAT_JSON;
	}
}
