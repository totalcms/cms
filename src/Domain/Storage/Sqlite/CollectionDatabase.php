<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

/**
 * One collection's database: a table with a row per object and a column per
 * schema property.
 *
 * For a json or markdown collection the table is a copy of the object files
 * and can be rebuilt from them at any time. For a sqlite collection it is the
 * data. This class does not know which: it stores rows and gives them back.
 *
 * The connection opens on first use and brings the table in step with the
 * layout (see TableSync). A column whose kind changed cannot be converted in
 * place, so the table then says it needs a rebuild.
 *
 * Every identifier in a statement comes from the layout and is quoted. No
 * SQL JSON function and no ON CONFLICT clause is used: older SQLite builds
 * have neither.
 *
 * Row writes are the caller's to serialize: every write happens under the
 * collection's index lock (IndexRepository::withIndexLock()), so two writers
 * never depend on SQLite's own locks, which a network mount cannot be
 * trusted with.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") One object per collection is the point: readers, writers and the rebuild share the one connection and the one layout.
 */
final class CollectionDatabase
{
	private readonly Connection $connection;

	private readonly TableSync $sync;

	/** Rows a rebuild writes in one transaction. */
	private const int REBUILD_BATCH = 500;

	/** A column holds values of another kind than the layout gives it. */
	private bool $kindChanged = false;

	/**
	 * Objects waiting to be written to the rebuild table; null when no
	 * rebuild is under way.
	 *
	 * @var list<array<string,mixed>>|null
	 */
	private ?array $rebuild = null;

	public function __construct(
		string $path,
		private readonly TableLayout $layout,
	) {
		$this->sync       = new TableSync($layout);
		$this->connection = new Connection($path, function (Connection $connection): void {
			$this->kindChanged = $this->sync->sync($connection);
		});
	}

	public function layout(): TableLayout
	{
		return $this->layout;
	}

	public function path(): string
	{
		return $this->connection->path;
	}

	/**
	 * Insert the object's row, or replace the row with its id.
	 *
	 * @param array<string,mixed> $object
	 */
	public function upsert(array $object): void
	{
		$this->insertInto(TableSync::TABLE, $object);
	}

	public function delete(string $id): void
	{
		$this->connection->run(sprintf('DELETE FROM %s WHERE "id" = ?', TableSync::TABLE), [$id]);
	}

	/**
	 * The whole object, or null when no row has the id.
	 *
	 * @return array<string,mixed>|null
	 */
	public function get(string $id): ?array
	{
		$rows = $this->connection->rows(
			sprintf('SELECT %s FROM %s WHERE "id" = ?', $this->select($this->allColumns()), TableSync::TABLE),
			[$id],
		);

		return isset($rows[0]) ? $this->layout->toObject($rows[0]) : null;
	}

	public function exists(string $id): bool
	{
		return $this->connection->value(sprintf('SELECT 1 FROM %s WHERE "id" = ? LIMIT 1', TableSync::TABLE), [$id]) !== null;
	}

	/** @return list<string> ordered by id */
	public function ids(): array
	{
		return array_map(
			static fn (array $row): string => (string)$row['id'],
			$this->connection->rows(sprintf('SELECT "id" FROM %s ORDER BY "id"', TableSync::TABLE)),
		);
	}

	public function count(): int
	{
		$count = $this->connection->value(sprintf('SELECT COUNT(*) FROM %s', TableSync::TABLE));

		return is_numeric($count) ? (int)$count : 0;
	}

	/**
	 * The listed columns of every row, ordered by id.
	 *
	 * @return \Generator<int,array<string,mixed>>
	 */
	public function listed(): \Generator
	{
		$cursor = $this->connection->cursor(sprintf('SELECT %s FROM %s ORDER BY "id"', $this->select($this->layout->listed), TableSync::TABLE));

		while (is_array($row = $cursor->fetch(\PDO::FETCH_ASSOC))) {
			yield $this->layout->toObject($row);
		}
	}

	/**
	 * The rows that match a query, and how many match in all.
	 *
	 * @throws \InvalidArgumentException for a column the layout does not hold or may not filter or sort on
	 */
	public function find(RowQuery $query): RowResult
	{
		[$where, $values] = $query->whereSql($this->layout);
		$where            = $where === '' ? '' : ' WHERE ' . $where;

		$sql = sprintf(
			'SELECT %s FROM %s%s ORDER BY %s',
			$this->select($query->whole ? $this->allColumns() : $this->layout->listed),
			TableSync::TABLE,
			$where,
			$query->orderSql($this->layout),
		);

		$paged = $query->limit !== null;
		$rows  = $this->connection->rows(
			$paged ? $sql . ' LIMIT ? OFFSET ?' : $sql,
			$paged ? [...$values, $query->limit, $query->offset] : $values,
		);
		$rows = array_map($this->layout->toObject(...), $rows);

		if (!$paged) {
			return new RowResult($rows, count($rows));
		}

		$total = $this->connection->value(sprintf('SELECT COUNT(*) FROM %s%s', TableSync::TABLE, $where), $values);

		return new RowResult($rows, is_numeric($total) ? (int)$total : 0);
	}

	/**
	 * A rebuild has finished at least once.
	 */
	public function isBuilt(): bool
	{
		return $this->sync->meta($this->connection, 'built') === '1';
	}

	/**
	 * The table was never built, or a column changed kind.
	 */
	public function needsRebuild(): bool
	{
		return !$this->isBuilt() || $this->kindChanged;
	}

	/**
	 * Unix time of the last finished rebuild, 0 if none.
	 */
	public function builtAt(): int
	{
		return (int)$this->sync->meta($this->connection, 'builtAt');
	}

	/**
	 * Start a rebuild: an empty second table with the current layout. A
	 * table left by a rebuild that never finished is dropped.
	 *
	 * Readers and writers keep using the live table until finishRebuild().
	 * A database file is never replaced: another process may have it open
	 * with a WAL file, and a new database beside an old WAL file is corrupt.
	 */
	public function beginRebuild(): void
	{
		$this->connection->transaction(function (): void {
			$this->connection->exec('DROP TABLE IF EXISTS ' . TableSync::REBUILD_TABLE);
			$this->sync->createTable($this->connection, TableSync::REBUILD_TABLE);
		});

		$this->rebuild = [];
	}

	/**
	 * Add an object to the rebuild. Rows are written in batches, each in a
	 * short transaction of its own: the write lock is held while rows are
	 * inserted, never while the caller reads the next object file.
	 *
	 * @param array<string,mixed> $object
	 */
	public function addToRebuild(array $object): void
	{
		if ($this->rebuild === null) {
			throw new \LogicException('addToRebuild() needs beginRebuild() first.');
		}

		$this->rebuild[] = $object;

		if (count($this->rebuild) >= self::REBUILD_BATCH) {
			$this->flushRebuild();
		}
	}

	/**
	 * Take an object out of the rebuild: it was deleted while the rebuild
	 * was reading.
	 */
	public function removeFromRebuild(string $id): void
	{
		$this->flushRebuild();
		$this->connection->run(sprintf('DELETE FROM %s WHERE "id" = ?', TableSync::REBUILD_TABLE), [$id]);
	}

	/**
	 * Swap the rebuilt table in. One transaction drops the live table,
	 * renames the new one into its place, recreates the SQL indexes and
	 * records the layout, so a reader sees the old rows or the new ones and
	 * nothing in between.
	 *
	 * @return int the number of rows in the table
	 */
	public function finishRebuild(): int
	{
		$this->flushRebuild();

		$this->connection->transaction(function (): void {
			$this->connection->exec('DROP TABLE ' . TableSync::TABLE);
			$this->connection->exec(sprintf('ALTER TABLE %s RENAME TO %s', TableSync::REBUILD_TABLE, TableSync::TABLE));
			$this->sync->syncIndexes($this->connection);
			$this->sync->recordColumns($this->connection);
			$this->sync->setMeta($this->connection, 'layout', $this->layout->hash());
			$this->sync->setMeta($this->connection, 'built', '1');
			$this->sync->setMeta($this->connection, 'builtAt', (string)time());
		});

		$this->rebuild     = null;
		$this->kindChanged = false;

		return $this->count();
	}

	public function close(): void
	{
		$this->connection->close();
	}

	/**
	 * @param bool|null $loaded null asks PHP whether pdo_sqlite is loaded
	 *
	 * @throws \RuntimeException naming the extension when it is missing
	 */
	public static function requireDriver(?bool $loaded = null): void
	{
		Connection::requireDriver($loaded);
	}

	/**
	 * @param array<string,mixed> $object
	 */
	private function insertInto(string $table, array $object): void
	{
		$row = $this->layout->toRow($object);

		$this->connection->run(
			sprintf(
				'INSERT OR REPLACE INTO %s (%s) VALUES (%s)',
				$table,
				implode(', ', array_map(Connection::quote(...), array_keys($row))),
				implode(', ', array_fill(0, count($row), '?')),
			),
			array_values($row),
		);
	}

	private function flushRebuild(): void
	{
		if ($this->rebuild === null) {
			throw new \LogicException('No rebuild is under way: call beginRebuild() first.');
		}
		if ($this->rebuild === []) {
			return;
		}

		$objects       = $this->rebuild;
		$this->rebuild = [];

		$this->connection->transaction(function () use ($objects): void {
			foreach ($objects as $object) {
				$this->insertInto(TableSync::REBUILD_TABLE, $object);
			}
		});
	}

	/** @return list<string> id, then every column of the layout */
	private function allColumns(): array
	{
		return [TableLayout::ID, ...array_keys($this->layout->columns)];
	}

	/**
	 * A select list. Every column is aliased to the layout's own spelling:
	 * SQLite column names ignore case, and a column created as `Title` would
	 * otherwise come back under that name when the layout asks for `title`.
	 *
	 * @param list<string> $columns
	 */
	private function select(array $columns): string
	{
		return implode(', ', array_map(
			static fn (string $column): string => Connection::quote($column) . ' AS ' . Connection::quote($column),
			$columns,
		));
	}
}
