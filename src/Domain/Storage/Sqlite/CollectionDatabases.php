<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

use TotalCMS\Infrastructure\Filesystem\PathUtils;

/**
 * The registry of collection databases: one open CollectionDatabase per
 * collection, at `{collection}/.collection.sqlite`.
 */
final class CollectionDatabases
{
	public const string FILE = '.collection.sqlite';

	/**
	 * Every live registry, so a test can close all connections before it
	 * wipes or copies a data folder. A database copied while a connection is
	 * open leaves its WAL file behind.
	 *
	 * @var list<\WeakReference<self>>
	 */
	private static array $registries = [];

	/** @var array<string,CollectionDatabase> */
	private array $open = [];

	/** @var array<string,bool> what marksData() read, until the database is closed */
	private array $marked = [];

	/**
	 * @param \Closure(string): TableLayout $layoutFor the layout of a collection's schema as it is now.
	 *                                                 A closure, not the factory: the factory reads
	 *                                                 schemas, the schema services read collections,
	 *                                                 and the collection repository needs this registry
	 * @param \Closure(string): bool        $holdsData whether a collection's table is its data (a sqlite
	 *                                                 collection) and not a copy of object files.
	 *                                                 It reads the collection, so it is never asked
	 *                                                 while a collection is being read (see tableIds())
	 */
	public function __construct(
		private readonly string $datadir,
		private readonly \Closure $layoutFor,
		private readonly \Closure $holdsData,
	) {
		self::$registries[] = \WeakReference::create($this);
	}

	/**
	 * The collection's table is its data: a sqlite collection. Its database
	 * is never deleted, and its rows are written to disk before a save
	 * returns.
	 *
	 * True when the collection says so, and also when the database itself
	 * does (see marksData()). The collection's record is one small file that
	 * can be deleted, restored from an old backup or held stale by a
	 * long-running worker, and none of that may turn a collection's only
	 * copy of its objects into something to throw away.
	 */
	public function holdsData(string $collection): bool
	{
		return ($this->holdsData)($collection) || $this->marksData($collection);
	}

	/**
	 * The database is marked as holding its collection's objects. The mark
	 * is written the first time a sqlite collection's database is opened,
	 * and removed when the collection is converted to files.
	 *
	 * Read on a connection of its own, without a layout, like tableIds().
	 * A database that cannot be read is not marked: a damaged copy must
	 * still be replaceable.
	 */
	public function marksData(string $collection): bool
	{
		if (isset($this->marked[$collection])) {
			return $this->marked[$collection];
		}
		if (!$this->exists($collection)) {
			return false;
		}

		$connection = new Connection($this->path($collection), static function (): void {
		});

		try {
			$hasMeta = $connection->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'meta'") !== null;

			return $this->marked[$collection] = $hasMeta && $connection->value(sprintf("SELECT value FROM meta WHERE key = '%s'", TableSync::DATA_MARK)) === '1';
		} catch (\Throwable) {
			return false;
		} finally {
			$connection->close();
		}
	}

	/**
	 * The collection's database, with the layout of its schema as it is now.
	 *
	 * The layout is checked on every call, so a schema that changed during
	 * the request gets a database that knows its new columns. The check is a
	 * lookup: TableLayoutFactory keeps the layouts it has built.
	 */
	public function for(string $collection): CollectionDatabase
	{
		$layout   = ($this->layoutFor)($collection);
		$database = $this->open[$collection] ?? null;

		if ($database instanceof CollectionDatabase) {
			if ($database->layout()->hash() === $layout->hash()) {
				// A collection folder deleted and made again (an import that
				// replaces a collection, a restore) leaves an open connection
				// holding the file that is gone: rows would go to it and never
				// reach the new one. Closing costs nothing when the file is
				// there, and the next statement reopens.
				if (!is_file($database->path())) {
					$database->close();
				}

				return $database;
			}
			$database->close();
		}

		return $this->open[$collection] = new CollectionDatabase(
			$this->path($collection),
			$layout,
			// What the collection says, not the mark: this is what writes it.
			($this->holdsData)($collection) ? Connection::SYNC_DATA : Connection::SYNC_COPY,
		);
	}

	/**
	 * The database file is there. Opening a database creates the file, so
	 * ask this first when a missing one means "never built".
	 */
	public function exists(string $collection): bool
	{
		return is_file($this->path($collection));
	}

	/**
	 * The ids in the collection's table, ordered, or null when there is no
	 * table to read them from.
	 *
	 * Reads only the id column on a connection of its own, so it needs no
	 * layout and never asks what format the collection has. That matters:
	 * counting a collection's objects is part of reading the collection, and
	 * both a layout and the format need the collection read first.
	 *
	 * @param bool $builtOnly leave out a table no build has finished for: its rows are a part of the collection, not all of it
	 *
	 * @return list<string>|null
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") one query either way; two methods would repeat it
	 */
	public function tableIds(string $collection, bool $builtOnly = true): ?array
	{
		if (!$this->exists($collection)) {
			return null;
		}

		$connection = new Connection($this->path($collection), static function (): void {
		});

		try {
			$hasTable = $connection->value(sprintf("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '%s'", TableSync::TABLE)) !== null;
			if (!$hasTable) {
				return null;
			}
			if ($builtOnly && $connection->value("SELECT value FROM meta WHERE key = 'built'") !== '1') {
				return null;
			}

			return array_map(
				static fn (array $row): string => (string)$row['id'],
				$connection->rows(sprintf('SELECT "id" FROM %s ORDER BY "id"', TableSync::TABLE)),
			);
		} finally {
			$connection->close();
		}
	}

	/** The absolute path of the collection's database file. */
	public function path(string $collection): string
	{
		return PathUtils::absolutePath($this->datadir, PathUtils::buildPath(collection: $collection, filename: self::FILE));
	}

	/**
	 * Close the collection's connection and drop the instance.
	 */
	public function forget(string $collection): void
	{
		if (isset($this->open[$collection])) {
			$this->open[$collection]->close();
			unset($this->open[$collection]);
		}
		unset($this->marked[$collection]);
	}

	/**
	 * Delete the collection's database, with its journal, WAL and
	 * shared-memory files. Only ever right for a copy of object files: the caller knows
	 * the collection is not a sqlite collection.
	 *
	 * @throws \RuntimeException for a database marked as holding its collection's objects
	 */
	public function destroy(string $collection): void
	{
		$this->forget($collection);

		// The last line of defence. Every caller asks holdsData() first.
		if ($this->marksData($collection)) {
			throw new \RuntimeException(sprintf("The database of '%s' holds the collection's objects and is never deleted as a copy.", $collection));
		}
		unset($this->marked[$collection]);

		// The journal files first: a journal left beside a new database is
		// read as that database's own.
		$path = $this->path($collection);
		foreach ([$path . '-journal', $path . '-wal', $path . '-shm', $path] as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}
	}

	/**
	 * Close every connection of every registry.
	 */
	public static function resetAll(): void
	{
		$live = [];

		foreach (self::$registries as $reference) {
			$registry = $reference->get();
			if (!$registry instanceof self) {
				continue;
			}

			foreach ($registry->open as $database) {
				$database->close();
			}
			$registry->open   = [];
			$registry->marked = [];
			$live[]         = $reference;
		}

		self::$registries = $live;
	}
}
