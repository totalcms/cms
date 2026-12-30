<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Index\Data;

use TotalCMS\Domain\Storage\Sqlite\Condition;
use TotalCMS\Domain\Storage\Sqlite\RowMatchers;

/**
 * A lookup on a collection: conditions, an order, a page. It is answered by
 * `IndexReader::find()`, in the collection's table, without reading the
 * whole index into PHP.
 *
 *     $paid = $index->find('orders', RowQuery::all()
 *         ->where('status', 'paid')
 *         ->where('total', 100, '>=')
 *         ->orderBy('created', desc: true)
 *         ->limit(20));
 *
 * A query is a value: each call returns a new one. A property can be used
 * when it is in the collection's index. Text is compared exactly and by
 * case, as PHP's === compares it. A property that holds JSON cannot be
 * filtered or sorted (its text is not a value), and neither can a password:
 * filtering on a hash gives it away as surely as returning it. A property
 * the collection does not have, or may not filter on, is an
 * \InvalidArgumentException when the query is run.
 *
 * Supported for extensions: all(), holding(), where(), orderBy() and
 * limit(). The other methods are core's own and may change.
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
		public array $conditions = [],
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

	/**
	 * @internal Condition is the storage layer's own; use where()
	 */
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
	 * @internal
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
	 *
	 * @internal
	 */
	public function whole(): self
	{
		return new self($this->conditions, $this->order, $this->limit, $this->offset, true, $this->matchers, $this->total);
	}
}
