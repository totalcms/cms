<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

/**
 * One test on a row, written as plain SQL.
 *
 * A column is only ever named after the collection's layout has accepted it,
 * and a value is always bound, never written into the statement.
 *
 * Text is compared exactly and by case, as PHP's === compares it. A JSON
 * column cannot be tested (its text is not a value), and neither can a
 * password column: filtering on a hash gives it away as surely as returning
 * it.
 */
final readonly class Condition
{
	private const array COMPARISONS = ['=', '!=', '<', '<=', '>', '>='];

	private const array TIME_COMPARISONS = ['<', '<=', '>', '>='];

	/** Seconds beyond which a date's text alone says which side of a moment it is on: 15 hours, more than any UTC offset. */
	private const int SURE = 54000;

	/** What DateData writes: `2026-11-27T10:00:00-08:00`, as a GLOB pattern. */
	private const string DATE_SHAPE = '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]T[0-9][0-9]:[0-9][0-9]:[0-9][0-9][+-][0-9][0-9]:[0-9][0-9]';

	private const string COMPARE = 'compare';
	private const string TIME    = 'time';
	private const string ALL     = 'all';
	private const string NOT     = 'not';
	private const string NONE    = 'none';

	/**
	 * @param list<self> $parts
	 */
	private function __construct(
		private string $type,
		private string $column = '',
		private string $op = '',
		private mixed $value = null,
		private array $parts = [],
	) {
	}

	/**
	 * @param string $op '=', '!=', '<', '<=', '>', '>=', 'in' (the value is a list) or 'prefix'
	 */
	public static function compare(string $column, string $op, mixed $value): self
	{
		return new self(self::COMPARE, $column, $op, $value);
	}

	/**
	 * Compare a date column with a moment. A date is stored as ISO 8601 text
	 * with its UTC offset (DateData), and two dates written with different
	 * offsets (a daylight-saving change, a site whose timezone was changed)
	 * do not compare as text the way they compare on the clock. An empty
	 * date is no moment at all, and never matches. Text of any other shape
	 * is read as strtotime() reads it.
	 *
	 * Only for a query on a collection's database: it uses a function that
	 * RowMatchers gives the connection.
	 *
	 * @param string $op '<', '<=', '>' or '>='
	 *
	 * @throws \InvalidArgumentException for another operator
	 */
	public static function time(string $column, string $op, int $timestamp): self
	{
		if (!in_array($op, self::TIME_COMPARISONS, true)) {
			throw new \InvalidArgumentException(sprintf('A date cannot be compared with "%s".', $op));
		}

		return new self(self::TIME, $column, $op, $timestamp);
	}

	/**
	 * Every one of the conditions. With none, every row.
	 */
	public static function all(self ...$conditions): self
	{
		return new self(self::ALL, parts: array_values($conditions));
	}

	/**
	 * The rows the condition does not match, as CollectionRefiner negates a
	 * rule: a row whose property has no value is dropped before the rule is
	 * looked at, negated or not, and a row whose value the rule answers
	 * false for (an empty date is never "past") matches the negation.
	 *
	 * @param string $column the column the condition tests
	 */
	public static function not(string $column, self $condition): self
	{
		return new self(self::NOT, $column, parts: [$condition]);
	}

	/**
	 * No row.
	 */
	public static function none(): self
	{
		return new self(self::NONE);
	}

	/**
	 * @param bool $indexBooleans false writes a test on a boolean column so that SQLite cannot answer it from
	 *                            that column's index. An index on two values finds half the table; SQLite takes
	 *                            it all the same, and then sorts what it found, where walking the index of the
	 *                            sort would have read one page of rows
	 *
	 * @return array{string, list<string|int|float|null>} the SQL and the values it binds
	 *
	 * @throws \InvalidArgumentException for a column the layout does not hold or may not filter on, or an unknown operator
	 */
	public function toSql(TableLayout $layout, bool $indexBooleans = true): array
	{
		return match ($this->type) {
			self::COMPARE => $this->compareSql($layout, $indexBooleans),
			self::TIME    => $this->timeSql($layout),
			self::ALL     => $this->allSql($layout, $indexBooleans),
			self::NOT     => $this->notSql($layout, $indexBooleans),
			default       => ['0', []],
		};
	}

	/**
	 * @return array{string, list<string|int|float|null>}
	 */
	private function compareSql(TableLayout $layout, bool $indexBooleans): array
	{
		$kind   = self::usable($layout, $this->column);
		$column = TableSync::column($layout->column($this->column));
		if ($kind === ColumnKind::Bool && !$indexBooleans) {
			// A unary plus changes nothing but that: the value is no longer "the column".
			$column = '+' . $column;
		}
		$value  = $this->value;

		if ($this->op === 'in') {
			if (!is_array($value)) {
				throw new \InvalidArgumentException('The "in" operator takes a list of values.');
			}

			return self::anyOf($column, array_map($kind->toSql(...), array_values($value)));
		}

		if (is_array($value)) {
			throw new \InvalidArgumentException(sprintf('The "%s" operator takes one value.', $this->op));
		}

		$bound = $kind->toSql($value);

		if ($this->op === 'prefix') {
			if ($kind !== ColumnKind::Text) {
				throw new \InvalidArgumentException(sprintf('The property "%s" is not text: it has no prefix to match.', $this->column));
			}

			// Not LIKE: LIKE ignores ASCII case and reads % and _ as wildcards.
			return [sprintf('substr(%s, 1, length(?)) = ?', $column), [$bound, $bound]];
		}

		if (!in_array($this->op, self::COMPARISONS, true)) {
			throw new \InvalidArgumentException(sprintf('Unknown operator "%s".', $this->op));
		}

		if ($bound === null) {
			return [match ($this->op) {
				'='     => $column . ' IS NULL',
				'!='    => $column . ' IS NOT NULL',
				default => '0',
			}, []];
		}

		// A row with no value is "not equal" to any value, as it is in PHP.
		// In SQL a NULL is neither equal nor unequal to anything.
		return $this->op === '!='
			? [sprintf('(%1$s IS NULL OR %1$s != ?)', $column), [$bound]]
			: [sprintf('%s %s ?', $column, $this->op), [$bound]];
	}

	/**
	 * @return array{string, list<string|int|float|null>}
	 */
	private function timeSql(TableLayout $layout): array
	{
		if (self::usable($layout, $this->column) !== ColumnKind::Text) {
			throw new \InvalidArgumentException(sprintf('The property "%s" is not text: it holds no date.', $this->column));
		}

		$column = TableSync::column($layout->column($this->column));
		$moment = is_int($this->value) ? $this->value : 0;

		// The text read as strtotime() reads it, which is how the PHP filter
		// reads it: NULL for text that is no date, which no comparison
		// matches. A column that was text before it was a date still holds
		// whatever was typed into it.
		$exact = sprintf('%s(%s) %s ?', RowMatchers::TIME, $column, $this->op);

		// That is a call into PHP for each row, and nearly every row can be
		// decided without it. A stored date is ISO 8601 with its offset
		// (DATE_SHAPE), and its text is its wall-clock time, which is never
		// more than 14 hours from its instant. So a date whose text is more
		// than SURE seconds before the moment is before it, and one more
		// than SURE seconds after it is after it, whatever offset either
		// carries. Only the dates in between, and text of another shape, are
		// read as instants. An empty date is no moment at all.
		$before = gmdate('Y-m-d\TH:i:s', $moment - self::SURE);
		$after  = gmdate('Y-m-d\TH:i:s', $moment + self::SURE);
		if (strlen($before) !== 19 || strlen($after) !== 19) {
			return [$exact, [$moment]];
		}

		$earlier = in_array($this->op, ['<', '<='], true);

		return [
			sprintf(
				"CASE WHEN %1\$s IS NULL OR %1\$s = '' THEN NULL"
				. ' WHEN %1$s GLOB ? THEN (CASE WHEN %1$s < ? THEN %2$d WHEN %1$s >= ? THEN %3$d ELSE %4$s END)'
				. ' ELSE %4$s END',
				$column,
				$earlier ? 1 : 0,
				$earlier ? 0 : 1,
				$exact,
			),
			[self::DATE_SHAPE, $before, $after, $moment, $moment],
		];
	}

	/**
	 * @return array{string, list<string|int|float|null>}
	 */
	private function allSql(TableLayout $layout, bool $indexBooleans): array
	{
		if ($this->parts === []) {
			return ['1', []];
		}

		$sql    = [];
		$values = [];

		foreach ($this->parts as $part) {
			[$partSql, $partValues] = $part->toSql($layout, $indexBooleans);
			$sql[]                  = $partSql;
			array_push($values, ...$partValues);
		}

		return ['(' . implode(' AND ', $sql) . ')', $values];
	}

	/**
	 * @return array{string, list<string|int|float|null>}
	 */
	private function notSql(TableLayout $layout, bool $indexBooleans): array
	{
		self::usable($layout, $this->column);
		[$inner, $values] = $this->parts[0]->toSql($layout, $indexBooleans);

		// COALESCE: an inner test that is NULL (an empty date) is a "no", and
		// the negation of a "no" matches.
		return [
			sprintf('(%s IS NOT NULL AND NOT COALESCE((%s), 0))', TableSync::column($layout->column($this->column)), $inner),
			$values,
		];
	}

	/**
	 * "One of these values", with a null in the list matching a row that has
	 * no value, as `= null` does. An empty list matches nothing.
	 *
	 * @param list<string|int|float|null> $values
	 *
	 * @return array{string, list<string|int|float|null>}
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

	private static function usable(TableLayout $layout, string $column): ColumnKind
	{
		// kind() throws for a column the layout does not hold.
		$kind = $layout->kind($column);

		if (!$layout->isFilterable($column)) {
			throw new \InvalidArgumentException(sprintf('Cannot filter on the property "%s".', $column));
		}

		return $kind;
	}
}
