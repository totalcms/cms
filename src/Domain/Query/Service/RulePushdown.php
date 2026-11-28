<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Query\Service;

use TotalCMS\Domain\Collection\Utilities\CollectionRefiner;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\Condition;
use TotalCMS\Domain\Storage\Sqlite\RowMatchers;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/**
 * filterCollection rules as a query on a collection's table.
 *
 * Every rule is answered by CollectionRefiner, the code that answers it
 * outside a query, called for each row from inside SQLite. So no rule can
 * give a different answer here, and there is no rule SQLite "cannot do".
 *
 * A few rules that are on nearly every listing are written as plain SQL
 * instead, so SQLite can decide them without calling PHP: a boolean, the
 * publish-date operators, an exact text match. Only where the SQL provably
 * answers as the PHP does; everything else stays with the callback.
 *
 * A rule reads only what a listing row holds (the layout's listed columns),
 * never a password. That is all the PHP path can see, so it is also what
 * keeps the two paths the same.
 */
final readonly class RulePushdown
{
	private const string NOT = 'not-';

	/**
	 * @param list<Condition>           $conditions the rules written as SQL
	 * @param list<array<string,mixed>> $rest       the rules the callback applies
	 * @param list<string>              $columns    the listed columns the rest reads
	 */
	private function __construct(
		public array $conditions,
		public array $rest,
		public array $columns,
	) {
	}

	/**
	 * @param array<array<string,mixed>> $rules filterCollection rules
	 */
	public static function plan(TableLayout $layout, array $rules): self
	{
		$conditions = [];
		$rest       = [];
		$columns    = [];

		foreach ($rules as $rule) {
			$condition = self::condition($layout, $rule);
			if ($condition instanceof Condition) {
				$conditions[] = $condition;

				continue;
			}

			$rest[] = $rule;

			// The first segment of `seo.title` is the column the rule reads.
			$column = is_string($rule['property'] ?? null) ? explode('.', $rule['property'])[0] : '';
			if (in_array($column, $layout->listed, true) && !in_array($column, $columns, true)) {
				$columns[] = $column;
			}
		}

		return new self($conditions, $rest, $columns);
	}

	/**
	 * The callback can be given every column it reads: SQLite passes a
	 * function a limited number of values. When this is false the query
	 * cannot run in SQLite.
	 */
	public function fits(): bool
	{
		return count($this->columns) <= RowMatchers::MAX_COLUMNS;
	}

	public function apply(RowQuery $query): RowQuery
	{
		foreach ($this->conditions as $condition) {
			$query = $query->whereCondition($condition);
		}

		if ($this->rest === []) {
			return $query;
		}

		$rest = $this->rest;

		return $query->matching($this->columns, static fn (array $record): bool => CollectionRefiner::matchesRecord($record, $rest));
	}

	/**
	 * The rule as SQL, or null when it is the callback's.
	 *
	 * @param array<string,mixed> $rule
	 */
	private static function condition(TableLayout $layout, array $rule): ?Condition
	{
		$property = $rule['property'] ?? null;
		$value    = $rule['value'] ?? '';
		$operator = $rule['operator'] ?? 'equal';

		if (!is_string($property) || !is_string($operator) || is_array($value)) {
			return null;
		}
		if (!in_array($property, $layout->listed, true) || !$layout->isFilterable($property)) {
			return null;
		}

		$value = CollectionRefiner::ruleValue($value);
		if (str_starts_with($value, '!')) {
			// A value that starts with ! negates the rule: the callback's.
			return null;
		}

		$not = str_starts_with($operator, self::NOT);
		if ($not) {
			$operator = substr($operator, strlen(self::NOT));
		}

		$condition = match (true) {
			$layout->kind($property) === ColumnKind::Bool => self::boolean($property, $operator, $value),
			$layout->isDate($property)                    => self::date($property, $operator, $value) ?? self::text($property, $operator, $value),
			$layout->kind($property) === ColumnKind::Text => self::text($property, $operator, $value),
			default                                       => null,
		};

		if (!$condition instanceof Condition) {
			return null;
		}

		return $not ? Condition::not($property, $condition) : $condition;
	}

	/**
	 * A stored true is true, a stored false is false, and a row with neither
	 * matches neither: that is istrue() and isfalse() on a boolean, and what
	 * PHP's == answers for '1' and '0'.
	 */
	private static function boolean(string $property, string $operator, string $value): ?Condition
	{
		return match (true) {
			$operator === 'istrue'                   => Condition::compare($property, '=', true),
			$operator === 'isfalse'                  => Condition::compare($property, '=', false),
			$operator === 'equal' && $value === '1'  => Condition::compare($property, '=', true),
			$operator === 'equal' && $value === '0'  => Condition::compare($property, '=', false),
			default                                  => null,
		};
	}

	/**
	 * The publish-date operators. The clock is read once, here, for every
	 * row; the PHP filter reads it for each row, within the same second.
	 */
	private static function date(string $property, string $operator, string $value): ?Condition
	{
		return match ($operator) {
			'past'        => Condition::time($property, '<', time()),
			'future'      => Condition::time($property, '>', time()),
			'pastToday'   => Condition::time($property, '<', (int)strtotime('tomorrow')),
			'futureToday' => Condition::time($property, '>=', (int)strtotime('today')),
			'today'       => Condition::all(
				Condition::time($property, '>=', (int)strtotime('today')),
				Condition::time($property, '<', (int)strtotime('tomorrow')),
			),
			'after'  => self::boundary($property, '>', $value),
			'before' => self::boundary($property, '<', $value),
			default  => null,
		};
	}

	private static function boundary(string $property, string $op, string $value): ?Condition
	{
		if ($value === '') {
			// The filter ignores a rule that needs a value and has none.
			return null;
		}

		$boundary = strtotime($value);

		// A boundary that is no date matches no row, as after() and before() answer.
		return $boundary === false ? Condition::none() : Condition::time($property, $op, $boundary);
	}

	/**
	 * An exact match. PHP's == compares two numeric strings as numbers
	 * (`10` equals `10.0`), so only a value that is not numeric is certain
	 * to be compared as text, byte for byte, which is what SQL's = does.
	 */
	private static function text(string $property, string $operator, string $value): ?Condition
	{
		if ($operator !== 'equal' || $value === '' || is_numeric($value)) {
			return null;
		}

		return Condition::compare($property, '=', $value);
	}
}
