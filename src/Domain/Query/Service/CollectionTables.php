<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Query\Service;

use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\RowResult;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;
use TotalCMS\Domain\Storage\Sqlite\TableLayoutFactory;
use TotalCMS\Support\Config;

/**
 * What a query needs to be answered by a collection's table: whether it may
 * be (the `query.sql` setting), the table's layout, and the lookup itself.
 */
readonly class CollectionTables
{
	public function __construct(
		private Config $config,
		private TableLayoutFactory $layouts,
		private IndexReader $indexReader,
	) {
	}

	/**
	 * The layout of the collection's table, or null when its queries are to
	 * be answered in PHP: the setting is off, or no layout can be made (no
	 * such collection, a schema that cannot be read). The PHP path then
	 * reports whatever is wrong as it always has.
	 *
	 * The setting is read here, at each query, not when this is built.
	 */
	public function layout(string $collection): ?TableLayout
	{
		if (($this->config->query['sql'] ?? true) !== true) {
			return null;
		}

		try {
			return $this->layouts->forCollection($collection);
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * The rows that match, and how many match in all. The table is built
	 * first when it is not.
	 */
	public function find(string $collection, RowQuery $query): RowResult
	{
		return $this->indexReader->find($collection, $query);
	}
}
