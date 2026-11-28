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
	/** Text in PHP's order is in the order of its bytes. */
	public const string BYTES = 'bytes';

	/** Text in PHP's order has numbers among it, compared as numbers. */
	public const string NUMBERS = 'numbers';

	/** PHP has no consistent order for the column's text. */
	public const string NONE = 'none';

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
	 * @param array{column:string,desc:bool,compare:string,emptyLast:bool}|null $order the first sort of a query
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

		if ($order['compare'] === 'php' && $this->textOrder($column) !== self::BYTES) {
			return false;
		}

		return $isId || !$order['emptyLast'] || $this->emptyRowsComeLast($column, $order['desc']);
	}

	/**
	 * How the column's text is ordered when PHP compares it.
	 *
	 * PHP compares two strings as numbers when both are numeric (`9` before
	 * `10`), and byte by byte otherwise. So:
	 *
	 * - BYTES: fewer than two values are numbers. Every comparison is byte
	 *   by byte, which is the column's own order.
	 * - NUMBERS: two or more are numbers, and no other value could come
	 *   between two numbers. The order is consistent; it takes PHP to give.
	 * - NONE: numbers, and words that look like them (`9`, `10` and `5x`).
	 *   5x is before 9 and 9 before 10 and 10 before 5x: there is no order,
	 *   and no two sorts need agree.
	 *
	 * A number starts with a digit, a sign, a point or white space, so only
	 * the values that start that way are looked at: one range of the
	 * column's index, read until the answer is known.
	 *
	 * @return self::BYTES|self::NUMBERS|self::NONE
	 */
	public function textOrder(string $column): string
	{
		$name  = TableSync::column($this->layout->column($column));
		$range = sprintf("((%1\$s >= char(9) AND %1\$s < char(14)) OR (%1\$s >= ' ' AND %1\$s < ':'))", $name);

		$numbers = (int)$this->connection->value(sprintf(
			'SELECT COUNT(*) FROM (SELECT 1 FROM %s WHERE %s AND %s(%s) LIMIT 2)',
			TableSync::TABLE,
			$range,
			RowMatchers::IS_NUMERIC,
			$name,
		));
		if ($numbers < 2) {
			return self::BYTES;
		}

		// A word that starts as a number does (`5x`, `10.1.1`, `-`) sorts
		// among the numbers by its bytes, and breaks their order.
		return $this->exists(sprintf('%s AND NOT %s(%s)', $range, RowMatchers::IS_NUMERIC, $name)) ? self::NONE : self::NUMBERS;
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
