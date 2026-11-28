<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

/**
 * PHP that SQLite calls while it runs a query on one connection.
 *
 * One SQL function, `tcms_match`, asks a PHP closure whether a row matches,
 * two small ones read a text as PHP reads it (a number, a date), and two
 * collations order text as PHP does. So the filter and sort code the
 * rest of Total CMS already uses decides the answer, and SQLite still reads
 * only the rows of the page.
 *
 * A closure given here must never run a query on the connection that is
 * calling it.
 */
final class RowMatchers
{
	public const string FUNCTION = 'tcms_match';

	/** Whether a text is a number to PHP (is_numeric()). */
	public const string IS_NUMERIC = 'tcms_numeric';

	/** A text read as a moment, as strtotime() reads it: seconds since 1970, or NULL when it is no date. */
	public const string TIME = 'tcms_time';

	/** Text ordered as PHP's <=> orders two strings: numeric strings as numbers, anything else by bytes. */
	public const string COLLATE_PHP = 'tcms_php';

	/** Text ordered as strnatcasecmp() orders it: `img2` before `IMG10`. */
	public const string COLLATE_NATURAL = 'tcms_natural';

	/** SQLite gives a function at most 100 arguments, and the first is the handle. */
	public const int MAX_COLUMNS = 99;

	/** @var array<int,array{columns:list<string>,kinds:list<ColumnKind>,predicate:\Closure}> */
	private array $active = [];

	private int $last = 0;

	private ?\Throwable $thrown = null;

	/**
	 * Give a newly opened connection the function and the collations.
	 */
	public function register(Connection $connection): void
	{
		$connection->createFunction(self::FUNCTION, $this->dispatch(...));
		$connection->createFunction(self::IS_NUMERIC, static fn (mixed $text): int => is_string($text) && is_numeric($text) ? 1 : 0);
		$connection->createFunction(self::TIME, static function (mixed $text): ?int {
			$time = is_string($text) ? strtotime($text) : false;

			return $time === false ? null : $time;
		});
		$connection->createCollation(self::COLLATE_PHP, static fn (string $a, string $b): int => $a <=> $b);
		$connection->createCollation(self::COLLATE_NATURAL, strnatcasecmp(...));
	}

	/**
	 * Run $work with the row tests in place.
	 *
	 * $work is given the SQL that applies them (terms joined with AND, empty
	 * when there is no test) and the values that SQL binds.
	 *
	 * What a test throws is not allowed to travel through SQLite's own code:
	 * it is kept, the test answers "no" for that row and every later one, and
	 * it is thrown here once the statement has finished.
	 *
	 * @template T
	 *
	 * @param list<array{columns:list<string>,predicate:\Closure}> $matchers
	 * @param \Closure(string, list<int>): T                       $work
	 *
	 * @return T
	 *
	 * @throws \InvalidArgumentException for a column the layout does not hold, or a password
	 */
	public function during(TableLayout $layout, array $matchers, \Closure $work): mixed
	{
		$terms   = [];
		$handles = [];

		foreach ($matchers as $matcher) {
			$kinds   = [];
			$columns = [];
			foreach ($matcher['columns'] as $column) {
				// kind() throws for a column the layout does not hold.
				$kinds[] = $layout->kind($column);
				if ($layout->isSecret($column)) {
					throw new \InvalidArgumentException(sprintf('Cannot filter on the property "%s".', $column));
				}
				$columns[] = TableSync::column($layout->column($column));
			}

			$handle                = ++$this->last;
			$this->active[$handle] = ['columns' => $matcher['columns'], 'kinds' => $kinds, 'predicate' => $matcher['predicate']];
			$handles[]             = $handle;
			$terms[]               = sprintf('%s(%s)', self::FUNCTION, implode(', ', ['?', ...$columns]));
		}

		try {
			$result = $work(implode(' AND ', $terms), $handles);
		} finally {
			foreach ($handles as $handle) {
				unset($this->active[$handle]);
			}
			$thrown       = $this->thrown;
			$this->thrown = null;
		}

		if ($thrown instanceof \Throwable) {
			throw $thrown;
		}

		return $result;
	}

	/**
	 * What SQLite calls for each row: the handle, then the row's values in
	 * the order the test named its columns.
	 */
	private function dispatch(mixed ...$arguments): int
	{
		if ($this->thrown instanceof \Throwable) {
			return 0;
		}

		$matcher = $this->active[(int)($arguments[0] ?? 0)] ?? null;
		if ($matcher === null) {
			return 0;
		}

		$record = [];
		foreach ($matcher['columns'] as $index => $column) {
			$value           = $arguments[$index + 1] ?? null;
			$record[$column] = $value === null ? null : $matcher['kinds'][$index]->fromSql($value);
		}

		try {
			return ($matcher['predicate'])($record) ? 1 : 0;
		} catch (\Throwable $throwable) {
			$this->thrown = $throwable;

			return 0;
		}
	}
}
