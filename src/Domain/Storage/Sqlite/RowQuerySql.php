<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

use TotalCMS\Domain\Index\Data\RowQuery;

/**
 * A RowQuery written as SQL for one collection's table.
 *
 * The query says what is wanted (conditions, an order, a page) and knows
 * nothing of a table. Here its columns are checked against the collection's
 * layout and named as the table names them. A value is always bound, never
 * written into the statement.
 */
final class RowQuerySql
{
	/**
	 * The WHERE clause (without the keyword, empty when there is no
	 * condition) and the values it binds.
	 *
	 * @throws \InvalidArgumentException for a column the layout does not hold or may not filter on, or an unknown operator
	 *
	 * @return array{0:string,1:list<string|int|float|null>}
	 */
	public static function where(RowQuery $query, TableLayout $layout, bool $indexBooleans = true): array
	{
		$parts  = [];
		$values = [];

		foreach ($query->conditions as $condition) {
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
	public static function order(RowQuery $query, TableLayout $layout, bool $plainLead = false, array $bytes = []): string
	{
		$parts = [];
		$byId  = false;

		foreach ($query->order as $index => $order) {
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
