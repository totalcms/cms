<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Index\Service;

use TotalCMS\Domain\Index\Data\IndexData;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\RowResult;

/**
 * Service.
 */
readonly class IndexReader
{
	public function __construct(
		private IndexRepository $storage,
		private IndexBuilder $builder,
	) {
	}

	public function fetchIndex(string $collection): IndexData
	{
		$index = $this->storage->fetchIndex($collection);

		if (is_null($index)) {
			// No built table: build it (or wait for the process that is
			// building it), then read what is there now.
			$this->builder->syncLayout($collection);

			return $this->storage->fetchIndex($collection) ?? new IndexData();
		}

		return $index;
	}

	/**
	 * The rows that match a query, without reading the whole index into PHP.
	 * The table is built first when it is not there.
	 */
	public function find(string $collection, RowQuery $query): RowResult
	{
		return $this->storage->find($collection, $query);
	}
}
