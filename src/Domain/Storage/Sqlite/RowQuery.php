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
	/**
	 * @param list<Condition>                         $conditions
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
		return $this->whereCondition(Condition::compare($column, $op, $value));
	}

	public function whereCondition(Condition $condition): self
	{
		return new self([...$this->conditions, $condition], $this->order, $this->limit, $this->offset, $this->whole);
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
			[$part, $bound] = $condition->toSql($layout);
			$parts[]        = $part;
			array_push($values, ...$bound);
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
