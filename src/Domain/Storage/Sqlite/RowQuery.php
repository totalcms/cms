<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

/**
 * A lookup on a collection's table: conditions, an order, a page.
 *
 * It is written by PHP code that names its columns, never built from a
 * request. Even so, a column is only ever used after the collection's layout
 * has accepted it, and a value is always bound, never written into the
 * statement.
 *
 * Text is compared exactly and by case, as PHP's === compares it. A JSON
 * column cannot be filtered or sorted (its text is not a value), and neither
 * can a password column: filtering on a hash gives it away as surely as
 * returning it.
 */
final readonly class RowQuery
{
	private const array COMPARISONS = ['=', '!=', '<', '<=', '>', '>='];

	/**
	 * @param list<array{column:string,op:string,value:mixed}> $conditions
	 * @param list<array{column:string,desc:bool}>             $order
	 */
	private function __construct(
		private array $conditions = [],
		private array $order = [],
		public ?int $limit = null,
		public int $offset = 0,
		public bool $whole = false,
	) {
	}

	public static function all(): self
	{
		return new self();
	}

	/**
	 * @param string $op '=', '!=', '<', '<=', '>', '>=', 'in' (the value is a list) or 'prefix'
	 */
	public function where(string $column, mixed $value, string $op = '='): self
	{
		return new self(
			[...$this->conditions, ['column' => $column, 'op' => $op, 'value' => $value]],
			$this->order,
			$this->limit,
			$this->offset,
			$this->whole,
		);
	}

	public function orderBy(string $column, bool $desc = false): self
	{
		return new self($this->conditions, [...$this->order, ['column' => $column, 'desc' => $desc]], $this->limit, $this->offset, $this->whole);
	}

	public function limit(int $limit, int $offset = 0): self
	{
		return new self($this->conditions, $this->order, max(0, $limit), max(0, $offset), $this->whole);
	}

	/**
	 * Return every column of each row. The default is the listed columns.
	 */
	public function whole(): self
	{
		return new self($this->conditions, $this->order, $this->limit, $this->offset, true);
	}

	/**
	 * The WHERE clause (without the keyword, empty when there is no
	 * condition) and the values it binds.
	 *
	 * @return array{0:string,1:list<string|int|float|null>}
	 *
	 * @throws \InvalidArgumentException for a column the layout does not hold or may not filter on, or an unknown operator
	 */
	public function whereSql(TableLayout $layout): array
	{
		$parts  = [];
		$values = [];

		foreach ($this->conditions as $condition) {
			$kind   = self::usable($layout, $condition['column'], 'filter');
			$column = TableSync::column($layout->column($condition['column']));
			$value  = $condition['value'];
			$op     = $condition['op'];

			if ($op === 'in') {
				if (!is_array($value)) {
					throw new \InvalidArgumentException('The "in" operator takes a list of values.');
				}
				[$part, $bound] = self::anyOf($column, array_map($kind->toSql(...), array_values($value)));
				$parts[]        = $part;
				array_push($values, ...$bound);

				continue;
			}

			if (is_array($value)) {
				throw new \InvalidArgumentException(sprintf('The "%s" operator takes one value.', $op));
			}

			$bound = $kind->toSql($value);

			if ($op === 'prefix') {
				if ($kind !== ColumnKind::Text) {
					throw new \InvalidArgumentException(sprintf('The property "%s" is not text: it has no prefix to match.', $condition['column']));
				}
				// Not LIKE: LIKE ignores ASCII case and reads % and _ as wildcards.
				$parts[] = sprintf('substr(%s, 1, length(?)) = ?', $column);
				array_push($values, $bound, $bound);

				continue;
			}

			if (!in_array($op, self::COMPARISONS, true)) {
				throw new \InvalidArgumentException(sprintf('Unknown operator "%s".', $op));
			}

			if ($bound === null) {
				$parts[] = match ($op) {
					'='     => $column . ' IS NULL',
					'!='    => $column . ' IS NOT NULL',
					default => '0',
				};

				continue;
			}

			// A row with no value is "not equal" to any value, as it is in PHP.
			// In SQL a NULL is neither equal nor unequal to anything.
			$parts[] = $op === '!='
				? sprintf('(%1$s IS NULL OR %1$s != ?)', $column)
				: sprintf('%s %s ?', $column, $op);
			$values[] = $bound;
		}

		return [implode(' AND ', $parts), $values];
	}

	/**
	 * The ORDER BY clause, without the keyword. Rows that compare equal come
	 * in id order, so a page is always the same page.
	 *
	 * @throws \InvalidArgumentException for a column the layout does not hold or may not sort on
	 */
	public function orderSql(TableLayout $layout): string
	{
		$parts = [];
		$byId  = false;

		foreach ($this->order as $order) {
			self::usable($layout, $order['column'], 'sort');
			$parts[] = TableSync::column($layout->column($order['column'])) . ($order['desc'] ? ' DESC' : ' ASC');
			$byId    = $byId || $order['column'] === TableLayout::ID;
		}

		if (!$byId) {
			$parts[] = TableSync::column(TableLayout::ID) . ' ASC';
		}

		return implode(', ', $parts);
	}

	/**
	 * "One of these values", with a null in the list matching a row that has
	 * no value, as `= null` does. An empty list matches nothing.
	 *
	 * @param list<string|int|float|null> $values
	 *
	 * @return array{0:string,1:list<string|int|float>}
	 */
	private static function anyOf(string $column, array $values): array
	{
		$bound = array_values(array_filter($values, static fn (mixed $value): bool => $value !== null));
		$parts = [];

		if ($bound !== []) {
			$parts[] = sprintf('%s IN (%s)', $column, implode(', ', array_fill(0, count($bound), '?')));
		}
		if (count($bound) < count($values)) {
			$parts[] = $column . ' IS NULL';
		}

		return match (count($parts)) {
			0       => ['0', []],
			1       => [$parts[0], $bound],
			default => ['(' . implode(' OR ', $parts) . ')', $bound],
		};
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
