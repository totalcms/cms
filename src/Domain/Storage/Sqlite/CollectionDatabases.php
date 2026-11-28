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

	public function __construct(
		private readonly string $datadir,
		private readonly TableLayoutFactory $layouts,
	) {
		self::$registries[] = \WeakReference::create($this);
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
		$layout   = $this->layouts->forCollection($collection);
		$database = $this->open[$collection] ?? null;

		if ($database instanceof CollectionDatabase) {
			if ($database->layout()->hash() === $layout->hash()) {
				return $database;
			}
			$database->close();
		}

		return $this->open[$collection] = new CollectionDatabase($this->path($collection), $layout);
	}

	/**
	 * The database file is there. Opening a database creates the file, so
	 * ask this first when a missing one means "never built".
	 */
	public function exists(string $collection): bool
	{
		return is_file($this->path($collection));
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
	}

	/**
	 * Delete the collection's database, with its WAL and shared-memory
	 * files. Only ever right for a copy of object files: the caller knows
	 * the collection is not a sqlite collection.
	 */
	public function destroy(string $collection): void
	{
		$this->forget($collection);

		$path = $this->path($collection);
		foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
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
			$registry->open = [];
			$live[]         = $reference;
		}

		self::$registries = $live;
	}
}
