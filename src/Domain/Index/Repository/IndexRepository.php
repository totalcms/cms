<?php

namespace TotalCMS\Domain\Index\Repository;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Index\Data\IndexData;
use TotalCMS\Domain\Index\Exception\IndexWriteException;
use TotalCMS\Domain\Storage\Exception\CorruptedStorageFileException;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabase;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\RowResult;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Domain\Storage\StorageRepository;
use TotalCMS\Infrastructure\Filesystem\PathUtils;

/**
 * A collection's index: one row per object in the collection's table
 * (`{collection}/.collection.sqlite`).
 *
 * fetchIndex() returns what it always has, the listed properties of every
 * object, with the request cache and the persistent cache in front. The table
 * also answers lookups (find()) without reading every row into PHP, and a
 * save writes one row (putObject()) where it used to rewrite the whole index.
 *
 * For a json or markdown collection the table is a copy of the object files.
 * A copy that is missing, was never built, or is damaged is not an error: the
 * index is then "not there", and the reader rebuilds it from the files.
 *
 * For a sqlite collection the table is the data. getObject() and hasObject()
 * read an object from it, a damaged database is reported and never deleted,
 * and a rebuild copies the table's own rows.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") Listing, lookup, row writes and the two locks are one concern: everything that touches a collection's table goes through here, so the lock rules are in one place.
 */
class IndexRepository extends StorageRepository
{
	/**
	 * Request-level memoization cache for indexes.
	 * Stores IndexData objects to avoid multiple cache/filesystem reads within a single request.
	 *
	 * @var array<string,IndexData>
	 */
	private array $requestCache = [];

	/**
	 * @param \Closure(string): void $build builds a collection's table from its
	 *                                      object files. A closure, because the
	 *                                      builder depends on ObjectRepository,
	 *                                      which depends on this class
	 */
	public function __construct(
		StorageAdapterInterface $filesystem,
		private readonly CacheManager $cacheManager,
		private readonly FileLock $fileLock,
		private readonly CollectionDatabases $databases,
		private readonly \Closure $build,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($filesystem);
	}

	/**
	 * Run $fn holding the collection's index lock. Every row write happens
	 * under it, so two writers never depend on SQLite's own locks, which a
	 * network mount cannot be trusted with. The lock is not reentrant: code
	 * that already holds it writes through database() and must not call
	 * putObject() or removeObject().
	 *
	 * @template T
	 *
	 * @param callable(): T $fn
	 *
	 * @return T
	 */
	public function withIndexLock(string $collection, callable $fn): mixed
	{
		return $this->fileLock->withLock($this->buildIndexPath($collection), $fn);
	}

	/**
	 * Run $fn holding the collection's rebuild lock, so two rebuilds of one
	 * collection never fill the same second table. Held for a whole rebuild,
	 * and taken before the index lock, never while holding it. Saves do not
	 * take it: they keep writing rows while a rebuild reads.
	 *
	 * @template T
	 *
	 * @param callable(): T $fn
	 *
	 * @return T
	 */
	public function withRebuildLock(string $collection, callable $fn): mixed
	{
		return $this->fileLock->withLock($this->buildIndexPath($collection) . '.rebuild', $fn);
	}

	/**
	 * The collection has a table that is built and matches its schema. A
	 * database that cannot be read is deleted here and counts as not built.
	 */
	public function isBuilt(string $collection): bool
	{
		if (!$this->databases->exists($collection)) {
			return false;
		}

		try {
			return !$this->databases->for($collection)->needsRebuild();
		} catch (CorruptedStorageFileException $exception) {
			$this->discardDamaged($collection, $exception);

			return false;
		}
	}

	/**
	 * The listed properties of every object, or null when the collection has
	 * no built table (the caller builds one; see IndexReader).
	 */
	public function fetchIndex(string $collection): ?IndexData
	{
		$cacheKey = "index:{$collection}";

		// Try request-level cache first (fastest - in-memory)
		if (isset($this->requestCache[$cacheKey])) {
			return $this->requestCache[$cacheKey];
		}

		// Try persistent cache second (Redis/APCu/etc - fast)
		$cached = $this->cacheManager->getComputedData($cacheKey);

		if ($cached !== null && is_array($cached)) {
			// Reconstruct IndexData from cached array of objects
			try {
				$indexData = new IndexData($cached);
				// Store in request cache for subsequent access in this request
				$this->requestCache[$cacheKey] = $indexData;

				return $indexData;
			} catch (\Exception) {
				// Cache contains invalid data, fall through to filesystem
			}
		}

		// Cache miss - read the table (slowest)
		$indexData = $this->readListing($collection);

		// Cache the index objects array for 30 minutes (indexes change when objects are added/removed)
		if ($indexData !== null) {
			if ($indexData->objects->isEmpty()) {
				// Clear cache if index is empty to prevent serving stale data
				$this->cacheManager->clearComputedData($cacheKey);
			} else {
				// Cache non-empty indexes in both caches
				$this->cacheManager->storeComputedData($cacheKey, $indexData->objects->toArray(), CacheManager::TTL_INDEX_DATA);
				$this->requestCache[$cacheKey] = $indexData;
			}
		}

		return $indexData;
	}

	/**
	 * The index as the table holds it, bypassing every cache, for checking it
	 * against the object files. Null when the table was never built; throws
	 * CorruptedStorageFileException when the database cannot be read.
	 */
	public function fetchIndexFromDisk(string $collection): ?IndexData
	{
		if (!$this->databases->exists($collection)) {
			return null;
		}

		$database = $this->databases->for($collection);

		return $database->isBuilt() ? new IndexData(iterator_to_array($database->listed(), false)) : null;
	}

	/**
	 * Write an object's row. Takes the index lock.
	 *
	 * The row is written whether or not the table has been built: until a
	 * build finishes fetchIndex() answers null and the reader builds, and the
	 * build reads this object's file like any other.
	 *
	 * @param array<string,mixed> $object every property, as the object file holds it
	 *
	 * @throws IndexWriteException when the row cannot be written
	 */
	public function putObject(string $collection, array $object): void
	{
		$this->writeRow($collection, (string)($object['id'] ?? ''), function () use ($collection, $object): void {
			// A sqlite collection's table holds every object it has from its
			// first row on, so it is built from the start: there is nothing
			// else to build it from later.
			$isNewData = !$this->databases->exists($collection) && $this->databases->holdsData($collection);
			$database  = $this->databases->for($collection);

			if ($isNewData) {
				$database->beginRebuild();
				$database->finishRebuild();
			}

			$database->upsert($object);
		});
	}

	/**
	 * One object of a sqlite collection, with every property, or null when
	 * the collection holds none with the id. Never from a cache.
	 *
	 * @return array<string,mixed>|null
	 */
	public function getObject(string $collection, string $id): ?array
	{
		return $this->databases->exists($collection) ? $this->databases->for($collection)->get($id) : null;
	}

	public function hasObject(string $collection, string $id): bool
	{
		return $this->databases->exists($collection) && $this->databases->for($collection)->exists($id);
	}

	/**
	 * The collection's table is its data (a sqlite collection), not a copy
	 * of object files.
	 */
	public function holdsData(string $collection): bool
	{
		return $this->databases->holdsData($collection);
	}

	/**
	 * Every id in the collection's table, whether or not a build has
	 * finished, bypassing all caches. For a sqlite collection this is what
	 * fetchObjectIdsFromDisk() is for a collection of files.
	 *
	 * @return list<string>
	 */
	public function fetchObjectIdsFromTable(string $collection): array
	{
		return $this->databases->tableIds($collection, false) ?? [];
	}

	/**
	 * Remove an object's row. Takes the index lock.
	 *
	 * @throws IndexWriteException when the row cannot be removed
	 */
	public function removeObject(string $collection, string $id): void
	{
		$this->writeRow($collection, $id, function () use ($collection, $id): void {
			if ($this->databases->exists($collection)) {
				$this->databases->for($collection)->delete($id);
			}
		});
	}

	/**
	 * Run one row write under the index lock, then drop the cached listing.
	 *
	 * A failure is reported, never swallowed: for a file-format collection
	 * the object file is already written by now, and a save that quietly
	 * left a stale listing would hide the fault behind it (a full disk, a
	 * database locked past its timeout).
	 *
	 * @param \Closure(): void $write
	 *
	 * @throws IndexWriteException
	 */
	private function writeRow(string $collection, string $id, \Closure $write): void
	{
		try {
			$this->withIndexLock($collection, $write);
		} catch (\PDOException|CorruptedStorageFileException $exception) {
			$this->logger->error('An index row could not be written', [
				'collection' => $collection,
				'id'         => $id,
				'error'      => $exception->getMessage(),
			]);

			throw new IndexWriteException($exception);
		} finally {
			$this->invalidateIndexCache($collection);
		}
	}

	/**
	 * The rows that match a query. The table is built first when it is not:
	 * a lookup that answered "nothing" for a table that was never built would
	 * let a duplicate past the unique check.
	 */
	public function find(string $collection, RowQuery $query): RowResult
	{
		return $this->builtDatabase($collection)->find($query);
	}

	/**
	 * The collection's database, for the index builder: it fills and swaps
	 * the table itself, holding the index lock where it must.
	 */
	public function database(string $collection): CollectionDatabase
	{
		return $this->databases->for($collection);
	}

	/**
	 * Close the collection's database so the next use opens it again. After
	 * a collection changed format: a table that is the data is opened to
	 * sync every commit to disk, a copy is not.
	 */
	public function reopenDatabase(string $collection): void
	{
		$this->databases->forget($collection);
		$this->invalidateIndexCache($collection);
	}

	/**
	 * Drop the cached copies of a collection's index. After the table was
	 * changed through database().
	 */
	public function forgetIndex(string $collection): void
	{
		$this->invalidateIndexCache($collection);
	}

	/**
	 * Get an array of object IDs in.
	 *
	 * @return array<string>
	 */
	public function fetchObjectIds(string $collection): array
	{
		// Try cache first (Redis preferred for fast access)
		$cacheKey = "object_ids:{$collection}";
		$cached   = $this->cacheManager->getComputedData($cacheKey);

		if ($cached !== null && is_array($cached)) {
			return $cached;
		}

		// Cache miss - the table when it is built, else the files. A table
		// that is not built and has no files beside it is a sqlite collection
		// waiting for a rebuild: its rows are still all it has.
		$objectIds = $this->idsFromTable($collection) ?? $this->objectIdsFromFiles($collection);
		if ($objectIds === []) {
			$objectIds = $this->idsFromTable($collection, false) ?? [];
		}

		if ($objectIds === []) {
			// Clear cache if no objects to prevent serving stale data
			$this->cacheManager->clearComputedData($cacheKey);
		} else {
			// Cache object IDs for 15 minutes (changes when objects are added/removed)
			$this->cacheManager->storeComputedData($cacheKey, $objectIds, CacheManager::TTL_OBJECT_IDS);
		}

		return $objectIds;
	}

	/**
	 * Get an array of object IDs directly from disk, bypassing all caches.
	 * Used by index rebuilding to ensure accurate filesystem state.
	 *
	 * @return array<string>
	 */
	public function fetchObjectIdsFromDisk(string $collection): array
	{
		$objectIds = $this->objectIdsFromFiles($collection);

		// Update cache with fresh filesystem data
		$cacheKey = "object_ids:{$collection}";
		if ($objectIds === []) {
			$this->cacheManager->clearComputedData($cacheKey);
		} else {
			$this->cacheManager->storeComputedData($cacheKey, $objectIds, CacheManager::TTL_OBJECT_IDS);
		}

		return $objectIds;
	}

	/**
	 * Object ids on disk with their file's last-modified time — the newer
	 * one when an id has both a .json and a .md file. Not cached.
	 *
	 * @return array<string,int> id => Unix time (a numeric id is an int key)
	 */
	public function fetchObjectFileTimes(string $collection): array
	{
		$times = [];
		foreach ($this->filesystem->listFileTimes($collection) as $path => $time) {
			$id = $this->objectIdFromFile(basename((string)$path));
			if ($id !== null) {
				$times[$id] = max($time, $times[$id] ?? 0);
			}
		}

		return $times;
	}

	/**
	 * Invalidate index-related caches for a collection.
	 */
	private function invalidateIndexCache(string $collection): void
	{
		// Clear request cache (in-memory)
		unset($this->requestCache["index:{$collection}"]);

		// Clear persistent index data cache
		$this->cacheManager->clearComputedData("index:{$collection}");

		// Clear object IDs cache (index changes usually mean object list changed)
		$this->cacheManager->clearComputedData("object_ids:{$collection}");
	}

	/**
	 * The file the index lock guards: the collection's database.
	 */
	private function buildIndexPath(string $collection): string
	{
		return PathUtils::buildPath(collection: $collection, filename: CollectionDatabases::FILE);
	}

	/**
	 * The listing from the table, or null when the table is not there, was
	 * never built or needs a rebuild.
	 */
	private function readListing(string $collection): ?IndexData
	{
		if (!$this->databases->exists($collection)) {
			return null;
		}

		try {
			$database = $this->databases->for($collection);
			if ($database->needsRebuild()) {
				return null;
			}

			return new IndexData(iterator_to_array($database->listed(), false));
		} catch (CorruptedStorageFileException $exception) {
			$this->discardDamaged($collection, $exception);

			return null;
		}
	}

	/**
	 * The ids in a built table, or null when there is none to read. Read
	 * without the collection's layout: this is called while a collection is
	 * being read (its object count), before a layout can exist.
	 *
	 * @return list<string>|null
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") passed straight to the registry's one query
	 */
	private function idsFromTable(string $collection, bool $builtOnly = true): ?array
	{
		try {
			return $this->databases->tableIds($collection, $builtOnly);
		} catch (CorruptedStorageFileException) {
			// Not discarded here. Counting objects happens whenever a
			// collection is read, and `tcms repair:index --check` must still
			// find the damaged file to report it. The listing and the build
			// paths discard it.
			return null;
		}
	}

	/**
	 * The collection's database with a table that is built and current,
	 * building it from the object files when it is not.
	 */
	private function builtDatabase(string $collection): CollectionDatabase
	{
		if (!$this->isBuilt($collection)) {
			($this->build)($collection);
		}

		return $this->databases->for($collection);
	}

	/**
	 * Delete a database that SQLite will not read. The table is a copy of the
	 * object files, so the next build puts it back.
	 *
	 * Never for a sqlite collection: its database is the only copy of its
	 * objects, damaged or not. There the damage is reported, and what to do
	 * about the file is for a person to decide.
	 *
	 * @throws CorruptedStorageFileException for a sqlite collection
	 */
	private function discardDamaged(string $collection, CorruptedStorageFileException $exception): void
	{
		if ($this->databases->holdsData($collection)) {
			throw $exception;
		}

		$this->logger->warning('A collection database could not be read and will be rebuilt from the object files', [
			'collection' => $collection,
			'error'      => $exception->getMessage(),
		]);

		$this->withIndexLock($collection, function () use ($collection): void {
			$this->databases->destroy($collection);
		});

		$this->invalidateIndexCache($collection);
	}

	/**
	 * Object ids from the files in a collection directory: `{id}.json` and
	 * `{id}.md`, each id once, dot-prefixed files skipped.
	 *
	 * @return array<string>
	 */
	private function objectIdsFromFiles(string $collection): array
	{
		$ids = [];
		foreach ($this->filesystem->listFiles($collection) as $path) {
			$id = $this->objectIdFromFile(basename($path));
			if ($id !== null) {
				// Keyed on the id to dedupe a .json/.md pair for the same
				// id down to one entry. PHP casts a numeric-string key
				// like "1" to the int 1, so array_keys() alone would hand
				// back an int here — cast back to string on the way out.
				$ids[$id] = true;
			}
		}

		return array_map(strval(...), array_keys($ids));
	}

	/**
	 * The object id a file in a collection directory holds, or null when it
	 * holds none (a dot-file, or neither .json nor .md).
	 */
	private function objectIdFromFile(string $name): ?string
	{
		if (str_starts_with($name, '.')) {
			return null;
		}
		foreach (['.json', '.md'] as $ext) {
			if (str_ends_with($name, $ext)) {
				return substr($name, 0, -strlen($ext));
			}
		}

		return null;
	}
}
