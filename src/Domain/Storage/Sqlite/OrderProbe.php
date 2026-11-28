<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

/**
 * Whether a column's own order is the order a query asks for.
 *
 * A query orders text as PHP compares it and puts rows without a value last
 * in both directions. Written that way no index can give the order, and
 * SQLite reads and sorts every matching row to return twenty. Most columns
 * do not need it: a column where nothing is empty, or no two values could be
 * numbers, already is in the order asked for, and its index gives a page by
 * reading a page.
 *
 * Each answer here is one or two lookups in the column's index.
 */
final readonly class OrderProbe
{
	/**
	 * A row reached through an index costs about this many rows read
	 * straight through the table. Measured at 50,000 rows: nearer 3 when
	 * SQLite tests the row by itself, nearer 1.5 when it calls PHP to.
	 */
	private const int WALK_COST = 2;

	public function __construct(
		private Connection $connection,
		private TableLayout $layout,
	) {
	}

	/**
	 * Walking the index of the sort is the quick way to a page: it reads
	 * rows in sorted order until the page is full, so it pays when matches
	 * are common and the page is near the start. With few matches, or far
	 * into them, that is most of the table one row at a time, and reading
	 * the table through and sorting the matches is quicker.
	 *
	 * @param int $total how many rows match
	 */
	public static function worthWalking(int $total, int $limit, int $offset): bool
	{
		return $total > self::WALK_COST * ($offset + $limit);
	}

	/**
	 * The sort may be written as the bare column, ascending or descending.
	 *
	 * @param array{column:string,desc:bool,compare:string,emptyLast:bool}|null $order the first sort of a query (RowQuery::leadingOrder())
	 */
	public function isPlain(?array $order): bool
	{
		if ($order === null || $order['compare'] === 'natural') {
			return false;
		}

		$column = $order['column'];
		$isId   = $column === TableLayout::ID;
		if (!$isId && !in_array($column, $this->layout->indexed, true)) {
			// Without an index there is nothing to gain, and the checks below would read every row.
			return false;
		}

		if ($order['compare'] === 'php' && $this->hasTwoNumbers($column)) {
			return false;
		}

		return $isId || !$order['emptyLast'] || $this->emptyRowsComeLast($column, $order['desc']);
	}

	/**
	 * PHP compares two strings as numbers when both are numeric (`9` before
	 * `10`), and byte by byte otherwise, which is the column's own order. A
	 * numeric string starts with a digit, a sign, a point or white space
	 * (a tab to a carriage return, or a space; then everything from a space
	 * to `9`). So with fewer than two values that start that way, no two can
	 * be numbers.
	 */
	private function hasTwoNumbers(string $column): bool
	{
		$name = TableSync::column($this->layout->column($column));

		$found = $this->connection->value(sprintf(
			"SELECT COUNT(*) FROM (SELECT 1 FROM %1\$s WHERE (%2\$s >= char(9) AND %2\$s < char(14)) OR (%2\$s >= ' ' AND %2\$s < ':') LIMIT 2)",
			TableSync::TABLE,
			$name,
		));

		return (int)$found >= 2;
	}

	/**
	 * Rows with no value, or with empty text, already come after every other
	 * row, in id order among themselves.
	 *
	 * Downwards they do: nothing sorts below a missing value or an empty
	 * text. Unless a column has both, which would then not mix by id.
	 * Upwards they would come first, so there must be none.
	 */
	private function emptyRowsComeLast(string $column, bool $desc): bool
	{
		$name    = TableSync::column($this->layout->column($column));
		$isText  = $this->layout->kind($column) === ColumnKind::Text;
		$missing = fn (): bool => $this->exists($name . ' IS NULL');
		$blank   = fn (): bool => $isText && $this->exists($name . " = ''");

		return $desc ? !($missing() && $blank()) : !$missing() && !$blank();
	}

	private function exists(string $test): bool
	{
		return (int)$this->connection->value(sprintf('SELECT EXISTS(SELECT 1 FROM %s WHERE %s)', TableSync::TABLE, $test)) === 1;
	}
}
