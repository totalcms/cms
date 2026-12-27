<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

/**
 * A lookup on a collection's table: conditions, an order, a page.
 *
 * A column is only ever used after the collection's layout has accepted it,
 * and a value is always bound, never written into the statement.
 *
 * Text is compared exactly and by case, as PHP's === compares it. A JSON
 * column cannot be filtered or sorted (its text is not a value), and neither
 * can a password column: filtering on a hash gives it away as surely as
 * returning it.
 */
final readonly class RowQuery
{
	private const array COMPARES = ['native', 'php', 'natural'];

	/**
	 * @param list<Condition>                                                       $conditions
	 * @param list<array{column:string,desc:bool,compare:string,emptyLast:bool}>    $order
	 * @param list<array{columns:list<string>,predicate:\Closure}>                  $matchers   row tests written in PHP (see matching())
	 * @param int|null                                                              $total      how many rows match, when the caller knows (see limit())
	 */
	private function __construct(
		private array $conditions = [],
		public array $order = [],
		public ?int $limit = null,
		public int $offset = 0,
		public bool $whole = false,
		public array $matchers = [],
		public ?int $total = null,
	) {
	}

	public static function all(): self
	{
		return new self();
	}

	/**
	 * The object, other than `$exceptId`, that holds exactly this value of a
	 * property: one row at most. Text is compared exactly and by case. This
	 * is the one comparison behind a unique property: the check on save and
	 * the answer a form gets while its visitor types. A collection URL keyed
	 * on the property finds its object with the same `where`.
	 */
	public static function holding(string $property, mixed $value, string $exceptId = ''): self
	{
		$query = self::all()->where($property, $value);

		return ($exceptId === '' ? $query : $query->where('id', $exceptId, '!='))->limit(1);
	}

	/**
	 * @param string $op '=', '!=', '<', '<=', '>', '>=', 'in' (the value is a list) or 'prefix'
	 */
	public function where(string $column, mixed $value, string $op = '='): self
	{
		return $this->whereCondition(Condition::compare($column, $op, $value));
	}

	public function whereCondition(Condition $condition): self
	{
		return new self([...$this->conditions, $condition], $this->order, $this->limit, $this->offset, $this->whole, $this->matchers, $this->total);
	}

	/**
	 * Keep the rows a PHP test accepts. SQLite calls it for each row that
	 * passed the conditions, so what PHP already knows how to decide (a
	 * regex, a list that contains a value, a nested property) needs no SQL of
	 * its own, and the query still returns only its page.
	 *
	 * The test must not run a query on the same collection.
	 *
	 * @param list<string>                         $columns   the properties the test reads; never a password
	 * @param \Closure(array<string,mixed>): bool  $predicate given exactly $columns, each decoded as a row's values are
	 *
	 * @throws \LengthException for more columns than SQLite passes to a function
	 */
	public function matching(array $columns, \Closure $predicate): self
	{
		if (count($columns) > RowMatchers::MAX_COLUMNS) {
			throw new \LengthException(sprintf('A row test reads at most %d properties.', RowMatchers::MAX_COLUMNS));
		}

		return new self(
			$this->conditions,
			$this->order,
			$this->limit,
			$this->offset,
			$this->whole,
			[...$this->matchers, ['columns' => $columns, 'predicate' => $predicate]],
			$this->total,
		);
	}

	/**
	 * @param string $compare   how text is ordered: 'native' (by bytes, the only one a SQL index serves),
	 *                          'php' (as PHP's <=> orders two strings: `9` before `10`) or
	 *                          'natural' (as strnatcasecmp() does: `img2` before `IMG10`)
	 * @param bool   $emptyLast rows with no value, or with empty text, come after every other row
	 *                          in both directions, in id order among themselves
	 *
	 * @throws \InvalidArgumentException for a comparison that does not exist
	 */
	public function orderBy(string $column, bool $desc = false, string $compare = 'native', bool $emptyLast = false): self
	{
		if (!in_array($compare, self::COMPARES, true)) {
			throw new \InvalidArgumentException(sprintf('Unknown comparison "%s".', $compare));
		}

		return new self(
			$this->conditions,
			[...$this->order, ['column' => $column, 'desc' => $desc, 'compare' => $compare, 'emptyLast' => $emptyLast]],
			$this->limit,
			$this->offset,
			$this->whole,
			$this->matchers,
			$this->total,
		);
	}

	/**
	 * @param int|null $total the number of rows that match, when the caller already knows it: a page of them
	 *                        is then not counted again. For a caller that asked for another page of the same
	 *                        matches before and kept the total: counting is the one part of a page that
	 *                        reads every row. It is the caller's promise that the conditions and row tests
	 *                        are the same and the table has not changed since
	 */
	public function limit(int $limit, int $offset = 0, ?int $total = null): self
	{
		return new self($this->conditions, $this->order, max(0, $limit), max(0, $offset), $this->whole, $this->matchers, $total === null ? null : max(0, $total));
	}

	/**
	 * Return every column of each row. The default is the listed columns.
	 */
	public function whole(): self
	{
		return new self($this->conditions, $this->order, $this->limit, $this->offset, true, $this->matchers, $this->total);
	}

	/**
	 * The WHERE clause (without the keyword, empty when there is no
	 * condition) and the values it binds.
	 *
	 * @throws \InvalidArgumentException for a column the layout does not hold or may not filter on, or an unknown operator
	 *
	 * @return array{0:string,1:list<string|int|float|null>}
	 */
	public function whereSql(TableLayout $layout, bool $indexBooleans = true): array
	{
		$parts  = [];
		$values = [];

		foreach ($this->conditions as $condition) {
			[$part, $bound] = $condition->toSql($layout, $indexBooleans);
			$parts[]        = $part;
			array_push($values, ...$bound);
		}

		return [implode(' AND ', $parts), $values];
	}

	/**
	 * The ORDER BY clause, without the keyword. Rows that compare equal come
	 * in id order, so a page is always the same page.
	 *
	 * @param bool      $plainLead write the first sort as the bare column: only when OrderProbe::isPlain() says
	 *                             that gives the same order
	 * @param list<int> $bytes     the sorts (by position) whose text, to be ordered as PHP compares it, is in
	 *                             that order by its bytes alone (OrderProbe::textOrder()): no call into PHP
	 *                             is needed to compare it
	 *
	 * @throws \InvalidArgumentException for a column the layout does not hold or may not sort on
	 */
	public function orderSql(TableLayout $layout, bool $plainLead = false, array $bytes = []): string
	{
		$parts = [];
		$byId  = false;

		foreach ($this->order as $index => $order) {
			$kind   = self::usable($layout, $order['column'], 'sort');
			$column = TableSync::column($layout->column($order['column']));
			$value  = $column;

			if ($order['compare'] !== 'native' && $kind !== ColumnKind::Text) {
				throw new \InvalidArgumentException(sprintf('The property "%s" is not text: it has only its own order.', $order['column']));
			}

			if ($index === 0 && $plainLead) {
				// The column's own order is the order asked for (OrderProbe
				// has checked), and written this way its index can give it.
				$parts[] = $column . ($order['desc'] ? ' DESC' : ' ASC');
				$byId    = $order['column'] === TableLayout::ID;

				continue;
			}

			if ($order['emptyLast']) {
				// The rows without a value are one group at the end, and equal to
				// each other: a null and an empty text are both "no value".
				$parts[] = $kind === ColumnKind::Text
					? sprintf('(%1$s IS NULL OR %1$s = \'\') ASC', $column)
					: sprintf('(%s IS NULL) ASC', $column);
				$value = $kind === ColumnKind::Text ? sprintf("NULLIF(%s, '')", $column) : $column;
			}

			$value .= match (in_array($index, $bytes, true) ? 'native' : $order['compare']) {
				'php'     => ' COLLATE ' . RowMatchers::COLLATE_PHP,
				'natural' => ' COLLATE ' . RowMatchers::COLLATE_NATURAL,
				default   => '',
			};

			$parts[] = $value . ($order['desc'] ? ' DESC' : ' ASC');
			$byId    = $byId || ($order['column'] === TableLayout::ID && $order['compare'] === 'native');
		}

		if (!$byId) {
			$parts[] = TableSync::column(TableLayout::ID) . ' ASC';
		}

		return implode(', ', $parts);
	}

	private static function usable(TableLayout $layout, string $column, string $purpose): ColumnKind
	{
		// kind() throws for a column the layout does not hold.
		$kind = $layout->kind($column);

		if (!$layout->isFilterable($column)) {
			throw new \InvalidArgumentException(sprintf('Cannot %s on the property "%s".', $purpose, $column));
		}

		return $kind;
	}
}
