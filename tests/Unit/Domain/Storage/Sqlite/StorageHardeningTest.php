<?php

declare(strict_types=1);

use TotalCMS\Domain\Storage\Exception\CorruptedStorageFileException;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabase;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/*
 * What the table must do when things are not as they should be: a database
 * damaged part-way through, a rebuild that fails or is overtaken, a process
 * whose schema is older than the table, an object with no id. In every case:
 * an error or a rebuild, never a short or wrong answer given as if it were
 * right.
 */

/**
 * @param array<string,ColumnKind> $columns
 * @param list<string>             $indexed
 * @param array<string,mixed>      $empty
 */
function hardLayout(array $columns = ['title' => ColumnKind::Text, 'body' => ColumnKind::Text], array $indexed = ['title'], array $secret = [], array $empty = []): TableLayout
{
	return new TableLayout($columns, ['id', ...array_diff(array_keys($columns), $secret)], $indexed, $secret, $empty);
}

/** Write garbage over the middle of a database file. */
function damageMiddle(string $path): void
{
	$pdo = new PDO('sqlite:' . $path);
	$pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
	$pdo = null;
	clearstatcache();

	$handle = fopen($path, 'r+');
	fseek($handle, (int)(filesize($path) / 2));
	fwrite($handle, random_bytes(4096));
	fclose($handle);
}

beforeEach(function (): void {
	$this->dir = tcmsTestTempDir('sqlite-hard');
	mkdir($this->dir, 0755, true);
	$this->path = $this->dir . '/' . CollectionDatabases::FILE;
	$this->db   = new CollectionDatabase($this->path, hardLayout());
});

afterEach(function (): void {
	$this->db->close();
	exec('/bin/rm -rf ' . escapeshellarg($this->dir));
});

describe('a database damaged part-way through', function (): void {
	beforeEach(function (): void {
		$this->db->beginRebuild();
		for ($i = 0; $i < 3000; $i++) {
			$this->db->addToRebuild(['id' => sprintf('o%05d', $i), 'title' => "T{$i}", 'body' => str_repeat('lorem ipsum ', 20)]);
		}
		$this->db->finishRebuild();
		$this->db->close();
		damageMiddle($this->path);
		$this->db = new CollectionDatabase($this->path, hardLayout());
	});

	it('is reported by a lookup, never answered with the rows before the damage', function (): void {
		$this->db->find(RowQuery::all());
	})->throws(CorruptedStorageFileException::class);

	it('is reported by a listing', function (): void {
		$this->db->listed();
	})->throws(CorruptedStorageFileException::class);

	it('gives the whole id list or an error, never a short one', function (): void {
		// The ids are read from the primary key's own index, which the damage
		// may have missed. Then the answer is complete, and that is fine.
		try {
			$ids = $this->db->ids();
		} catch (CorruptedStorageFileException) {
			$ids = null;
		}

		expect($ids === null || count($ids) === 3000)->toBeTrue();
	});
});

it('does not call an ordinary SQL error damage because of a word in its text', function (): void {
	// A stale connection whose layout has a property named `malformed`, on a
	// table that has no such column: a schema mismatch, not a damaged file.
	$this->db->upsert(['id' => 'a', 'title' => 'T']);
	$this->db->close();

	$pdo = new PDO('sqlite:' . $this->path);
	$pdo->exec("UPDATE meta SET value = '" . hardLayout(['title' => ColumnKind::Text, 'body' => ColumnKind::Text, 'malformed' => ColumnKind::Text])->hash() . "' WHERE key = 'layout'");
	$pdo = null;

	$stale = new CollectionDatabase($this->path, hardLayout(['title' => ColumnKind::Text, 'body' => ColumnKind::Text, 'malformed' => ColumnKind::Text]));

	// The column is put back and the write goes through; nothing is "corrupt".
	$stale->upsert(['id' => 'b', 'title' => 'B', 'malformed' => 'x']);
	expect($stale->get('b')['malformed'])->toBe('x');
	$stale->close();
});

it('never reads a missing column as its own name', function (): void {
	// Connection A knows `legacy`. Another process rebuilds without it.
	$withLegacy = hardLayout(['title' => ColumnKind::Text, 'legacy' => ColumnKind::Text]);
	$without    = hardLayout(['title' => ColumnKind::Text]);

	$a = new CollectionDatabase($this->path, $withLegacy);
	$a->upsert(['id' => 'x', 'title' => 'T', 'legacy' => 'kept']);

	$b = new CollectionDatabase($this->path, $without);
	$b->beginRebuild();
	$b->addToRebuild(['id' => 'x', 'title' => 'T']);
	$b->finishRebuild();
	$b->close();

	// SQLite reads a quoted name that matches no column as a string, so A
	// used to get back "legacy" => "legacy". Now the column is added again
	// and holds nothing.
	expect($a->get('x'))->toBe(['id' => 'x', 'title' => 'T', 'legacy' => null]);
	expect($a->find(RowQuery::all()->where('legacy', 'legacy'))->total)->toBe(0);

	$a->upsert(['id' => 'y', 'title' => 'Y', 'legacy' => 'new']);
	expect($a->get('y')['legacy'])->toBe('new');
	$a->close();
});

it('refuses an object with no id', function (array $object): void {
	$this->db->upsert($object);
})->with([
	'no id key'   => [['title' => 'T']],
	'an empty id' => [['id' => '', 'title' => 'T']],
	'a null id'   => [['id' => null, 'title' => 'T']],
])->throws(InvalidArgumentException::class, 'id');

it('refuses to rebuild an object with no id', function (): void {
	$this->db->beginRebuild();
	$this->db->addToRebuild(['title' => 'T']);
})->throws(InvalidArgumentException::class, 'id');

describe('a rebuild that goes wrong', function (): void {
	it('stores text that is not valid UTF-8 in a JSON column instead of failing the save', function (): void {
		$db = new CollectionDatabase($this->dir . '/json.sqlite', hardLayout(['tags' => ColumnKind::Json], []));

		$db->upsert(['id' => 'a', 'tags' => ["caf\xE9"]]);

		expect($db->get('a')['tags'])->toBe(["caf\u{FFFD}"]);
		$db->close();
	});

	it('refuses a bad object when it is added, not five hundred objects later', function (): void {
		$this->db->beginRebuild();
		$this->db->addToRebuild(['id' => 'good', 'title' => 'G']);

		expect(fn () => $this->db->addToRebuild(['id' => '', 'title' => 'bad']))->toThrow(InvalidArgumentException::class);

		// The good one is still there, and the rebuild can finish.
		expect($this->db->finishRebuild())->toBe(1);
		expect($this->db->ids())->toBe(['good']);
	});

	it('keeps a batch whose write failed, so finishing again loses nothing', function (): void {
		$this->db->beginRebuild();
		for ($i = 0; $i < 10; $i++) {
			$this->db->addToRebuild(['id' => "o{$i}", 'title' => 'T']);
		}

		// Another connection holds the write lock: the batch cannot be written.
		$blocker = new PDO('sqlite:' . $this->path);
		$blocker->exec('BEGIN IMMEDIATE');
		$failed = false;
		try {
			$this->db->finishRebuild();
		} catch (PDOException) {
			$failed = true;
		}
		$blocker->exec('ROLLBACK');
		$blocker = null;

		expect($failed)->toBeTrue();
		expect($this->db->isBuilt())->toBeFalse();
		expect($this->db->finishRebuild())->toBe(10);
		expect($this->db->count())->toBe(10);
	})->skip(fn (): bool => getenv('TCMS_SKIP_SLOW') === '1', 'waits out the 5 s busy timeout');

	it('abandons a rebuild that another rebuild has overtaken, and never swaps in a partial table', function (): void {
		$a = $this->db;
		$b = new CollectionDatabase($this->path, hardLayout());

		$a->beginRebuild();
		for ($i = 0; $i < 600; $i++) {
			$a->addToRebuild(['id' => sprintf('a%04d', $i), 'title' => 'A']);
		}

		$b->beginRebuild();
		$b->addToRebuild(['id' => 'b1', 'title' => 'B']);

		expect(fn () => $a->finishRebuild())->toThrow(RuntimeException::class, 'another rebuild');
		expect($a->isBuilt())->toBeFalse();

		expect($b->finishRebuild())->toBe(1);
		expect($b->ids())->toBe(['b1']);
		$b->close();
	});

	it('writes a batch early when its objects are large', function (): void {
		$this->db->beginRebuild();
		// Three 4 MB bodies: far fewer than 500 objects, but more than a batch
		// may hold in memory.
		for ($i = 0; $i < 3; $i++) {
			$this->db->addToRebuild(['id' => "big{$i}", 'title' => 'T', 'body' => str_repeat('x', 4 * 1024 * 1024)]);
		}

		$pdo = new PDO('sqlite:' . $this->path);
		expect((int)$pdo->query('SELECT COUNT(*) FROM objects_new')->fetchColumn())->toBeGreaterThanOrEqual(2);
		$pdo = null;

		expect($this->db->finishRebuild())->toBe(3);
	});
});

describe('a schema change', function (): void {
	beforeEach(function (): void {
		$this->db->beginRebuild();
		$this->db->addToRebuild(['id' => 'a', 'title' => 'A', 'body' => 'B']);
		$this->db->finishRebuild();
		$this->db->close();
	});

	it('gives existing rows the empty value of a new property, as reading the object does', function (): void {
		$layout = hardLayout(
			['title' => ColumnKind::Text, 'body' => ColumnKind::Text, 'featured' => ColumnKind::Bool, 'tags' => ColumnKind::Json, 'note' => ColumnKind::Text, 'rank' => ColumnKind::Real],
			['title'],
			[],
			['featured' => false, 'tags' => [], 'note' => '', 'rank' => null],
		);
		$db = new CollectionDatabase($this->path, $layout);

		expect($db->needsRebuild())->toBeFalse();
		expect($db->get('a'))->toBe(['id' => 'a', 'title' => 'A', 'body' => 'B', 'featured' => false, 'tags' => [], 'note' => '', 'rank' => null]);
		expect($db->find(RowQuery::all()->where('featured', false))->total)->toBe(1);
		$db->close();
	});

	it('needs a rebuild for every connection once a column changed kind, and says so after a reopen', function (): void {
		$changed = hardLayout(['title' => ColumnKind::Json, 'body' => ColumnKind::Text], []);

		$first = new CollectionDatabase($this->path, $changed);
		expect($first->needsRebuild())->toBeTrue();
		$first->close();

		$second = new CollectionDatabase($this->path, $changed);
		expect($second->needsRebuild())->toBeTrue();
		$second->close();

		// A connection with the old layout sees it too: the state is in the
		// database, not in one process's memory.
		$old = new CollectionDatabase($this->path, hardLayout());
		expect($old->isBuilt())->toBeFalse();
		$old->close();
	});

	it('does not take the write lock to read once a kind change has been noted', function (): void {
		$changed = hardLayout(['title' => ColumnKind::Json, 'body' => ColumnKind::Text], []);
		$first   = new CollectionDatabase($this->path, $changed);
		$first->needsRebuild();
		$first->close();

		$writer = new PDO('sqlite:' . $this->path);
		$writer->exec('BEGIN IMMEDIATE');

		$started = microtime(true);
		$reader  = new CollectionDatabase($this->path, $changed);
		expect($reader->get('a')['body'])->toBe('B');
		expect(microtime(true) - $started)->toBeLessThan(1.0);

		$writer->exec('ROLLBACK');
		$writer = null;
		$reader->close();
	});

	it('needs a rebuild when a property is renamed by case only', function (): void {
		$db = new CollectionDatabase($this->path, hardLayout(['Title' => ColumnKind::Text, 'body' => ColumnKind::Text], []));

		expect($db->needsRebuild())->toBeTrue();
		$db->close();
	});

	it('needs a rebuild when the way rows are stored changes version', function (): void {
		$pdo = new PDO('sqlite:' . $this->path);
		$pdo->exec("UPDATE meta SET value = 'older' WHERE key = 'layout'");
		$pdo->exec("INSERT OR REPLACE INTO meta (key, value) VALUES ('version', '0')");
		$pdo = null;

		$db = new CollectionDatabase($this->path, hardLayout());

		expect($db->needsRebuild())->toBeTrue();
		$db->close();
	});
});

it('gives a layout another hash when a property becomes a password', function (): void {
	$plain  = hardLayout(['title' => ColumnKind::Text, 'pin' => ColumnKind::Text], []);
	$secret = new TableLayout($plain->columns, $plain->listed, [], ['pin']);

	expect($secret->hash())->not->toBe($plain->hash());
});

it('removes the journal, the WAL and the shared-memory file with a destroyed database', function (): void {
	$databases = new CollectionDatabases($this->dir, fn (): TableLayout => hardLayout(), fn (): bool => false);
	mkdir($this->dir . '/things');
	$path = $databases->path('things');
	$databases->for('things')->upsert(['id' => 'a']);
	touch($path . '-journal');

	$databases->destroy('things');

	expect(glob($path . '*'))->toBe([]);
});

describe('a lookup', function (): void {
	beforeEach(function (): void {
		$this->db->close();
		$this->db = new CollectionDatabase($this->dir . '/lookup.sqlite', hardLayout(['title' => ColumnKind::Text, 'total' => ColumnKind::Real], []));
		$this->db->upsert(['id' => 'a', 'title' => 'A', 'total' => 10.0]);
		$this->db->upsert(['id' => 'b', 'title' => null, 'total' => 100.0]);
		$this->db->upsert(['id' => 'c', 'title' => 'C', 'total' => null]);
	});

	it('refuses a prefix on a column that is not text', function (): void {
		$this->db->find(RowQuery::all()->where('total', '1', 'prefix'));
	})->throws(InvalidArgumentException::class);

	it('matches a missing value when null is one of a list', function (): void {
		expect(array_column($this->db->find(RowQuery::all()->where('title', ['A', null], 'in'))->rows, 'id'))->toBe(['a', 'b']);
		expect(array_column($this->db->find(RowQuery::all()->where('title', [null], 'in'))->rows, 'id'))->toBe(['b']);
	});
});

describe('how the table is laid out on disk', function (): void {
	it('stores the listed columns first, so a listing never reads through a long body to reach them', function (): void {
		// `updated` is listed and comes after `body` in the schema. SQLite reads
		// a row's columns in order, and a long body spills onto pages of its own.
		$layout = new TableLayout(
			['title' => ColumnKind::Text, 'body' => ColumnKind::Text, 'gallery' => ColumnKind::Json, 'updated' => ColumnKind::Text],
			['id', 'title', 'updated'],
			[],
		);
		$db = new CollectionDatabase($this->dir . '/order.sqlite', $layout);
		$db->upsert(['id' => 'a', 'title' => 'T', 'body' => 'B', 'gallery' => [1], 'updated' => 'U']);

		$physical = fn (): array => array_column((new PDO('sqlite:' . $this->dir . '/order.sqlite'))->query('PRAGMA table_info(objects)')->fetchAll(PDO::FETCH_ASSOC), 'name');
		expect($physical())->toBe(['id', 'title', 'updated', 'body', 'gallery']);

		// The object still comes back in the schema's order, and a rebuild
		// keeps the listed columns first.
		expect($db->get('a'))->toBe(['id' => 'a', 'title' => 'T', 'body' => 'B', 'gallery' => [1], 'updated' => 'U']);
		$db->beginRebuild();
		$db->addToRebuild(['id' => 'a', 'title' => 'T', 'body' => 'B', 'gallery' => [1], 'updated' => 'U']);
		$db->finishRebuild();
		expect($physical())->toBe(['id', 'title', 'updated', 'body', 'gallery']);
		$db->close();
	});

	it('lists rows by id, byte by byte, whatever order they were written in', function (): void {
		foreach (['b', 'a', 'B', 'a-2', 'a10', 'a2', '10', '9'] as $id) {
			$this->db->upsert(['id' => $id, 'title' => $id, 'body' => '']);
		}
		$this->db->upsert(['id' => 'a', 'title' => 'again', 'body' => '']);

		expect(array_column($this->db->listed(), 'id'))->toBe(['10', '9', 'B', 'a', 'a-2', 'a10', 'a2', 'b']);
		expect(array_column($this->db->listed(), 'id'))->toBe($this->db->ids());
	});

	it('gives back the space of the table a rebuild replaced', function (): void {
		$fill = function (): void {
			$this->db->beginRebuild();
			for ($i = 0; $i < 400; $i++) {
				$this->db->addToRebuild(['id' => "o{$i}", 'title' => 'T', 'body' => str_repeat('lorem ipsum ', 400)]);
			}
			$this->db->finishRebuild();
		};
		$fill();
		$this->db->close();
		clearstatcache();
		$once = filesize($this->path);

		$fill();
		$fill();
		$this->db->close();
		$pdo  = new PDO('sqlite:' . $this->path);
		$pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
		$free = (int)$pdo->query('PRAGMA freelist_count')->fetchColumn();
		$all  = (int)$pdo->query('PRAGMA page_count')->fetchColumn();
		$pdo  = null;
		clearstatcache();

		// Without it the file keeps a second table's worth of empty pages.
		expect($free)->toBeLessThan((int)($all * 0.1));
		expect(filesize($this->path))->toBeLessThan((int)($once * 1.3));
	});
});

it('knows when another connection has changed the database, and not when it changed it itself', function (): void {
	$this->db->upsert(['id' => 'a', 'title' => 'A', 'body' => '']);
	$version = $this->db->connection()->dataVersion();

	$this->db->upsert(['id' => 'b', 'title' => 'B', 'body' => '']);
	expect($this->db->connection()->dataVersion())->toBe($version);

	$other = new CollectionDatabase($this->path, $this->db->layout());
	$other->upsert(['id' => 'c', 'title' => 'C', 'body' => '']);
	$other->close();
	expect($this->db->connection()->dataVersion())->not->toBe($version);
});
