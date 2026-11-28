<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

use Pdo\Sqlite;
use TotalCMS\Domain\Storage\Exception\CorruptedStorageFileException;

/**
 * A lazy connection to one SQLite file, with the settings every collection
 * database uses.
 *
 * It opens on first use, binds values with their real types, keeps prepared
 * statements, and turns SQLite's "this is not a database" into
 * CorruptedStorageFileException, the type callers already handle for a
 * damaged JSON file.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") Five of them are one call each (dataVersion, checkpoint, releaseFreePages, createFunction, createCollation), named so that no caller holds SQL or the PDO object of its own.
 */
final class Connection
{
	/** Seconds a statement waits for another connection's write lock. */
	private const int BUSY_TIMEOUT = 5;

	/** For a copy of object files: a commit does not wait for the disk. A power cut may lose the last rows, and a copy is rebuilt. */
	public const string SYNC_COPY = 'NORMAL';

	/** For a table that is the data: every commit is on disk before the save returns. A paid order must survive a power cut. */
	public const string SYNC_DATA = 'FULL';

	/** SQLite result codes for a file that is damaged or is not a database. */
	private const array CORRUPT_CODES = [11, 26];

	private ?Sqlite $pdo = null;

	/** @var array<string,\PDOStatement> */
	private array $statements = [];

	/**
	 * @param \Closure(self): void $onOpen runs once, right after the file is opened
	 */
	public function __construct(
		public readonly string $path,
		private readonly \Closure $onOpen,
		private readonly string $synchronous = self::SYNC_COPY,
	) {
	}

	/**
	 * Prepare (once) and execute a statement.
	 *
	 * @param list<string|int|float|null> $values
	 */
	public function run(string $sql, array $values = []): \PDOStatement
	{
		$statement = $this->statements[$sql] ??= $this->prepare($sql);
		$this->execute($statement, $values);

		return $statement;
	}

	/**
	 * Every row of a query.
	 *
	 * @param list<string|int|float|null> $values
	 *
	 * @return list<array<string,mixed>>
	 */
	public function rows(string $sql, array $values = []): array
	{
		$statement = $this->run($sql, $values);
		$rows      = [];

		// Row by row, not fetchAll(): when a later page of the file cannot be
		// read, fetchAll() returns the rows before it and reports nothing. A
		// short answer given as a whole one is worse than an error: "no such
		// order", "no duplicate".
		try {
			while (is_array($row = $statement->fetch(\PDO::FETCH_ASSOC))) {
				$rows[] = $row;
			}
		} catch (\PDOException $exception) {
			throw $this->translated($exception);
		} finally {
			$statement->closeCursor();
		}

		return $rows;
	}

	/**
	 * The first column of the first row, or null when there is no row.
	 *
	 * @param list<string|int|float|null> $values
	 */
	public function value(string $sql, array $values = []): mixed
	{
		$statement = $this->run($sql, $values);
		$value     = $statement->fetchColumn();

		// A kept statement with rows left to read holds a read lock on its
		// table, and a later ALTER or DROP on this connection is refused.
		$statement->closeCursor();

		return $value === false ? null : $value;
	}

	/**
	 * Run a statement that takes no values and returns no rows. Not kept:
	 * this is for DDL and transaction control.
	 */
	public function exec(string $sql): void
	{
		try {
			$this->pdo()->exec($sql);
		} catch (\PDOException $exception) {
			throw $this->translated($exception);
		}
	}

	/**
	 * Run $work in one write transaction. IMMEDIATE takes the write lock up
	 * front, so two connections doing the same work do it one after the
	 * other, never interleaved.
	 *
	 * @template T
	 *
	 * @param \Closure(): T $work
	 *
	 * @return T
	 */
	public function transaction(\Closure $work): mixed
	{
		$this->exec('BEGIN IMMEDIATE');

		try {
			$result = $work();
			$this->exec('COMMIT');

			return $result;
		} catch (\Throwable $throwable) {
			try {
				$this->exec('ROLLBACK');
			} catch (\Throwable) {
				// The failure that matters is the one already in hand.
			}

			throw $throwable;
		}
	}

	/**
	 * Give the pages that hold nothing back to the disk. Nothing to do in a
	 * database made before the setting above, and never worth failing for.
	 */
	public function releaseFreePages(): void
	{
		try {
			$this->pdo()->exec('PRAGMA incremental_vacuum');
		} catch (\PDOException) {
			// The file stays as large as it was.
		}
	}

	/**
	 * A number that changes when another connection changes the database,
	 * and not when this one does. Two equal readings mean nobody else wrote
	 * in between.
	 */
	public function dataVersion(): int
	{
		return (int)$this->value('PRAGMA data_version');
	}

	/**
	 * Move everything committed so far from the write-ahead log into the
	 * database file, and wait for the disk. Before something that cannot be
	 * undone is done on the strength of those commits.
	 */
	public function checkpoint(): void
	{
		$this->rows('PRAGMA wal_checkpoint(TRUNCATE)');
	}

	/**
	 * A SQL function written in PHP, with any number of arguments. For the
	 * closure that opens the connection: a function lasts as long as the
	 * connection does.
	 */
	public function createFunction(string $name, \Closure $function): void
	{
		$this->pdo()->createFunction($name, $function);
	}

	/**
	 * An order for text, written in PHP.
	 *
	 * @param \Closure(string, string): int $compare
	 */
	public function createCollation(string $name, \Closure $compare): void
	{
		$this->pdo()->createCollation($name, $compare);
	}

	public function close(): void
	{
		$this->statements = [];
		$this->pdo        = null;
	}

	public static function quote(string $identifier): string
	{
		return '"' . str_replace('"', '""', $identifier) . '"';
	}

	/**
	 * @param bool|null $loaded null asks PHP whether pdo_sqlite is loaded
	 *
	 * @throws \RuntimeException naming the extension when it is missing
	 */
	public static function requireDriver(?bool $loaded = null): void
	{
		if ($loaded ?? extension_loaded('pdo_sqlite')) {
			return;
		}

		throw new \RuntimeException(sprintf(
			'Total CMS needs the pdo_sqlite PHP extension to read collections, and this PHP (%s) does not have it. A cron PHP is often a different build from the web PHP.',
			PHP_BINARY,
		));
	}

	private function pdo(): Sqlite
	{
		if ($this->pdo instanceof Sqlite) {
			return $this->pdo;
		}

		self::requireDriver();

		// Asked before the file is opened: opening creates it.
		clearstatcache(true, $this->path);
		$isNew = !is_file($this->path) || filesize($this->path) === 0;

		try {
			$pdo = new Sqlite('sqlite:' . $this->path, null, null, [
				\PDO::ATTR_TIMEOUT            => self::BUSY_TIMEOUT,
				\PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
				\PDO::ATTR_STRINGIFY_FETCHES  => false,
				\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
			]);

			// So the pages a rebuild frees (it fills a second table, then drops
			// the first) can be given back to the disk afterwards. Only a
			// database with no table yet takes the setting, so it comes first,
			// and an existing database is not asked: it would have to wait for
			// a lock to be told no.
			if ($isNew) {
				$pdo->exec('PRAGMA auto_vacuum = INCREMENTAL');
			}

			// WAL lets a reader go on reading while a rebuild writes. A mount
			// that cannot do WAL answers with the journal mode it kept, and
			// the rollback journal is correct too, only slower.
			$mode = $pdo->query('PRAGMA journal_mode = WAL');
			if ($mode !== false) {
				$mode->fetchAll();
			}

			$pdo->exec('PRAGMA synchronous = ' . ($this->synchronous === self::SYNC_DATA ? self::SYNC_DATA : self::SYNC_COPY));
		} catch (\PDOException $exception) {
			throw $this->translated($exception);
		}

		$this->pdo = $pdo;

		try {
			($this->onOpen)($this);
		} catch (\Throwable $throwable) {
			$this->close();

			throw $throwable;
		}

		return $pdo;
	}

	private function prepare(string $sql): \PDOStatement
	{
		try {
			return $this->pdo()->prepare($sql);
		} catch (\PDOException $exception) {
			throw $this->translated($exception);
		}
	}

	/**
	 * @param list<string|int|float|null> $values
	 */
	private function execute(\PDOStatement $statement, array $values): void
	{
		try {
			foreach ($values as $position => $value) {
				$this->bind($statement, $position + 1, $value);
			}
			$statement->execute();
		} catch (\PDOException $exception) {
			throw $this->translated($exception);
		}
	}

	/**
	 * PDO binds everything as text unless told otherwise, and turns a float
	 * into text with PHP's display precision, which drops digits. A float is
	 * bound as its exact text instead, and the column's affinity makes it a
	 * number again.
	 */
	private function bind(\PDOStatement $statement, int $position, string|int|float|null $value): void
	{
		if (is_float($value)) {
			$value = is_finite($value) ? (string)json_encode($value, JSON_PRESERVE_ZERO_FRACTION) : null;
		}

		match (true) {
			$value === null => $statement->bindValue($position, null, \PDO::PARAM_NULL),
			is_int($value)  => $statement->bindValue($position, $value, \PDO::PARAM_INT),
			default         => $statement->bindValue($position, $value, \PDO::PARAM_STR),
		};
	}

	/**
	 * SQLite's "damaged" and "not a database" as the exception callers
	 * already handle for a damaged JSON file. By result code only: an error
	 * about a property that happens to be named `malformed` is not damage,
	 * and the answer to damage is to delete the file.
	 *
	 * The connection is left open. Closing it here, inside a transaction,
	 * made the rollback reopen the file and wait out the busy timeout on the
	 * handle that was just dropped.
	 */
	private function translated(\PDOException $exception): \Throwable
	{
		if (in_array($exception->errorInfo[1] ?? null, self::CORRUPT_CODES, true)) {
			return CorruptedStorageFileException::database($this->path, $exception);
		}

		return $exception;
	}
}
