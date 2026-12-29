<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Object\Repository;

use TotalCMS\Domain\Index\Repository\IndexRepository;

/**
 * The objects of a sqlite collection: each is a row of the collection's
 * table, and there is no file.
 */
final readonly class TableObjectStore implements ObjectStore
{
	public function __construct(
		private IndexRepository $index,
	) {
	}

	#[\Override]
	public function read(string $collection, string $id): ?array
	{
		return $this->index->getObject($collection, $id);
	}

	#[\Override]
	public function exists(string $collection, string $id): bool
	{
		return $this->index->hasObject($collection, $id);
	}

	#[\Override]
	public function write(string $collection, array $data): void
	{
		$this->index->putObject($collection, $data);
	}

	#[\Override]
	public function delete(string $collection, string $id): bool
	{
		$deleted = $this->index->hasObject($collection, $id);
		$this->index->removeObject($collection, $id);

		return $deleted;
	}

	#[\Override]
	public function path(string $collection, string $id): ?string
	{
		return null;
	}
}
