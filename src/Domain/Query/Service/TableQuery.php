<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Query\Service;

use TotalCMS\Domain\Query\Data\QueryResult;
use TotalCMS\Domain\Storage\Sqlite\InconsistentOrderException;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/**
 * One filtered question to a collection's table: its matches, or one sorted
 * page of them.
 *
 * It gives what filtering and sorting the whole listing in PHP gives, or it
 * declines (page() answers null) and the caller does that.
 */
final readonly class TableQuery
{
	public function __construct(
		private CollectionTables $tables,
		private string $collection,
		private TableLayout $layout,
		private RulePushdown $filters,
	) {
	}

	/**
	 * Every row that matches the filter, in the order the PHP filter leaves
	 * them in: only the matches are read, not the listing.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function matches(): array
	{
		return $this->filters->reorder($this->tables->find($this->collection, $this->filters->apply(RowQuery::all()))->rows);
	}

	/**
	 * One page of the matches, sorted, with the total: only the page is
	 * read. Null when the order is PHP's to make: the sort is not one SQL
	 * gives exactly, the filter itself decides the order of ties, or the
	 * sort is on text that PHP has no consistent order for.
	 *
	 * @param array<int,array<string,mixed>> $rules  CollectionSorter rules
	 * @param int                            $limit  0 for every match
	 * @param int|null                       $total  how many rows match the filter, when an earlier page of
	 *                                               the same filter counted them: counting is the one part
	 *                                               of a page that reads every row
	 */
	public function page(array $rules, int $limit, int $offset, ?int $total = null): ?QueryResult
	{
		$order = $this->filters->reorders ? null : SortPushdown::plan($this->layout, $rules);
		if (!$order instanceof SortPushdown) {
			return null;
		}

		$query = $order->apply($this->filters->apply(RowQuery::all()));
		if ($limit > 0) {
			$query = $query->limit($limit, $offset, $total);
		}

		try {
			$found = $this->tables->find($this->collection, $query);
		} catch (InconsistentOrderException) {
			// Text that PHP has no consistent order for (numbers among words
			// that look like numbers): the caller sorts all of it once.
			return null;
		}

		return new QueryResult(
			// Without a limit the offset still skips, as array_slice() does.
			$limit > 0 ? $found->rows : array_slice($found->rows, $offset),
			$found->total,
			$limit > 0 ? $limit : $found->total,
			$offset,
		);
	}
}
