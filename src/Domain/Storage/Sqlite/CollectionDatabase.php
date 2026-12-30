<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

use TotalCMS\Domain\Index\Data\RowQuery;
use TotalCMS\Domain\Index\Data\RowResult;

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
 * trusted with. A rebuild is the caller's to serialize too: one at a time
 * per collection (IndexRepository::withRebuildLock()). A rebuild that is
 * overtaken by another all the same notices and gives up.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") One object per collection is the point: readers, writers and the rebuild share the one connection and the one layout.
 * @SuppressWarnings("PHPMD.TooManyMethods") The same reason: splitting the rebuild's methods out would put a second owner on the connection and the rebuild table.
 */
final class CollectionDatabase
{
	/** Rows a rebuild writes in one transaction. */
	private const int REBUILD_BATCH = 500;

	/** Bytes of text a rebuild holds before it writes, however few rows that is. */
	private const int REBUILD_BATCH_BYTES = 8 * 1024 * 1024;

	/** The most properties a PHP row test can read (RowQuery::matching()). */
	public const int MAX_MATCH_COLUMNS = RowMatchers::MAX_COLUMNS;

	private readonly Connection $connection;

	private readonly RowMatchers $matchers;

	private readonly RowFinder $finder;

	private readonly TableSync $sync;

	/**
	 * Rows waiting to be written to the rebuild table; null when no rebuild
	 * is under way.
	 *
	 * @var list<array<string,string|int|float|null>>|null
	 */
	private ?array $rebuild = null;

	private int $rebuildBytes = 0;

	/** Marks the rebuild table as this rebuild's own. */
	private string $rebuildToken = '';

	/** Unix time this rebuild began reading its source; see builtFrom(). */
	private int $rebuildFrom = 0;

	/**
	 * @param string $synchronous Connection::SYNC_COPY for a copy of object files, Connection::SYNC_DATA when the table is the data
	 */
	public function __construct(
		string $path,
		private readonly TableLayout $layout,
		string $synchronous = Connection::SYNC_COPY,
	) {
		$this->sync       = new TableSync($layout);
		$this->matchers   = new RowMatchers();
		$this->connection = new Connection($path, function (Connection $connection) use ($synchronous): void {
			$this->matchers->register($connection);
			$this->sync->sync($connection);

			// A table that is its collection's data says so itself, so that
			// nothing has to trust the collection's record to know it.
			if ($synchronous === Connection::SYNC_DATA && $this->sync->meta($connection, TableSync::DATA_MARK) !== '1') {
				$this->sync->setMeta($connection, TableSync::DATA_MARK, '1');
			}
		}, $synchronous);

		$this->finder = new RowFinder(
			$this->connection,
			$layout,
			$this->matchers,
			$this->withColumns(...),
			fn (bool $whole): string => $this->select($whole ? $this->allColumns() : $this->layout->listed),
		);
	}

	/**
	 * The connection, for what concerns the file and not the table: whether
	 * another process wrote to it, a checkpoint, the mark that says the
	 * table is its collection's data.
	 */
	public function connection(): Connection
	{
		return $this->connection;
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
	 *
	 * @throws \InvalidArgumentException for an object with no id
	 */
	public function upsert(array $object): void
	{
		$row = $this->layout->toRow($object);

		$this->withColumns(fn () => $this->insertInto(TableSync::TABLE, $row));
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
		$rows = $this->withColumns(fn (): array => $this->connection->rows(
			sprintf('SELECT %s FROM %s WHERE %s = ?', $this->select($this->allColumns()), TableSync::TABLE, TableSync::column(TableLayout::ID)),
			[$id],
		));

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
	 * An array, not a cursor: a statement left half read keeps a read lock
	 * on the table, and a rebuild's table swap on the same connection is
	 * then refused.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function listed(): array
	{
		// Read in the table's own order and sorted here. ORDER BY "id" makes
		// SQLite walk the id index and fetch each row by itself: 89 ms for
		// 50,000 posts, against 25 ms for reading the table straight through.
		$rows = $this->objects(sprintf('SELECT %s FROM %s', $this->select($this->layout->listed), TableSync::TABLE));

		// Usually in order already: a rebuild writes the rows by id. Then one
		// pass says so and nothing is sorted.
		$previous = null;
		foreach ($rows as $row) {
			if ($previous !== null && strcmp($previous, $row[TableLayout::ID]) > 0) {
				// SORT_STRING compares bytes, as SQLite orders text.
				$ids = array_column($rows, TableLayout::ID);
				array_multisort($ids, SORT_ASC, SORT_STRING, $rows);

				break;
			}
			$previous = $row[TableLayout::ID];
		}

		return $rows;
	}

	/**
	 * The rows that match a query, and how many match in all.
	 *
	 * @throws \InvalidArgumentException for a column the layout does not hold or may not filter or sort on
	 * @throws InconsistentOrderException for a sort of text that PHP has no consistent order for: sort in PHP
	 * @throws \Throwable                what a PHP row test of the query threw
	 */
	public function find(RowQuery $query): RowResult
	{
		return $this->finder->find($query);
	}

	/**
	 * A page of rows as they are stored, each value read with the kind it
	 * was written with, not the kind the layout gives its column now. For a
	 * table that rebuilds from its own rows after a property changed kind:
	 * the old values have to be read as what they are before they can be
	 * converted. A column the layout no longer has is included.
	 *
	 * @return list<array<string,mixed>> ordered by id
	 */
	public function storedObjects(int $limit, int $offset): array
	{
		$kinds = $this->sync->storedKinds($this->connection);
		$rows  = $this->connection->rows(sprintf('SELECT * FROM %s ORDER BY "id" LIMIT ? OFFSET ?', TableSync::TABLE), [$limit, $offset]);

		foreach ($rows as $index => $row) {
			$object = [];
			foreach ($row as $column => $value) {
				// Keyed by property: a column's name is not always its property's.
				$object[$this->layout->property((string)$column)] = ($kinds[strtolower((string)$column)] ?? ColumnKind::Text)->fromSql($value);
			}
			$rows[$index] = $object;
		}

		return $rows;
	}

	/**
	 * A rebuild has finished, and nothing since has made the rows stale.
	 */
	public function isBuilt(): bool
	{
		return $this->sync->meta($this->connection, 'built') === '1';
	}

	/**
	 * The table was never built, or a schema change left its rows not
	 * matching the layout (a property changed kind). Read from the database
	 * each time, so every process agrees.
	 */
	public function needsRebuild(): bool
	{
		return !$this->isBuilt();
	}

	/**
	 * Unix time of the last finished rebuild, 0 if none.
	 */
	public function builtAt(): int
	{
		return (int)$this->sync->meta($this->connection, 'builtAt');
	}

	/**
	 * Unix time the last finished rebuild began reading its source, 0 if
	 * none or if it finished before this was recorded. Everything on disk
	 * at that moment is in the table, which is how a queued rebuild knows a
	 * later one already did its work.
	 */
	public function builtFrom(): int
	{
		return (int)$this->sync->meta($this->connection, 'builtFrom');
	}

	/**
	 * Start a rebuild: an empty second table with the current layout. A
	 * table left by a rebuild that never finished is dropped.
	 *
	 * Readers and writers keep using the live table until finishRebuild().
	 * A database file is never replaced: another process may have it open
	 * with a WAL file, and a new database beside an old WAL file is corrupt.
	 *
	 * The caller makes sure only one rebuild of a collection runs at a time.
	 * Should another one start all the same, it drops this rebuild's table,
	 * and this rebuild then throws instead of swapping in a table that is
	 * not its own.
	 */
	public function beginRebuild(?int $readFrom = null): void
	{
		$token = bin2hex(random_bytes(8));
		// The caller passes the time it started listing the source, when that
		// was before this call; see builtFrom().
		$this->rebuildFrom = $readFrom ?? time();

		$this->connection->transaction(function () use ($token): void {
			$this->connection->exec('DROP TABLE IF EXISTS ' . TableSync::REBUILD_TABLE);
			$this->sync->createTable($this->connection, TableSync::REBUILD_TABLE);
			$this->sync->setMeta($this->connection, 'rebuild', $token);
		});

		$this->rebuild      = [];
		$this->rebuildBytes = 0;
		$this->rebuildToken = $token;
	}

	/**
	 * Add an object to the rebuild. Rows are written in batches, each in a
	 * short transaction of its own: the write lock is held while rows are
	 * inserted, never while the caller reads the next object file.
	 *
	 * An object that cannot be stored throws here, at its own call, and
	 * nothing of it is kept: the caller skips it and goes on.
	 *
	 * @param array<string,mixed> $object
	 *
	 * @throws \InvalidArgumentException for an object with no id
	 */
	public function addToRebuild(array $object): void
	{
		if ($this->rebuild === null) {
			throw new \LogicException('addToRebuild() needs beginRebuild() first.');
		}

		$row             = $this->layout->toRow($object);
		$this->rebuild[] = $row;

		foreach ($row as $value) {
			$this->rebuildBytes += is_string($value) ? strlen($value) : 8;
		}

		if (count($this->rebuild) >= self::REBUILD_BATCH || $this->rebuildBytes >= self::REBUILD_BATCH_BYTES) {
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
	 * When this throws, nothing was swapped and the rows already added are
	 * kept: calling it again finishes the same rebuild.
	 *
	 * @throws \RuntimeException when another rebuild has taken over
	 *
	 * @return int the number of rows in the table
	 */
	public function finishRebuild(): int
	{
		$this->flushRebuild();

		$this->connection->transaction(function (): void {
			$this->requireOwnRebuild();
			$this->connection->exec('DROP TABLE ' . TableSync::TABLE);
			$this->connection->exec(sprintf('ALTER TABLE %s RENAME TO %s', TableSync::REBUILD_TABLE, TableSync::TABLE));
			$this->sync->syncIndexes($this->connection);
			$this->sync->recordColumns($this->connection);
			$this->sync->clearMeta($this->connection, 'rebuild');
			$this->sync->setMeta($this->connection, 'layout', $this->layout->hash());
			$this->sync->setMeta($this->connection, 'version', (string)TableLayout::VERSION);
			$this->sync->setMeta($this->connection, 'built', '1');
			$this->sync->setMeta($this->connection, 'builtAt', (string)time());
			$this->sync->setMeta($this->connection, 'builtFrom', (string)$this->rebuildFrom);
		});

		$this->rebuild = null;
		$this->connection->releaseFreePages();

		return $this->count();
	}

	public function close(): void
	{
		$this->connection->close();
	}

	private function flushRebuild(): void
	{
		if ($this->rebuild === null) {
			throw new \LogicException('No rebuild is under way: call beginRebuild() first.');
		}
		if ($this->rebuild === []) {
			return;
		}

		$rows = $this->rebuild;

		$this->connection->transaction(function () use ($rows): void {
			$this->requireOwnRebuild();
			foreach ($rows as $row) {
				$this->insertInto(TableSync::REBUILD_TABLE, $row);
			}
		});

		// Only now: a batch whose write failed is still here to write again.
		$this->rebuild      = [];
		$this->rebuildBytes = 0;
	}

	/**
	 * Inside a write transaction: the rebuild table is still the one this
	 * rebuild created.
	 */
	private function requireOwnRebuild(): void
	{
		if ($this->sync->meta($this->connection, 'rebuild') !== $this->rebuildToken) {
			$this->rebuild = null;

			throw new \RuntimeException('This rebuild was abandoned: another rebuild of the same collection started while it ran.');
		}
	}

	/**
	 * @param array<string,string|int|float|null> $row
	 */
	private function insertInto(string $table, array $row): void
	{
		$this->connection->run(
			sprintf(
				'INSERT OR REPLACE INTO %s (%s) VALUES (%s)',
				$table,
				implode(', ', array_map(fn (string $property): string => Connection::quote($this->layout->column($property)), array_keys($row))),
				implode(', ', array_fill(0, count($row), '?')),
			),
			array_values($row),
		);
	}

	/**
	 * The rows of a query as objects.
	 *
	 * @param list<string|int|float|null> $values
	 *
	 * @return list<array<string,mixed>>
	 */
	private function objects(string $sql, array $values = []): array
	{
		return $this->layout->toObjects($this->withColumns(fn (): array => $this->connection->rows($sql, $values)));
	}

	/**
	 * Run a statement that names the layout's columns. When the table turns
	 * out to lack one (another process, with an older schema, rebuilt the
	 * table after this connection opened), add the column and try once more.
	 *
	 * @template T
	 *
	 * @param \Closure(): T $work
	 *
	 * @return T
	 */
	private function withColumns(\Closure $work): mixed
	{
		try {
			return $work();
		} catch (\PDOException $exception) {
			$message = $exception->getMessage();
			if (!str_contains($message, 'no such column') && !str_contains($message, 'has no column named')) {
				throw $exception;
			}

			$this->sync->repair($this->connection);

			return $work();
		}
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
			fn (string $property): string => TableSync::column($this->layout->column($property)) . ' AS ' . Connection::quote($property),
			$columns,
		));
	}
}
