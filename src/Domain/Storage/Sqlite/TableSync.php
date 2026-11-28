<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

/**
 * Keeps a collection's tables in step with its layout.
 *
 * Three tables: `objects` (a row per object, a column per property),
 * `columns` (the kind each column's values were stored with) and `meta`
 * (the layout the table was last synced to, and when it was last built).
 *
 * What a schema change costs:
 *  - a new property: one ALTER TABLE ADD COLUMN;
 *  - a changed index list: SQL indexes created or dropped;
 *  - a removed property: nothing, its column stays and is ignored;
 *  - a property whose kind changed: the values in the column are of the old
 *    kind and cannot be converted in place, so sync() reports it and the
 *    caller rebuilds the table.
 */
final readonly class TableSync
{
	public const string TABLE = 'objects';

	public const string REBUILD_TABLE = 'objects_new';

	private const string INDEX_PREFIX = 'idx_';

	public function __construct(private TableLayout $layout)
	{
	}

	/**
	 * Bring the tables in step with the layout. A table already in step
	 * costs one query and no write.
	 *
	 * @return bool true when a column changed kind and the table needs a rebuild
	 */
	public function sync(Connection $connection): bool
	{
		if ($this->storedLayout($connection) === $this->layout->hash()) {
			return false;
		}

		return $connection->transaction(function () use ($connection): bool {
			$connection->exec('CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT)');
			$connection->exec('CREATE TABLE IF NOT EXISTS columns (name TEXT PRIMARY KEY, kind TEXT)');

			if (!$this->tableExists($connection, self::TABLE)) {
				$this->createTable($connection, self::TABLE);
				$this->recordColumns($connection);
				$kindChanged = false;
			} else {
				$kindChanged = $this->addMissingColumns($connection);
			}

			if (!$kindChanged) {
				$this->syncIndexes($connection);
				$this->setMeta($connection, 'layout', $this->layout->hash());
			}

			return $kindChanged;
		});
	}

	/**
	 * Create a table with the layout's columns.
	 */
	public function createTable(Connection $connection, string $table): void
	{
		$columns = ['"id" TEXT PRIMARY KEY'];

		foreach ($this->layout->columns as $column => $kind) {
			$columns[] = Connection::quote($column) . ' ' . $kind->sqlType();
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

		foreach ($this->layout->columns as $column => $kind) {
			$connection->run('INSERT OR REPLACE INTO columns (name, kind) VALUES (?, ?)', [$column, $kind->value]);
		}
	}

	/**
	 * Create the SQL indexes the layout asks for and drop the ones it no
	 * longer does.
	 */
	public function syncIndexes(Connection $connection): void
	{
		$wanted = [];
		foreach ($this->layout->indexed as $column) {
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

	public function meta(Connection $connection, string $key): ?string
	{
		$value = $connection->value('SELECT value FROM meta WHERE key = ?', [$key]);

		return is_scalar($value) ? (string)$value : null;
	}

	public function setMeta(Connection $connection, string $key, string $value): void
	{
		$connection->run('INSERT OR REPLACE INTO meta (key, value) VALUES (?, ?)', [$key, $value]);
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
	 * Add a column for each property the table does not have yet.
	 *
	 * Names are compared without case, as SQLite compares them. A column the
	 * layout no longer has keeps its entry in `columns`: its values are still
	 * in the table, and a property that comes back with another kind must be
	 * noticed.
	 *
	 * @return bool true when a column holds values of another kind than the layout gives it
	 */
	private function addMissingColumns(Connection $connection): bool
	{
		$physical = [];
		foreach ($connection->rows(sprintf('PRAGMA table_info(%s)', self::TABLE)) as $info) {
			$physical[strtolower((string)$info['name'])] = true;
		}

		$stored = [];
		foreach ($connection->rows('SELECT name, kind FROM columns') as $row) {
			$stored[strtolower((string)$row['name'])] = (string)$row['kind'];
		}

		$kindChanged = false;

		foreach ($this->layout->columns as $column => $kind) {
			$key = strtolower($column);

			if (!isset($physical[$key])) {
				$connection->exec(sprintf('ALTER TABLE %s ADD COLUMN %s %s', self::TABLE, Connection::quote($column), $kind->sqlType()));
				$connection->run('INSERT OR REPLACE INTO columns (name, kind) VALUES (?, ?)', [$column, $kind->value]);

				continue;
			}

			if (($stored[$key] ?? null) !== $kind->value) {
				$kindChanged = true;
			}
		}

		return $kindChanged;
	}
}
