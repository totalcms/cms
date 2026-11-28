<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

/**
 * Keeps a collection's tables in step with its layout.
 *
 * Three tables: `objects` (a row per object, a column per property),
 * `columns` (the kind each column's values were stored with) and `meta`
 * (the layout the table was last synced to, whether it is built, and when).
 *
 * What a schema change costs:
 *  - a new property: one ALTER TABLE ADD COLUMN, and one UPDATE that gives
 *    existing rows the property's empty value;
 *  - a changed index list: SQL indexes created or dropped;
 *  - a removed property: nothing, its column stays and is ignored;
 *  - a property whose kind changed, or whose name changed by case only: the
 *    values in the column cannot be converted in place, so the table is
 *    marked as not built and the caller rebuilds it.
 *
 * "Not built" is stored in the database, not kept in memory, so every
 * process sees it and a later open does not have to work it out again.
 */
final readonly class TableSync
{
	public const string TABLE = 'objects';

	public const string REBUILD_TABLE = 'objects_new';

	private const string INDEX_PREFIX = 'idx_';

	/** The `meta` key that says the table is its collection's data, not a copy of files. */
	public const string DATA_MARK = 'data';

	public function __construct(private TableLayout $layout)
	{
	}

	/**
	 * A column of the live table (by its column name, see
	 * TableLayout::column()), written so SQLite cannot mistake it.
	 *
	 * SQLite reads a double-quoted name that matches no column as a string
	 * literal: `SELECT "legacy"` from a table without that column returns
	 * the text "legacy" for every row, and a filter on it compares against
	 * that text. With the table in front, a missing column is an error.
	 */
	public static function column(string $name): string
	{
		return self::TABLE . '.' . Connection::quote($name);
	}

	/**
	 * Bring the tables in step with the layout. A table already in step
	 * costs one query and no write.
	 */
	public function sync(Connection $connection): void
	{
		if ($this->storedLayout($connection) !== $this->layout->hash()) {
			$this->repair($connection);
		}
	}

	/**
	 * Bring the tables in step with the layout whatever the stored layout
	 * says. For a statement that found a column missing: another process,
	 * with an older schema, rebuilt the table after this one synced.
	 */
	public function repair(Connection $connection): void
	{
		$connection->transaction(function () use ($connection): void {
			$connection->exec('CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT)');
			$connection->exec('CREATE TABLE IF NOT EXISTS columns (name TEXT PRIMARY KEY, kind TEXT)');

			if (!$this->tableExists($connection, self::TABLE)) {
				$this->createTable($connection, self::TABLE);
				$this->recordColumns($connection);
			} elseif ($this->addMissingColumns($connection) || $this->meta($connection, 'version') !== (string)TableLayout::VERSION) {
				// The rows no longer match the layout. Say so where every
				// process reads it; the `columns` table keeps the kinds the
				// values were stored with until the rebuild replaces it.
				$this->setMeta($connection, 'built', '0');
			}

			$this->syncIndexes($connection);
			$this->setMeta($connection, 'layout', $this->layout->hash());
			$this->setMeta($connection, 'version', (string)TableLayout::VERSION);
		});
	}

	/**
	 * Create a table with the layout's columns.
	 */
	public function createTable(Connection $connection, string $table): void
	{
		// NOT NULL: SQLite alone among databases lets a primary key be NULL,
		// any number of times.
		$columns = ['"id" TEXT PRIMARY KEY NOT NULL'];

		// The listed columns first. SQLite reads a row's columns in order, and
		// a long value (a post's body) spills onto pages of its own: a listed
		// column stored after it costs a listing those pages for every row.
		// Measured on 10,000 posts: 364 ms with `updated` after `body`, 11 ms
		// with it before.
		$listed = array_values(array_filter(
			$this->layout->listed,
			fn (string $property): bool => isset($this->layout->columns[$property]),
		));
		$order = [...$listed, ...array_diff(array_keys($this->layout->columns), $listed)];

		foreach ($order as $property) {
			$columns[] = Connection::quote($this->layout->column($property)) . ' ' . $this->layout->columns[$property]->sqlType();
		}

		$connection->exec(sprintf('CREATE TABLE %s (%s)', $table, implode(', ', $columns)));
	}

	/**
	 * Make the `columns` table hold exactly the layout's columns. Right after
	 * the table was created or rebuilt, when it has no other column.
	 */
	public function recordColumns(Connection $connection): void
	{
		$connection->exec('DELETE FROM columns');

		foreach ($this->layout->columns as $property => $kind) {
			$connection->run('INSERT OR REPLACE INTO columns (name, kind) VALUES (?, ?)', [$this->layout->column($property), $kind->value]);
		}
	}

	/**
	 * Create the SQL indexes the layout asks for and drop the ones it no
	 * longer does.
	 */
	public function syncIndexes(Connection $connection): void
	{
		$wanted = [];
		foreach ($this->layout->indexed as $property) {
			$column                               = $this->layout->column($property);
			$wanted[self::INDEX_PREFIX . $column] = $column;
		}

		foreach ($connection->rows(sprintf('PRAGMA index_list(%s)', self::TABLE)) as $index) {
			$name = (string)$index['name'];
			if (!str_starts_with($name, self::INDEX_PREFIX)) {
				continue;
			}
			if (isset($wanted[$name])) {
				unset($wanted[$name]);

				continue;
			}
			$connection->exec('DROP INDEX ' . Connection::quote($name));
		}

		foreach ($wanted as $name => $column) {
			$connection->exec(sprintf('CREATE INDEX IF NOT EXISTS %s ON %s (%s)', Connection::quote($name), self::TABLE, Connection::quote($column)));
		}
	}

	/**
	 * The kind each column's values were stored with, by lower-cased name.
	 *
	 * @return array<string,ColumnKind>
	 */
	public function storedKinds(Connection $connection): array
	{
		$kinds = [];
		foreach ($connection->rows('SELECT name, kind FROM columns') as $row) {
			$kind = ColumnKind::tryFrom((string)$row['kind']);
			if ($kind instanceof ColumnKind) {
				$kinds[strtolower((string)$row['name'])] = $kind;
			}
		}

		return $kinds;
	}

	public function meta(Connection $connection, string $key): ?string
	{
		$value = $connection->value('SELECT value FROM meta WHERE key = ?', [$key]);

		return is_scalar($value) ? (string)$value : null;
	}

	public function setMeta(Connection $connection, string $key, string $value): void
	{
		$connection->run('INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)', [$key, $value]);
	}


	public function clearMeta(Connection $connection, string $key): void
	{
		$connection->run('DELETE FROM meta WHERE key = ?', [$key]);
	}

	private function storedLayout(Connection $connection): ?string
	{
		return $this->tableExists($connection, 'meta') ? $this->meta($connection, 'layout') : null;
	}

	private function tableExists(Connection $connection, string $table): bool
	{
		return $connection->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]) !== null;
	}

	/**
	 * Add a column for each property the table does not have yet, and give
	 * existing rows the property's empty value: reading an object returns
	 * `false` for a toggle its file does not hold, and a listing that
	 * returned NULL would drop the object from every "not featured" filter.
	 *
	 * Names are compared without case, as SQLite compares them. A column the
	 * layout no longer has keeps its entry in `columns`: its values are still
	 * in the table, and a property that comes back with another kind must be
	 * noticed.
	 *
	 * @return bool true when a column's values no longer fit the layout: its kind changed, or its name changed by case only
	 */
	private function addMissingColumns(Connection $connection): bool
	{
		$physical = [];
		foreach ($connection->rows(sprintf('PRAGMA table_info(%s)', self::TABLE)) as $info) {
			$physical[strtolower((string)$info['name'])] = (string)$info['name'];
		}

		$stored = [];
		foreach ($connection->rows('SELECT name, kind FROM columns') as $row) {
			$stored[strtolower((string)$row['name'])] = (string)$row['kind'];
		}

		$stale = false;

		foreach ($this->layout->columns as $property => $kind) {
			$column = $this->layout->column($property);
			$key    = strtolower($column);

			if (!isset($physical[$key])) {
				$connection->exec(sprintf('ALTER TABLE %s ADD COLUMN %s %s', self::TABLE, Connection::quote($column), $kind->sqlType()));
				$connection->run('INSERT OR REPLACE INTO columns (name, kind) VALUES (?, ?)', [$column, $kind->value]);

				$empty = $kind->toSql($this->layout->empty[$property] ?? null);
				if ($empty !== null) {
					$connection->run(sprintf('UPDATE %s SET %s = ?', self::TABLE, Connection::quote($column)), [$empty]);
				}

				continue;
			}

			// `Title` renamed to `title` is another property to PHP and the
			// same column to SQLite: the old values are not the new property's.
			if (($stored[$key] ?? null) !== $kind->value || $physical[$key] !== $column) {
				$stale = true;
			}
		}

		return $stale;
	}
}
