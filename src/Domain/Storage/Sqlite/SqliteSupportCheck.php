<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

use Pdo\Sqlite;

/**
 * Whether the data folder can hold a SQLite database.
 *
 * Asked before a collection may keep its objects in one. A collection of
 * files can always be rebuilt from its files; a sqlite collection has only
 * its database, so a folder that cannot hold one safely (a mount that
 * refuses SQLite's files, a folder PHP cannot write to) must be found out
 * before the first record goes in, not after.
 *
 * It creates a small database, writes a row, closes, reopens, reads the row
 * back and runs SQLite's own integrity check, then removes its files.
 *
 * It does not test locking between processes. Every row write already
 * happens under Total CMS's own file lock, so two writers never depend on
 * SQLite's locks, which is the part a network mount gets wrong.
 */
final readonly class SqliteSupportCheck
{
	public function __construct(private string $datadir)
	{
	}

	/**
	 * Null when a database can be created, written, reopened and passes the
	 * integrity check; otherwise the reason, for the person to read.
	 */
	public function failure(): ?string
	{
		if (!extension_loaded('pdo_sqlite')) {
			return 'A database could not be created: this PHP does not have the pdo_sqlite extension.';
		}

		$folder = rtrim($this->datadir, '/\\');
		if ($folder === '' || !is_dir($folder) || !is_writable($folder)) {
			return 'A database could not be created: the data folder is missing or cannot be written to.';
		}

		$path = $folder . '/.sqlite-check-' . bin2hex(random_bytes(6));

		try {
			return $this->roundTrip($path);
		} catch (\Throwable $throwable) {
			return 'A database could not be created in the data folder: ' . $throwable->getMessage();
		} finally {
			foreach (['-journal', '-wal', '-shm', ''] as $suffix) {
				if (is_file($path . $suffix)) {
					@unlink($path . $suffix);
				}
			}
		}
	}

	private function roundTrip(string $path): ?string
	{
		$token = bin2hex(random_bytes(8));

		$pdo = $this->open($path);
		$pdo->exec('CREATE TABLE probe ("id" TEXT PRIMARY KEY NOT NULL, "value" TEXT)');
		$pdo->prepare('INSERT INTO probe ("id", "value") VALUES (?, ?)')->execute(['check', $token]);
		$pdo = null;

		// A second connection: what was written must be there for the next
		// request, not only for the one that wrote it.
		$pdo  = $this->open($path);
		$read = $pdo->query('SELECT "value" FROM probe WHERE "id" = \'check\'');
		if ($read === false || $read->fetchColumn() !== $token) {
			return 'A database could not be read back after it was written in the data folder.';
		}

		$check  = $pdo->query('PRAGMA integrity_check');
		$result = $check === false ? null : $check->fetchColumn();
		$pdo    = null;

		return $result === 'ok' ? null : 'A database written in the data folder did not pass SQLite\'s integrity check.';
	}

	private function open(string $path): Sqlite
	{
		$pdo = new Sqlite('sqlite:' . $path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 5]);

		// The same settings a sqlite collection runs with.
		$mode = $pdo->query('PRAGMA journal_mode = WAL');
		if ($mode !== false) {
			$mode->fetchAll();
		}
		$pdo->exec('PRAGMA synchronous = ' . Connection::SYNC_DATA);

		return $pdo;
	}
}
