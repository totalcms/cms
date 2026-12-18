<?php

namespace TotalCMS\Domain\Object\Repository;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Exception\UniqueValueException;
use TotalCMS\Domain\Object\Service\ObjectFactory;
use TotalCMS\Domain\Object\Service\ObjectFileCodec;
use TotalCMS\Domain\Property\Service\ExternalFieldStore;
use TotalCMS\Domain\Schema\Exception\MissingParentSchemaException;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaValidator;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Domain\Storage\StorageRepository;
use TotalCMS\Infrastructure\Filesystem\PathUtils;

/**
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") three read paths are
 * deliberate: cached (fetchObject), uncached for bulk index builds
 * (fetchObjectFromDisk) and uncached but memoized per request for
 * authentication (fetchObjectFresh). Folding them behind flags would hide
 * which freshness a caller gets.
 */
class ObjectRepository extends StorageRepository
{
	/**
	 * Request-level memoization cache for objects.
	 * Stores raw object data to avoid multiple cache/filesystem reads within a single request.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $requestCache = [];

	/** @var array<string,?string> collection id → body property, for this request */
	private array $bodyPropertyCache = [];

	/**
	 * Request-level memo for fetchObjectFresh(): contents read from disk in
	 * this request. Kept apart from $requestCache, whose entries may have come
	 * from the persistent cache.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $freshCache = [];

	public function __construct(
		StorageAdapterInterface $filesystem,
		private readonly ObjectFactory $factory,
		private readonly SchemaValidator $validator,
		private readonly CollectionFetcher $collectionFetcher,
		private readonly CacheManager $cacheManager,
		private readonly SchemaFetcher $schemaFetcher,
		private readonly IndexRepository $indexRepository,
		private readonly ExternalFieldStore $externalFields,
		private readonly ObjectFileCodec $codec,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($filesystem);
	}

	/**
	 * Save an object.
	 */
	public function saveObject(string $collection, ObjectData $object): void
	{
		if (in_array($object->id, ObjectData::RESERVED_NAMES)) {
			throw new \UnexpectedValueException('Cannot save object with a reserved name:' . $object->id);
		}

		$collectionInfo = $this->collectionFetcher->fetchCollection($collection);

		if (!$collectionInfo instanceof CollectionData) {
			throw new \UnexpectedValueException('Collection not found: ' . $collection);
		}

		// Every writer ends here (the saver, the updater and so every patch,
		// the cloner, the importers), so this is where a save is refused while
		// the schema has lost a parent: the object was built without that
		// parent's fields, and storing it would remove their values.
		$missing = $this->schemaFetcher->missingParents($collectionInfo->schema);
		if ($missing !== []) {
			throw new MissingParentSchemaException($collection, $collectionInfo->schema, $missing);
		}

		if ($this->validator->validateSchema($object->toArray(), $collectionInfo->schema) === false) {
			throw new \UnexpectedValueException('Invalid object data provided. Failed schema validation.', 1);
		}

		// Validate unique property constraints
		$this->validateUniqueProperties($object, $collectionInfo, $collection);

		// Externalize `external: true` code fields to sidecar files, then blank
		// them in the canonical object JSON so the value lives in one place.
		$persisted = $this->externalFields->persist($collection, $object);

		$data = $object->toArray();
		foreach ($persisted as $name) {
			$data[$name] = '';
		}
		$cacheKey = "object:{$collection}:{$object->id}";

		if ($collectionInfo->isSqlite()) {
			// The row is the object: there is no file. Written first, then
			// the caches dropped, so nothing can cache the old row after.
			$this->indexRepository->putObject($collection, $data);
			$this->invalidateObjectCache($cacheKey, $collection);

			return;
		}

		$objectFile = $this->writePath($collection, $object->id);
		$contents   = $this->codec->encode($data, $this->format($collection), $this->bodyProperty($collection));

		// The file and its row are written under one lock, the file first:
		// it is the truth, and two saves of one object at once must not
		// leave one's file with the other's row. A row that cannot be
		// written does not fail the save (see IndexRepository::putObject()).
		$this->indexRepository->putObject($collection, $data, function () use ($objectFile, $contents, $cacheKey, $collection): void {
			$this->filesystem->write($objectFile, $contents);

			// Invalidate object cache when saved (data has changed)
			$this->invalidateObjectCache($cacheKey, $collection);
		});
	}

	public function existsObject(string $collection, string $id): bool
	{
		if ($this->isSqlite($collection)) {
			return $this->indexRepository->hasObject($collection, $id);
		}

		return $this->objectPath($collection, $id) !== null;
	}

	public function fetchObject(string $collection, string $id): ?ObjectData
	{
		$cacheKey = "object:{$collection}:{$id}";

		// Try request-level cache first (fastest - in-memory)
		if (isset($this->requestCache[$cacheKey])) {
			return $this->buildObject($collection, $this->requestCache[$cacheKey]);
		}

		// Try persistent cache second (Redis/APCu/etc - fast)
		// Note: CacheManager handles disableCache() check internally
		$cached = $this->cacheManager->getComputedData($cacheKey);

		if ($cached !== null && is_array($cached)) {
			// Store in request cache for subsequent access in this request
			$this->requestCache[$cacheKey] = $cached;

			return $this->buildObject($collection, $cached);
		}

		// Cache miss - fetch from filesystem (slowest)
		$contents = $this->readContents($collection, $id);
		if ($contents !== null) {
			$this->cacheManager->storeComputedData($cacheKey, $contents, CacheManager::TTL_OBJECT_DATA);
			$this->requestCache[$cacheKey] = $contents;

			return $this->buildObject($collection, $contents);
		}

		// If object file doesn't exist, invalidate cache to prevent stale data
		$this->cacheManager->clearComputedData($cacheKey);

		return null;
	}

	/**
	 * Fetch object directly from disk, bypassing all caches.
	 * Use for bulk operations like index building where fresh data is required.
	 */
	public function fetchObjectFromDisk(string $collection, string $id): ?ObjectData
	{
		$contents = $this->readContents($collection, $id);

		return $contents === null ? null : $this->buildObject($collection, $contents);
	}

	/**
	 * The object as its file holds it, with every property: built by the
	 * factory (so a property the file lacks has its empty value), bypassing
	 * all caches, and not hydrated with external fields, which stay blank as
	 * they are in the file. This is the row the collection's table holds.
	 *
	 * @return array<string,mixed>|null null when the file is missing or unparseable
	 */
	public function fetchStored(string $collection, string $id): ?array
	{
		$contents = $this->readContents($collection, $id);

		return $contents === null ? null : $this->factory->generateObject($collection, $contents)->toArray();
	}

	/**
	 * The object a stored row is, with its external fields read from their
	 * sidecar files, as fetchObject() returns it. For writing a sqlite
	 * collection's rows out as object files: saving an object persists its
	 * external fields again, so they must be carried, not left blank.
	 *
	 * @param array<string,mixed> $stored
	 */
	public function objectFromStored(string $collection, array $stored): ObjectData
	{
		return $this->buildObject($collection, $stored);
	}

	/**
	 * An object's stored data as the collection's schema reads it now: every
	 * property the schema has, each value converted to its property's type,
	 * and anything the schema no longer has dropped. For rebuilding a sqlite
	 * collection's table from its own rows after a schema change.
	 *
	 * @param array<string,mixed> $stored
	 *
	 * @return array<string,mixed>
	 */
	public function normalizeStored(string $collection, array $stored): array
	{
		return $this->factory->generateObject($collection, $stored)->toArray();
	}

	/**
	 * Fetch an object from disk once per request, never from the persistent
	 * cache. For authentication and authorization: a hand edit to a user's
	 * password, `active` flag or groups must apply on the next request, not
	 * once a cached copy expires. Access checks load the signed-in user
	 * hundreds of times per dashboard page, so the read is memoized for the
	 * request; saves and deletes clear the memo.
	 */
	public function fetchObjectFresh(string $collection, string $id): ?ObjectData
	{
		$key = "object:{$collection}:{$id}";
		if (!isset($this->freshCache[$key])) {
			$contents = $this->readContents($collection, $id);
			if ($contents === null) {
				return null;
			}
			$this->freshCache[$key] = $contents;
		}

		return $this->buildObject($collection, $this->freshCache[$key]);
	}

	/**
	 * Build an ObjectData from raw JSON contents, then hydrate any external
	 * (file-backed) fields from their sidecar files.
	 *
	 * @param array<string,mixed> $contents
	 */
	private function buildObject(string $collection, array $contents): ObjectData
	{
		$object = $this->factory->generateObject($collection, $contents);
		$this->externalFields->hydrate($collection, $object);

		return $object;
	}

	public function deleteObject(string $collection, string $id): bool
	{
		$filesPath = $this->buildObjectFilesPath($collection, $id);

		if ($this->isSqlite($collection)) {
			// The row first: it is the object. Its uploaded files go after,
			// so a failure leaves files without an object, never the reverse.
			$deleted = $this->indexRepository->hasObject($collection, $id);
			$this->indexRepository->removeObject($collection, $id);
			$this->filesystem->deleteDirectory($filesPath);
			$this->invalidateObjectCache("object:{$collection}:{$id}", $collection);

			return $deleted;
		}

		$this->filesystem->deleteDirectory($filesPath);
		$deleted = false;

		// The file and its row go under one lock, like a save's. Whether or
		// not a file was there: a row with no file must go too.
		$this->indexRepository->removeObject($collection, $id, function () use ($collection, $id, &$deleted): void {
			foreach ([CollectionData::FORMAT_JSON, CollectionData::FORMAT_MARKDOWN] as $format) {
				$path = PathUtils::buildPath(collection: $collection, filename: $id . $this->codec->extension($format));
				if ($this->filesystem->fileExists($path)) {
					$deleted = $this->filesystem->delete($path) || $deleted;
				}
			}

			// Invalidate object cache when deleted
			if ($deleted) {
				$this->invalidateObjectCache("object:{$collection}:{$id}", $collection);
			}
		});

		return $deleted;
	}

	/**
	 * Invalidate object cache and related caches.
	 */
	private function invalidateObjectCache(string $objectCacheKey, string $collection): void
	{
		// Remove from request caches (in-memory)
		unset($this->requestCache[$objectCacheKey], $this->freshCache[$objectCacheKey]);

		// Remove the specific object from persistent cache
		$this->cacheManager->clearComputedData($objectCacheKey);

		// Also invalidate collection index cache (objects list has changed)
		$this->cacheManager->clearCollectionIndex($collection);
	}

	/**
	 * Clear every cached copy of every object in a collection: the
	 * request-level memo on this instance AND the persistent backends. Used
	 * after an index rebuild (`tcms repair:index`) so a hand-edited file's
	 * new contents are what fetchObject() returns next, not whatever was
	 * already warmed into cache from before the edit — clearCollectionIndex()
	 * alone only invalidates the index/object-id caches, not individual
	 * objects.
	 */
	public function clearCollectionCache(string $collection): void
	{
		$prefix = "object:{$collection}:";
		foreach (array_keys($this->requestCache) as $key) {
			if (str_starts_with($key, $prefix)) {
				unset($this->requestCache[$key]);
			}
		}
		foreach (array_keys($this->freshCache) as $key) {
			if (str_starts_with($key, $prefix)) {
				unset($this->freshCache[$key]);
			}
		}

		$this->cacheManager->clearCollectionObjects($collection);
	}

	/**
	 * Delete exactly the given object file (used by the format converter to
	 * remove the superseded file). Unlike deleteObject(), this never touches
	 * the object's assets folder.
	 */
	public function deleteObjectFile(string $path): bool
	{
		$collection = dirname($path);
		$id         = pathinfo($path, PATHINFO_FILENAME);

		$deleted = $this->filesystem->delete($path);
		if ($deleted) {
			$cacheKey = "object:{$collection}:{$id}";
			$this->invalidateObjectCache($cacheKey, $collection);
		}

		return $deleted;
	}

	public function copyObjectFiles(string $fromCollection, string $fromId, string $toCollection, string $toId): void
	{
		$fromPath = $this->buildObjectFilesPath($fromCollection, $fromId);
		$toPath   = $this->buildObjectFilesPath($toCollection, $toId);

		if ($this->filesystem->directoryExists($fromPath)) {
			$this->filesystem->copyDirectory($fromPath, $toPath);
		}
	}

	/**
	 * Validate unique property constraints against the collection's table.
	 *
	 * One indexed lookup per unique property, whatever the size of the
	 * collection. The property does not have to be in the schema's index
	 * list: the table has a column for every property. The lookup builds the
	 * table first when it is not built, because "no table yet" must never be
	 * read as "no duplicate".
	 *
	 * NOTE: This validation is placed in the Repository (not in a separate validator service)
	 * to avoid circular dependency issues. ObjectRepository is part of IndexSearcher's
	 * dependency chain, so we cannot use IndexSearcher or any service that depends on it.
	 *
	 * @throws UniqueValueException if duplicate value found
	 */
	private function validateUniqueProperties(ObjectData $object, CollectionData $collectionInfo, string $collection): void
	{
		// Use SchemaFetcher to get flattened schema (with inheritance resolved)
		$schema     = $this->schemaFetcher->fetchSchema($collectionInfo->schema);
		$objectData = $object->toArray();

		// Check each property for unique constraint
		foreach ($schema->properties as $property => $propertyConfig) {
			// Skip if not marked as unique
			if (!isset($propertyConfig['unique']) || $propertyConfig['unique'] !== true) {
				continue;
			}

			// Skip if property not set (isset returns false for null too),
			// and anything that is not one plain value
			$value = $objectData[$property] ?? null;
			if (!is_scalar($value) || (string)$value === '') {
				continue;
			}

			// A value stored as JSON, or a password, has no column to compare.
			if (!$this->indexRepository->database($collection)->layout()->isFilterable($property)) {
				continue;
			}

			// Any other object holding the value is a duplicate. The object
			// itself is left out, so saving it again with its own value passes.
			$others = $this->indexRepository->find(
				$collection,
				RowQuery::all()->where($property, $value)->where('id', $object->id, '!=')->limit(1),
			);

			if ($others->rows !== []) {
				$label = $propertyConfig['label'] ?? $property;
				throw new UniqueValueException((string)$label, (string)$value);
			}
		}
	}

	private function buildObjectFilesPath(string $collection, string $id): string
	{
		return PathUtils::buildPath(collection: $collection, filename: $id);
	}

	/**
	 * Not memoized here — `CollectionFetcher` already holds the request-level
	 * cache and is the single invalidation point (`clearCache()`). Memoizing
	 * a second time in this class would let a format flip mid-request (e.g.
	 * the markdown converter) go unnoticed by `writePath()`/`objectPath()`.
	 */
	private function format(string $collection): string
	{
		$info = $this->collectionFetcher->fetchCollection($collection);

		return $info instanceof CollectionData ? $info->format : CollectionData::FORMAT_JSON;
	}

	/**
	 * The collection keeps its objects as rows of its table, with no object
	 * files.
	 */
	private function isSqlite(string $collection): bool
	{
		return $this->format($collection) === CollectionData::FORMAT_SQLITE;
	}

	private function bodyProperty(string $collection): ?string
	{
		if (!array_key_exists($collection, $this->bodyPropertyCache)) {
			try {
				$schema                               = $this->schemaFetcher->fetchSchemaForCollection($collection);
				$this->bodyPropertyCache[$collection] = $this->codec->bodyProperty($schema->properties);
			} catch (\Throwable) {
				$this->bodyPropertyCache[$collection] = null;
			}
		}

		return $this->bodyPropertyCache[$collection];
	}

	/** The path a write goes to: always the collection's format. */
	private function writePath(string $collection, string $id): string
	{
		return PathUtils::buildPath(collection: $collection, filename: $id . $this->codec->extension($this->format($collection)));
	}

	/**
	 * The file the object actually has, or null. The collection's format is
	 * tried first, then the other extension, so a half-converted collection
	 * and a file dropped in by hand both load.
	 *
	 * Always null for a sqlite collection, which has no object files: a
	 * caller that needs the object itself reads it with fetchStored().
	 */
	public function objectPath(string $collection, string $id): ?string
	{
		$preferred = $this->format($collection);
		if ($preferred === CollectionData::FORMAT_SQLITE) {
			return null;
		}

		return $this->objectFile($collection, $id, $preferred);
	}

	/**
	 * An object file with the id, whatever format the collection has now.
	 * For the format converter: after a collection becomes sqlite its old
	 * object files are still there to remove, and objectPath() no longer
	 * names them.
	 */
	public function objectFile(string $collection, string $id, string $preferred = CollectionData::FORMAT_JSON): ?string
	{
		$other     = $preferred === CollectionData::FORMAT_MARKDOWN ? CollectionData::FORMAT_JSON : CollectionData::FORMAT_MARKDOWN;
		foreach ([$preferred, $other] as $format) {
			$path = PathUtils::buildPath(collection: $collection, filename: $id . $this->codec->extension($format));
			if ($this->filesystem->fileExists($path)) {
				return $path;
			}
		}

		return null;
	}

	/** Format of an existing file, from its extension. */
	private function formatOf(string $path): string
	{
		return str_ends_with($path, '.md') ? CollectionData::FORMAT_MARKDOWN : CollectionData::FORMAT_JSON;
	}

	/** @return array<string,mixed>|null null when the object is not there, or its file is unparseable */
	private function readContents(string $collection, string $id): ?array
	{
		if ($this->isSqlite($collection)) {
			return $this->indexRepository->getObject($collection, $id);
		}

		$path = $this->objectPath($collection, $id);
		if ($path === null) {
			return null;
		}
		try {
			$data = $this->codec->decode($this->filesystem->read($path), $this->formatOf($path), $this->bodyProperty($collection));
			// The file name is the object's identity, not whatever an `id:`
			// line in hand-edited frontmatter says (it's optional, and wrong
			// or absent values must not matter). Applies to both formats so a
			// stray/mismatched `id` in a JSON file can't confuse it either.
			$data['id'] = $id;

			return $data;
		} catch (\UnexpectedValueException $e) {
			$this->logger->warning('Skipping unreadable object file', [
				'collection' => $collection,
				'id'         => $id,
				'path'       => $path,
				'error'      => $e->getMessage(),
			]);

			return null;
		}
	}
}
