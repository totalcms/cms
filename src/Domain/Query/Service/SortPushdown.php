<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Query\Service;

use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/**
 * Sort rules as the ORDER BY of a query on a collection's table, giving the
 * order CollectionSorter gives for the same rules:
 *
 * - text is compared as PHP's <=> compares two strings, or as
 *   strnatcasecmp() does for a natural rule;
 * - a row with no value, or with empty text, comes last in both directions;
 * - rows that compare equal come in id order, which is the order the sorter
 *   is handed them in and keeps.
 *
 * A sort this cannot give exactly is not planned at all (see plan()), and
 * the caller sorts in PHP as before.
 */
final readonly class SortPushdown
{
	/**
	 * @param list<array{column:string,desc:bool,compare:string}> $terms
	 */
	private function __construct(
		private array $terms,
	) {
	}

	/**
	 * @param array<array<string,mixed>> $rules CollectionSorter rules, as SortRuleParser writes them
	 *
	 * @return self|null null when the sort cannot run in SQL: it shuffles, or it names a nested property,
	 *                   a property a listing row does not hold, a list or other structured value, or
	 *                   asks for a natural order of something that is not text
	 */
	public static function plan(TableLayout $layout, array $rules): ?self
	{
		$terms = [];

		foreach ($rules as $rule) {
			if (isset($rule['shuffle']) && (bool)$rule['shuffle']) {
				return null;
			}
			if (!isset($rule['property'])) {
				// CollectionSorter skips it too.
				continue;
			}

			$property = $rule['property'];
			if (!is_string($property) || !in_array($property, $layout->listed, true) || !$layout->isFilterable($property)) {
				return null;
			}

			$kind    = $layout->kind($property);
			$natural = isset($rule['natural']) && (bool)$rule['natural'];
			if ($natural && $kind !== ColumnKind::Text) {
				return null;
			}

			$terms[] = [
				'column'  => $property,
				'desc'    => isset($rule['reverse']) && (bool)$rule['reverse'],
				'compare' => self::compare($layout, $property, $kind, $natural),
			];
		}

		return new self($terms);
	}

	public function apply(RowQuery $query): RowQuery
	{
		foreach ($this->terms as $term) {
			$query = $query->orderBy($term['column'], $term['desc'], $term['compare'], emptyLast: true);
		}

		return $query;
	}

	private static function compare(TableLayout $layout, string $property, ColumnKind $kind, bool $natural): string
	{
		if ($kind !== ColumnKind::Text) {
			// Numbers and booleans have one order, in PHP and in SQL.
			return 'native';
		}
		if ($natural) {
			return 'natural';
		}

		// A date is ISO 8601 text, which is never a numeric string, and PHP
		// compares two strings that are not numeric byte by byte, as SQLite
		// does. So a date needs no call into PHP for each comparison.
		return $layout->isDate($property) ? 'native' : 'php';
	}
}
