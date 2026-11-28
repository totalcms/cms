<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Object\Service;

use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Repository\ObjectRepository;

/**
 * Service.
 */
readonly class ObjectFetcher
{
	public function __construct(private ObjectRepository $storage)
	{
	}

	/**
	 * Get a collection object.
	 */
	public function fetchObject(string $collection, string $id): ObjectData
	{
		$object = $this->storage->fetchObject($collection, $id);

		if (!$object instanceof ObjectData) {
			throw new \UnexpectedValueException("Unable to fetch object $collection/$id");
		}

		return $object;
	}

	/**
	 * The object as it is stored, with every property: built by the factory,
	 * never from a cache, and with external fields left blank as the stored
	 * copy has them. What a collection's table holds a row of.
	 *
	 * @return array<string,mixed>
	 */
	public function fetchStored(string $collection, string $id): array
	{
		$object = $this->storage->fetchStored($collection, $id);

		if ($object === null) {
			throw new \UnexpectedValueException("Unable to fetch object $collection/$id");
		}

		return $object;
	}

	/**
	 * Stored data as the collection's schema reads it now (see
	 * ObjectRepository::normalizeStored()).
	 *
	 * @param array<string,mixed> $stored
	 *
	 * @return array<string,mixed>
	 */
	public function normalizeStored(string $collection, array $stored): array
	{
		return $this->storage->normalizeStored($collection, $stored);
	}

	/**
	 * Get a collection object directly from disk, bypassing all caches.
	 * Use for bulk operations like index building where fresh data is required.
	 */
	public function fetchObjectFromDisk(string $collection, string $id): ObjectData
	{
		$object = $this->storage->fetchObjectFromDisk($collection, $id);

		if (!$object instanceof ObjectData) {
			throw new \UnexpectedValueException("Unable to fetch object $collection/$id");
		}

		return $object;
	}

	/**
	 * Get a collection object from disk, read once per request and never from
	 * the persistent cache. Authentication and authorization load users this
	 * way, so a hand edit to a user file applies on the next request.
	 */
	public function fetchObjectFresh(string $collection, string $id): ObjectData
	{
		$object = $this->storage->fetchObjectFresh($collection, $id);

		if (!$object instanceof ObjectData) {
			throw new \UnexpectedValueException("Unable to fetch object $collection/$id");
		}

		return $object;
	}

	/**
	 * get a collection object.
	 */
	public function existsObject(string $collection, string $id): bool
	{
		return $this->storage->existsObject($collection, $id);
	}

	/**
	 * Clear every cached copy of every object in a collection (request-level
	 * and persistent). Used by IndexBuilder after a rebuild, so a hand-edited
	 * file's new contents are what the next fetchObject() call returns.
	 */
	public function clearCollectionCache(string $collection): void
	{
		$this->storage->clearCollectionCache($collection);
	}
}
