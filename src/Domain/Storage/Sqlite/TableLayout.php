<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

/**
 * A collection's table as its schema describes it.
 *
 * One column per property, which of them a listing returns, and which get a
 * SQL index. It is also the only source of SQL identifiers: a query names a
 * column only after has() or kind() has accepted it, so nothing a caller
 * sends can become part of a statement.
 */
final readonly class TableLayout
{
	/**
	 * Raised when the way a row is stored changes, so every table is rebuilt.
	 */
	public const int VERSION = 1;

	public const string ID = 'id';

	private string $hash;

	/**
	 * @param array<string,ColumnKind> $columns property => kind, without id
	 * @param list<string>             $listed  id first, then the schema's index list, or every column when that list is empty; never a password
	 * @param list<string>             $indexed the columns that get a SQL index
	 * @param list<string>             $secret  the password columns
	 * @param array<string,mixed>      $empty   property => the value an object has for it when its stored copy holds none
	 *                                          (`''`, `false`, `[]`, the schema's default). A column added to a table
	 *                                          that already has rows is filled with it, so a listing shows what reading
	 *                                          the object shows. Not part of the hash: it changes no column
	 * @param array<string,string>     $renamed property => column name, for the few properties whose column cannot
	 *                                          carry the property's own name: SQLite column names ignore case, so of
	 *                                          two properties `name` and `Name` only one can be the column `name`
	 * @param list<string>             $dates   the columns whose property is a date: text that is ISO 8601 with its
	 *                                          UTC offset, or empty. Not part of the hash: it changes no column
	 */
	public function __construct(
		public array $columns,
		public array $listed,
		public array $indexed,
		public array $secret = [],
		public array $empty = [],
		public array $renamed = [],
		public array $dates = [],
	) {
		$this->hash = sha1((string)json_encode([
			self::VERSION,
			array_map(static fn (ColumnKind $kind): string => $kind->value, $columns),
			$listed,
			$indexed,
			$secret,
			$renamed,
		]));
	}

	public function has(string $column): bool
	{
		return $column === self::ID || isset($this->columns[$column]);
	}

	/**
	 * @throws \InvalidArgumentException for a column the layout does not hold
	 */
	public function kind(string $column): ColumnKind
	{
		if ($column === self::ID) {
			return ColumnKind::Text;
		}

		return $this->columns[$column] ?? throw new \InvalidArgumentException(sprintf('The collection has no property "%s".', $column));
	}

	/**
	 * The name of a property's column in the table. The property's own name,
	 * except where two properties differ only by case.
	 */
	public function column(string $property): string
	{
		return $this->renamed[$property] ?? $property;
	}

	/**
	 * The property a column of the table holds: the reverse of column().
	 */
	public function property(string $column): string
	{
		$property = array_search($column, $this->renamed, true);

		return is_string($property) ? $property : $column;
	}

	/**
	 * The column holds dates, so its text can be read as a moment.
	 */
	public function isDate(string $column): bool
	{
		return in_array($column, $this->dates, true);
	}

	public function isSecret(string $column): bool
	{
		return in_array($column, $this->secret, true);
	}

	/**
	 * A lookup may filter or sort on the column: it exists, its values are
	 * plain (JSON text is not a value to compare), and it is not a password.
	 * Filtering on a hash gives it away as surely as returning it.
	 */
	public function isFilterable(string $column): bool
	{
		return $this->has($column) && $this->kind($column) !== ColumnKind::Json && !$this->isSecret($column);
	}

	/**
	 * Changes when a column, its kind, the listing, the SQL indexes or which
	 * columns are passwords change.
	 */
	public function hash(): string
	{
		return $this->hash;
	}

	/**
	 * The row for an object: every column, null for a property the object
	 * does not have. A key that is not a property is dropped, as
	 * ObjectFactory drops it.
	 *
	 * @param array<string,mixed> $object
	 *
	 * @throws \InvalidArgumentException for an object with no id
	 *
	 * @return array<string,string|int|float|null> column => SQL value, id included
	 */
	public function toRow(array $object): array
	{
		$id = ColumnKind::Text->toSql($object[self::ID] ?? null);
		if ($id === null || $id === '') {
			// SQLite accepts any number of rows whose primary key is NULL.
			throw new \InvalidArgumentException('An object needs an id to be stored.');
		}

		$row = [self::ID => $id];

		foreach ($this->columns as $column => $kind) {
			$row[$column] = $kind->toSql($object[$column] ?? null);
		}

		return $row;
	}

	/**
	 * The object for a row, decoding whichever columns the row has. A column
	 * the layout no longer holds (a property since removed from the schema)
	 * is left out.
	 *
	 * @param array<string,mixed> $row
	 *
	 * @return array<string,mixed>
	 */
	public function toObject(array $row): array
	{
		$object = [];

		foreach ($row as $column => $value) {
			if ($this->has($column)) {
				$object[$column] = $this->kind($column)->fromSql($value);
			}
		}

		return $object;
	}

	/**
	 * Many rows of one query as objects: what toObject() gives for each,
	 * worked out per column once and not per value. A listing of 10,000 rows
	 * has 100,000 values, most of them text that is already what it should
	 * be; asking each one its kind took as long as reading them from disk.
	 *
	 * @param list<array<string,mixed>> $rows rows with the same columns
	 *
	 * @return list<array<string,mixed>>
	 */
	public function toObjects(array $rows): array
	{
		if ($rows === []) {
			return [];
		}

		[$text, $bool, $number, $other, $unknown] = $this->columnsByKind(array_keys($rows[0]));

		// In place: a large listing is not held twice. A value that already
		// is what its kind reads it as (nearly all of them) is left alone;
		// anything else goes through fromSql(), which decides.
		foreach ($rows as $index => $row) {
			foreach ($text as $column) {
				if ($row[$column] !== null && !is_string($row[$column])) {
					$row[$column] = (string)$row[$column];
				}
			}
			foreach ($bool as $column) {
				if ($row[$column] !== null) {
					$row[$column] = (bool)$row[$column];
				}
			}
			foreach ($number as $column) {
				if ($row[$column] !== null && !is_int($row[$column]) && !is_float($row[$column])) {
					$row[$column] = ColumnKind::Number->fromSql($row[$column]);
				}
			}
			foreach ($other as $column => $kind) {
				if ($row[$column] !== null) {
					$row[$column] = $kind->fromSql($row[$column]);
				}
			}
			foreach ($unknown as $column) {
				unset($row[$column]);
			}
			$rows[$index] = $row;
		}

		return $rows;
	}

	/**
	 * The columns of a row, sorted by how their values are read.
	 *
	 * @param list<string> $columns
	 *
	 * @return array{list<string>, list<string>, list<string>, array<string,ColumnKind>, list<string>} text, bool, number, every other kind, and the columns the layout does not hold
	 */
	private function columnsByKind(array $columns): array
	{
		$text    = [];
		$bool    = [];
		$number  = [];
		$other   = [];
		$unknown = [];

		foreach ($columns as $column) {
			if (!$this->has($column)) {
				$unknown[] = $column;

				continue;
			}

			$kind = $this->kind($column);
			match ($kind) {
				ColumnKind::Text   => $text[]         = $column,
				ColumnKind::Bool   => $bool[]         = $column,
				ColumnKind::Number => $number[]       = $column,
				default            => $other[$column] = $kind,
			};
		}

		return [$text, $bool, $number, $other, $unknown];
	}
}
