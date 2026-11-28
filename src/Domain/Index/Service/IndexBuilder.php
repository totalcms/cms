<?php

namespace TotalCMS\Domain\Index\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Index\Data\IndexData;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabase;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

/**
 * Builds a collection's table from its object files.
 *
 * A save writes its own row, so a build is not part of saving any more. It
 * runs when the table is missing or was never built, when a property changed
 * kind, and when someone asks for it: `tcms repair:index`, the admin's
 * Rebuild Index button, the end of an import, a deploy.
 *
 * The build fills a second table and swaps it in at the end, so listings keep
 * answering from the old rows while it reads.
 */
class IndexBuilder
{
	/**
	 * Seconds before a build starts from which a file counts as changed
	 * during it. Re-reading a few recent files costs little; missing one
	 * writes a stale row over a save.
	 */
	private const CHANGE_MARGIN = 2;

	/**
	 * Above this many objects buildIndex() returns an empty IndexData instead
	 * of the listing, so a large collection is not read back into memory for
	 * a caller that only wanted the build. Callers that need the listing read
	 * it from the repository (IndexReader does).
	 */
	private const LISTING_THRESHOLD = 500;

	/** Objects read between forced garbage collections. */
	private const GC_BATCH_SIZE = 100;

	private readonly LoggerInterface $logger;

	/**
	 * Ids skipped by the per-object catch blocks in the most recent
	 * buildIndex() call. Reset at the start of every call, so a caller reads
	 * it immediately after buildIndex() returns. Not readonly: unlike every
	 * other property here (each a fixed collaborator handed in once at
	 * construction), this one tracks per-call results and is reassigned on
	 * every buildIndex() call.
	 *
	 * Keyed on the id, so an object read again under the lock is not counted
	 * twice (a numeric id is an int key, as PHP casts it).
	 *
	 * @var array<string,true>
	 */
	private array $skippedIds = [];

	/**
	 * Rows written by the most recent build.
	 */
	private int $indexedCount = 0;

	/**
	 * Collections this process is building right now. Reading an object can
	 * ask for its own collection's index (a calculated field, a listener),
	 * and the rebuild lock is not reentrant: a second build of the same
	 * collection from inside the first would wait on itself for ever.
	 *
	 * @var array<string,true>
	 */
	private array $building = [];

	public function __construct(
		private readonly IndexRepository $storage,
		private readonly ObjectFetcher $objectFetcher,
		private readonly CollectionSaver $collectionSaver,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory
			->channelLogger(LogChannel::IndexBuilder);
	}

	/**
	 * Ids skipped (unreadable/unparseable) by the most recent buildIndex()
	 * call for any collection. Cleared at the start of each buildIndex() —
	 * read it right after calling.
	 *
	 * @return list<string>
	 */
	public function lastSkippedIds(): array
	{
		return array_map(strval(...), array_keys($this->skippedIds));
	}

	/**
	 * How many objects the most recent build put in the table.
	 */
	public function lastIndexedCount(): int
	{
		return $this->indexedCount;
	}

	/**
	 * Build the collection's table from its object files, whatever state the
	 * table is in.
	 *
	 * @return IndexData the listing, or an empty IndexData above LISTING_THRESHOLD
	 */
	public function buildIndex(string $collection): IndexData
	{
		$this->skippedIds = [];

		if (isset($this->building[$collection])) {
			return new IndexData();
		}

		$this->storage->withRebuildLock($collection, function () use ($collection): void {
			$this->rebuild($collection);
		});

		return $this->afterBuild($collection);
	}

	/**
	 * Build the table only when it needs it: it is missing, was never built,
	 * or a property changed kind. The cheap call for "make sure there is an
	 * index": when several requests find it missing at once, the first
	 * builds and the others find it built.
	 */
	public function syncLayout(string $collection): void
	{
		if (isset($this->building[$collection]) || $this->storage->isBuilt($collection)) {
			return;
		}

		$this->skippedIds = [];

		$built = $this->storage->withRebuildLock($collection, function () use ($collection): bool {
			// Another process may have built it while this one waited.
			if ($this->storage->isBuilt($collection)) {
				return false;
			}
			$this->rebuild($collection);

			return true;
		});

		if ($built) {
			$this->afterBuild($collection);
		}
	}

	/**
	 * A collection's schema was saved. The listing may now hold other
	 * properties (the index list changed), so its cached copies go; the
	 * table is rebuilt only if a property changed kind.
	 */
	public function schemaChanged(string $collection): void
	{
		$this->storage->forgetIndex($collection);
		$this->syncLayout($collection);
		$this->storage->forgetIndex($collection);
	}

	/**
	 * Called holding the rebuild lock.
	 */
	private function rebuild(string $collection): void
	{
		$this->building[$collection] = true;

		try {
			$this->fill($collection);
		} finally {
			unset($this->building[$collection]);
		}
	}

	private function fill(string $collection): void
	{
		$this->logger->info('Starting index build', [
			'collection' => $collection,
		]);

		// The files are read without the index lock, so saves keep writing
		// their rows while a large collection is read. Anything written from
		// here on has a modified time at or after $since, and is read again
		// under the lock just before the tables are swapped. $since starts a
		// little early: a save's file keeps the time its temp file was
		// written, which can be just before a rename that lands after the
		// build read the old file.
		$since = time() - self::CHANGE_MARGIN;

		// Bypass cache to ensure we get the current filesystem state.
		// Cached IDs may include deleted objects or miss newly added ones.
		$objectIds = $this->storage->fetchObjectIdsFromDisk($collection);

		// A database SQLite cannot read is deleted by this check, so the
		// build starts a new one. A rebuild is how a damaged copy is repaired.
		$this->storage->isBuilt($collection);

		$database = $this->storage->database($collection);

		$this->logger->info('Index build object count', [
			'collection'   => $collection,
			'object_count' => count($objectIds),
		]);

		$database->beginRebuild();

		$read = 0;
		foreach ($objectIds as $id) {
			$this->addStored($collection, $id, $database);

			if (++$read % self::GC_BATCH_SIZE === 0) {
				gc_collect_cycles();
			}
		}

		$this->indexedCount = $this->storage->withIndexLock($collection, function () use ($collection, $objectIds, $since, $database): int {
			[$changed, $gone] = $this->changesSince($collection, $objectIds, $since);

			foreach (array_keys($gone) as $id) {
				unset($this->skippedIds[$id]);
				$database->removeFromRebuild((string)$id);
			}

			// Changed since the read, new since the listing, or unreadable
			// then and changed since: read again, and leave out what cannot
			// be read now.
			foreach (array_keys($changed) as $id) {
				unset($this->skippedIds[$id]);
				$database->removeFromRebuild((string)$id);
				$this->addStored($collection, (string)$id, $database);
			}

			$count = $database->finishRebuild();
			$this->storage->forgetIndex($collection);

			return $count;
		});

		$this->logger->info('Index build complete', [
			'collection'    => $collection,
			'indexed_count' => $this->indexedCount,
		]);
	}

	/**
	 * After the rebuild lock is released: the count, then the listing.
	 */
	private function afterBuild(string $collection): IndexData
	{
		// Reset totalObjects to the count on disk. It writes only when the
		// count is actually off, and it recounts under the meta lock: the
		// listing the build took may be stale by now.
		$this->collectionSaver->recountTotalObjects($collection);

		if ($this->indexedCount > self::LISTING_THRESHOLD) {
			return new IndexData();
		}

		return $this->storage->fetchIndex($collection) ?? new IndexData();
	}

	/**
	 * What changed on disk since an unlocked read of $readIds began at
	 * $since. Called under the index lock. Keys are ids (a numeric id is an
	 * int key, as PHP casts it).
	 *
	 * @param array<string> $readIds
	 *
	 * @return array{array<string,true>, array<string,true>} ids to read again (changed or new), ids deleted
	 */
	private function changesSince(string $collection, array $readIds, int $since): array
	{
		// A file this process wrote or stat'd earlier must not report a
		// cached modified time.
		clearstatcache();
		$times   = $this->storage->fetchObjectFileTimes($collection);
		$read    = array_fill_keys($readIds, true);
		$changed = [];
		foreach ($times as $id => $time) {
			// Times are whole seconds, so a write in the same second as the
			// start counts as changed: reading it again is harmless.
			if ($time >= $since || !isset($read[$id])) {
				$changed[$id] = true;
			}
		}

		return [$changed, array_diff_key($read, $times)];
	}

	/**
	 * Read one object as its file holds it, with every property, and add it
	 * to the rebuild. An object that cannot be read or cannot be stored is
	 * left out and recorded in skippedIds: one bad file must not stop the
	 * build of a whole collection.
	 */
	private function addStored(string $collection, string $id, CollectionDatabase $database): void
	{
		try {
			$object = $this->objectFetcher->fetchStored($collection, $id);
		} catch (\Throwable $e) {
			$this->skip($collection, $id, $e);

			return;
		}

		// Only what is wrong with this object is caught here. A database that
		// cannot be written, or a rebuild that another one overtook, is not
		// this object's fault and ends the build.
		try {
			$database->addToRebuild($object);
		} catch (\InvalidArgumentException $e) {
			$this->skip($collection, $id, $e);
		}
	}

	private function skip(string $collection, string $id, \Throwable $e): void
	{
		// Skip objects that fail to load (e.g., type mismatches after schema changes)
		// Log the error but continue building with the remaining valid objects
		$this->skippedIds[$id] = true;
		$this->logger->warning('Skipping object during index build due to error', [
			'collection' => $collection,
			'object_id'  => $id,
			'error'      => $e->getMessage(),
			'exception'  => $e::class,
		]);
	}
}
