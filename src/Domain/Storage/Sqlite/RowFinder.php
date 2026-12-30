<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

use TotalCMS\Domain\Index\Data\RowQuery;
use TotalCMS\Domain\Index\Data\RowResult;

/**
 * Answers a RowQuery on a collection's table: the rows of the page, and how
 * many rows match in all.
 *
 * What is expensive in a large table is reading every row, so each step
 * here reads as few as it can:
 *
 * - the first sort is written as the bare column wherever that is the same
 *   order and matches are common enough (OrderProbe), so its index gives
 *   the page by reading the page;
 * - a total the caller already knows is not counted again;
 * - a PHP row test runs once for each row, not once for the page and again
 *   for the count.
 */
final readonly class RowFinder
{
	/** Ids looked up in one statement: old SQLite builds bind at most 999 values. */
	private const int IDS_PER_STATEMENT = 500;

	private OrderProbe $probe;

	/**
	 * @param \Closure(\Closure): mixed $guard  runs a statement that names the layout's columns
	 *                                         (CollectionDatabase::withColumns())
	 * @param \Closure(bool): string   $select the select list: every column, or the listed ones
	 */
	public function __construct(
		private Connection $connection,
		private TableLayout $layout,
		private RowMatchers $matchers,
		private \Closure $guard,
		private \Closure $select,
	) {
		$this->probe = new OrderProbe($connection, $layout);
	}

	/**
	 * @throws \InvalidArgumentException   for a column the layout does not hold or may not filter or sort on
	 * @throws InconsistentOrderException  for a sort of text that PHP has no consistent order for
	 * @throws \Throwable                  what a PHP row test of the query threw
	 */
	public function find(RowQuery $query): RowResult
	{
		$bytes = $this->sortsByBytes($query);

		return $this->matchers->during($this->layout, $query->matchers, function (string $tests, array $handles) use ($query, $bytes): RowResult {
			$select = sprintf('SELECT %s FROM %s', ($this->select)($query->whole), TableSync::TABLE);
			$sorted = ' ORDER BY ' . RowQuerySql::order($query, $this->layout, false, $bytes);

			if ($query->limit === null) {
				[$where, $values] = $this->where($query, $tests, $handles);
				$rows             = $this->objects($select . $where . $sorted, $values);

				return new RowResult($rows, count($rows));
			}

			if ($query->total === null && $query->matchers !== []) {
				return $this->pageOfTested($query, $select, $sorted, $tests, $handles);
			}

			// The total first: it says whether the index of the sort is the
			// quick way to this page.
			$total = $query->total ?? $this->count($query, $tests, $handles);
			$walk  = OrderProbe::worthWalking($total, $query->limit, $query->offset)
				&& (bool)($this->guard)(fn (): bool => $this->probe->isPlain($query->order[0] ?? null));

			// With the sort left to its index, a test on a boolean must not
			// tempt SQLite to that column's index instead.
			[$where, $values] = $this->where($query, $tests, $handles, !$walk);
			$order            = $walk ? ' ORDER BY ' . RowQuerySql::order($query, $this->layout, true, $bytes) : $sorted;

			return new RowResult($this->objects($select . $where . $order . ' LIMIT ? OFFSET ?', [...$values, $query->limit, $query->offset]), $total);
		});
	}

	/**
	 * The sorts of the query (by position) whose text, asked for in PHP's
	 * order, is in that order by its bytes alone.
	 *
	 * @throws InconsistentOrderException when PHP has no consistent order for a sort's text: the caller sorts in PHP
	 *
	 * @return list<int>
	 */
	private function sortsByBytes(RowQuery $query): array
	{
		$bytes = [];

		foreach ($query->order as $index => $order) {
			if ($order['compare'] !== 'php') {
				continue;
			}

			$found = ($this->guard)(fn (): string => $this->probe->textOrder($order['column']));
			if ($found === OrderProbe::NONE) {
				throw InconsistentOrderException::forColumn($order['column']);
			}
			if ($found === OrderProbe::BYTES) {
				$bytes[] = $index;
			}
		}

		return $bytes;
	}

	/**
	 * A page of a query with a PHP row test, and its total, with the test
	 * run once for each row: the ids of every match first, in order, then
	 * the rows of the page by id.
	 *
	 * @param list<int> $handles
	 */
	private function pageOfTested(RowQuery $query, string $select, string $order, string $tests, array $handles): RowResult
	{
		$id               = TableSync::column(TableLayout::ID);
		[$where, $values] = $this->where($query, $tests, $handles);

		$ids = array_map(
			static fn (array $row): string => (string)$row['id'],
			($this->guard)(fn (): array => $this->connection->rows(sprintf('SELECT %s AS "id" FROM %s%s%s', $id, TableSync::TABLE, $where, $order), $values)),
		);

		$page  = array_slice($ids, $query->offset, $query->limit);
		$found = [];
		foreach (array_chunk($page, self::IDS_PER_STATEMENT) as $chunk) {
			$sql = sprintf('%s WHERE %s IN (%s)', $select, $id, implode(', ', array_fill(0, count($chunk), '?')));
			foreach ($this->objects($sql, $chunk) as $row) {
				$found[(string)$row[TableLayout::ID]] = $row;
			}
		}

		// In the order of the page. A row deleted since its id was read is left out.
		$rows = [];
		foreach ($page as $rowId) {
			if (isset($found[$rowId])) {
				$rows[] = $found[$rowId];
			}
		}

		return new RowResult($rows, count($ids));
	}

	/**
	 * @param list<int> $handles
	 */
	private function count(RowQuery $query, string $tests, array $handles): int
	{
		[$where, $values] = $this->where($query, $tests, $handles);
		$total            = ($this->guard)(fn (): mixed => $this->connection->value(sprintf('SELECT COUNT(*) FROM %s%s', TableSync::TABLE, $where), $values));

		return is_numeric($total) ? (int)$total : 0;
	}

	/**
	 * The WHERE clause, keyword included (empty when nothing filters), and
	 * the values it binds. The plain conditions come first: SQLite tests in
	 * the order written, and a row they turn away never costs a call into
	 * PHP.
	 *
	 * @param list<int> $handles
	 *
	 * @return array{string, list<string|int|float|null>}
	 */
	private function where(RowQuery $query, string $tests, array $handles, bool $indexBooleans = true): array
	{
		[$where, $values] = RowQuerySql::where($query, $this->layout, $indexBooleans);
		$where            = implode(' AND ', array_filter([$where, $tests], static fn (string $part): bool => $part !== ''));

		return [$where === '' ? '' : ' WHERE ' . $where, [...$values, ...$handles]];
	}

	/**
	 * @param list<string|int|float|null> $values
	 *
	 * @return list<array<string,mixed>>
	 */
	private function objects(string $sql, array $values): array
	{
		return $this->layout->toObjects(($this->guard)(fn (): array => $this->connection->rows($sql, $values)));
	}
}
