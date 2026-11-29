<?php

namespace TotalCMS\Domain\Collection\Repository;

use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFactory;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaValidator;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Domain\Storage\StorageFilesystemAdapter;
use TotalCMS\Domain\Storage\StorageRepository;
use TotalCMS\Infrastructure\Filesystem\PathUtils;

/**
 * Repository.
 */
class CollectionRepository extends StorageRepository
{
	private const string META_FILE = '.meta.json';

	/**
	 * The constructor.
	 *
	 * @param StorageFilesystemAdapter $filesystem The filesystem factory
	 */
	public function __construct(
		StorageAdapterInterface $filesystem,
		private readonly CollectionFactory $factory,
		private readonly SchemaValidator $validator,
		private readonly CacheManager $cacheManager,
		private readonly IndexRepository $indexRepository,
		private readonly FileLock $fileLock,
	) {
		parent::__construct($filesystem);
	}

	/**
	 * Run $fn holding the collection's metadata lock, so two saves changing
	 * the counts at once cannot each write over the other's change.
	 *
	 * @template T
	 *
	 * @param callable(): T $fn
	 *
	 * @return T
	 */
	public function withMetaLock(string $collection, callable $fn): mixed
	{
		return $this->fileLock->withLock($this->buildMetaPath($collection), $fn);
	}

	/**
	 * List all Collections.
	 *
	 * @return array<CollectionData>
	 */
	public function listAllCollections(): array
	{
		// Try cache first (Redis preferred for fast access)
		$cached = $this->cacheManager->getComputedData('collections_list');

		if ($cached !== null && is_array($cached)) {
			// Convert cached data back to CollectionData objects
			$collections = [];
			foreach ($cached as $collectionArray) {
				if (is_array($collectionArray)) {
					$collections[] = $this->factory->generateCollection($collectionArray);
				}
			}

			return $collections;
		}

		// Cache miss - fetch from filesystem
		// Check if directory exists before trying to list it (prevents auto-creation during setup)
		if (!$this->filesystem->directoryExists('')) {
			// Directory doesn't exist - return empty array and cache it
			$this->cacheManager->storeComputedData('collections_list', [], CacheManager::TTL_COLLECTIONS_LIST);

			return [];
		}

		$collections = [];
		foreach ($this->filesystem->listDirectories('') as $id) {
			$collection = $this->fetchCollection($id);
			if ($collection == null) {
				continue;
			}
			$collections[] = $collection;
		}

		// Directory order is the filesystem's: alphabetical on APFS, hash order
		// on ext4. Sort by id so the admin sidebar, cms.collection.list() and
		// every grouped view read the same on every host — and so a test that
		// passes on a Mac passes on CI. Cached in this order, so the cache
		// path needs no sort of its own.
		usort($collections, static fn (CollectionData $a, CollectionData $b): int => strnatcmp(mb_strtolower($a->id), mb_strtolower($b->id)));

		// Always cache the result, even if empty
		// This ensures consistent behavior and prevents null cache values
		$collectionsArray = array_map(fn (CollectionData $collection): array => $collection->toArray(), $collections);
		$this->cacheManager->storeComputedData('collections_list', $collectionsArray, CacheManager::TTL_COLLECTIONS_LIST);

		return $collections;
	}

	public function fetchCollection(string $collection): ?CollectionData
	{
		$metaFile       = $this->buildMetaPath($collection);
		$collectionData = $this->fetchAndDeserialize($metaFile, CollectionData::class);

		if ($collectionData === null) {
			return null;
		}

		// Directory name and collection id must match. A mismatch means the
		// directory is a stray copy (e.g. `dataviews-bkp/` with id="dataviews"
		// from a manual backup) — `listAllCollections` would otherwise return
		// the same id twice and downstream registrars like the MCP resource
		// registrar crash on the duplicate URI. Treat as not-found so the
		// caller gets a clean miss and the stale directory is invisible.
		//
		// `id` is a typed property with no default, so a collection.json that
		// never carried one (hand-edited, truncated write) leaves it
		// uninitialized and a bare read fatals. `isset()` covers that: a meta
		// file too broken to name itself is the same clean miss.
		if (!isset($collectionData->id) || $collectionData->id !== $collection) {
			return null;
		}

		// Auto-calculate totalObjects if missing or zero (backward compatibility + self-healing)
		// Calculate in-memory only - values persist on next normal save operation
		// Recalculating for zero is cheap (empty directory scan) and catches stale counts
		if ($collectionData->totalObjects <= 0) {
			$collectionData->totalObjects          = $this->calculateObjectCount($collection);
			$collectionData->totalObjectsRecounted = true;
		}

		return $collectionData;
	}

	/**
	 * Calculate the number of objects in a collection.
	 * Uses fetchObjectIds() which is much lighter than loading the full index.
	 */
	private function calculateObjectCount(string $collection): int
	{
		try {
			// Use fetchObjectIds() instead of fetchIndex() - avoids loading potentially large index files
			$objectIds = $this->indexRepository->fetchObjectIds($collection);

			return count($objectIds);
		} catch (\Exception) {
			// No index or error reading - return 0
			return 0;
		}
	}

	public function deleteCollection(string $collection): bool
	{
		$metaFile = $this->buildMetaPath($collection);

		$result = $this->filesystem->delete($metaFile);

		// Clear caches after deleting collection
		if ($result) {
			$this->cacheManager->clearComputedData('collections_list');
			$this->cacheManager->clearCollectionIndex($collection);
		}

		return $result;
	}

	/**
	 * Verify that a collection exists.
	 */
	public function collectionExists(string $collection): bool
	{
		$metaFile = $this->buildMetaPath($collection);

		return $this->filesystem->fileExists($metaFile);
	}

	/**
	 * Fetch a collection.
	 *
	 * @throws \DomainException
	 */
	public function getCollection(string $collectionName): CollectionData
	{
		$collection = $this->fetchCollection($collectionName);

		if (!$collection instanceof CollectionData) {
			throw new \DomainException(sprintf('Collection does not exist: %s', $collectionName));
		}
		if ($collection->isValid() === false) {
			throw new \DomainException(sprintf('Collection is invalid: %s', $collectionName));
		}

		return $collection;
	}

	/**
	 * Save a Collection.
	 *
	 * @param CollectionData $collection The collection to save
	 */
	public function saveCollection(CollectionData $collection): void
	{
		if (in_array($collection->id, CollectionData::RESERVED_NAMES)) {
			throw new \UnexpectedValueException('Cannot save collection with a reserved name');
		}

		if ($this->validator->validateSchema($collection->toArray(), 'collection') === false) {
			throw new \UnexpectedValueException('Invalid Collection data provided. Failed schema validation.', 1);
		}

		$jsonContent = $collection->toJson();
		$metaFile    = $this->buildMetaPath($collection->id);

		$this->filesystem->write($metaFile, $jsonContent);

		// Clear caches after saving collection
		$this->cacheManager->clearComputedData('collections_list');
		$this->cacheManager->clearCollectionIndex($collection->id);
	}

	public function isReservedCollection(string $collectionId): bool
	{
		return in_array($collectionId, SchemaData::RESERVED_SCHEMAS);
	}

	/**
	 * Create a collection for a reserved collection.
	 *
	 * @param string $collectionId The collection id
	 */
	public function saveReservedCollection(string $collectionId): void
	{
		if ($this->isReservedCollection($collectionId)) {
			$collection = $this->factory->generateReservedCollection($collectionId);
			$this->saveCollection($collection);
		}
	}

	/**
	 * The collection's settings exactly as stored, including keys this version
	 * no longer models, for a migration that reads a retired setting. Empty
	 * when the file is missing or not a JSON object.
	 *
	 * @return array<string,mixed>
	 */
	public function fetchStoredMeta(string $collection): array
	{
		$file = $this->buildMetaPath($collection);
		if (!$this->filesystem->fileExists($file)) {
			return [];
		}

		$decoded = json_decode($this->filesystem->read($file), true);

		return is_array($decoded) ? $decoded : [];
	}

	private function buildMetaPath(string $collection): string
	{
		return PathUtils::buildPath(collection: $collection, filename: self::META_FILE);
	}
}
