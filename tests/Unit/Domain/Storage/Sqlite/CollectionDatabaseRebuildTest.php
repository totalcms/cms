<?php

declare(strict_types=1);

use TotalCMS\Domain\Storage\Sqlite\CollectionDatabase;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/*
 * A rebuild fills a second table in the same database and swaps the two in
 * one transaction. Readers see the old rows until the swap, then the new
 * ones, and a database file is never replaced.
 */

/**
 * @param array<string,ColumnKind> $columns
 * @param list<string>             $indexed
 */
function rebuildLayout(array $columns = ['title' => ColumnKind::Text, 'tags' => ColumnKind::Text], array $indexed = ['title']): TableLayout
{
	return new TableLayout($columns, ['id', ...array_keys($columns)], $indexed);
}

/** @return list<string> */
function rebuildTables(string $path): array
{
	$pdo   = new PDO('sqlite:' . $path);
	$names = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);

	return array_values($names);
}

/** @return list<string> */
function rebuildColumns(string $path): array
{
	$pdo = new PDO('sqlite:' . $path);

	return array_column($pdo->query('PRAGMA table_info(objects)')->fetchAll(PDO::FETCH_ASSOC), 'name');
}

/** @return list<string> */
function rebuildIndexes(string $path): array
{
	$pdo   = new PDO('sqlite:' . $path);
	$names = array_column($pdo->query('PRAGMA index_list(objects)')->fetchAll(PDO::FETCH_ASSOC), 'name');
	$names = array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'idx_')));
	sort($names);

	return $names;
}

beforeEach(function (): void {
	$this->dir = tcmsTestTempDir('sqlite-rebuild');
	mkdir($this->dir, 0755, true);
	$this->path = $this->dir . '/' . CollectionDatabases::FILE;
	$this->db   = new CollectionDatabase($this->path, rebuildLayout());
});

afterEach(function (): void {
	$this->db->close();
	exec('/bin/rm -rf ' . escapeshellarg($this->dir));
});

it('shows the old rows until the rebuild finishes, then the new ones', function (): void {
	$this->db->upsert(['id' => 'old', 'title' => 'Old']);
	$this->db->beginRebuild();
	$this->db->addToRebuild(['id' => 'new', 'title' => 'New']);

	expect($this->db->ids())->toBe(['old']);
	expect($this->db->finishRebuild())->toBe(1);
	expect($this->db->ids())->toBe(['new'])->and($this->db->get('new')['title'])->toBe('New');
});

it('is built, and says when, after a rebuild', function (): void {
	expect($this->db->isBuilt())->toBeFalse()->and($this->db->needsRebuild())->toBeTrue();

	$before = time();
	$this->db->beginRebuild();
	$this->db->finishRebuild();

	expect($this->db->isBuilt())->toBeTrue()->and($this->db->needsRebuild())->toBeFalse();
	expect($this->db->builtAt())->toBeGreaterThanOrEqual($before);
});

it('stays built for a connection opened afterwards', function (): void {
	$this->db->beginRebuild();
	$this->db->finishRebuild();
	$this->db->close();

	$reopened = new CollectionDatabase($this->path, rebuildLayout());

	expect($reopened->isBuilt())->toBeTrue()->and($reopened->needsRebuild())->toBeFalse();
	$reopened->close();
});

it('drops a table left by a rebuild that never finished', function (): void {
	$this->db->beginRebuild();
	$this->db->addToRebuild(['id' => 'stale', 'title' => 'Stale']);
	$this->db->close();

	$reopened = new CollectionDatabase($this->path, rebuildLayout());
	$reopened->beginRebuild();
	$reopened->addToRebuild(['id' => 'fresh', 'title' => 'Fresh']);

	expect($reopened->finishRebuild())->toBe(1);
	expect($reopened->ids())->toBe(['fresh']);
	expect(rebuildTables($this->path))->toBe(['columns', 'meta', 'objects']);
	$reopened->close();
});

it('leaves out a row removed during the rebuild', function (): void {
	$this->db->beginRebuild();
	$this->db->addToRebuild(['id' => 'a', 'title' => 'A']);
	$this->db->addToRebuild(['id' => 'b', 'title' => 'B']);
	$this->db->removeFromRebuild('a');

	expect($this->db->finishRebuild())->toBe(1);
	expect($this->db->ids())->toBe(['b']);
});

it('keeps the last row added for an id', function (): void {
	$this->db->beginRebuild();
	$this->db->addToRebuild(['id' => 'a', 'title' => 'First']);
	$this->db->addToRebuild(['id' => 'a', 'title' => 'Second']);

	expect($this->db->finishRebuild())->toBe(1);
	expect($this->db->get('a')['title'])->toBe('Second');
});

it('holds every row of a rebuild larger than one batch', function (): void {
	$this->db->beginRebuild();
	for ($i = 0; $i < 1203; $i++) {
		$this->db->addToRebuild(['id' => sprintf('o%04d', $i), 'title' => 'T' . $i]);
	}

	expect($this->db->finishRebuild())->toBe(1203);
	expect($this->db->count())->toBe(1203)->and($this->db->get('o1202')['title'])->toBe('T1202');
});

it('rebuilds into the new layout when a column changed kind, dropping columns the layout no longer has', function (): void {
	$this->db->upsert(['id' => 'a', 'title' => 'A', 'tags' => 'one']);
	$this->db->beginRebuild();
	$this->db->addToRebuild(['id' => 'a', 'title' => 'A', 'tags' => 'one']);
	$this->db->finishRebuild();
	$this->db->close();

	// `tags` becomes a list, `title` leaves the schema, `body` joins it.
	$changed = new CollectionDatabase($this->path, rebuildLayout(['tags' => ColumnKind::Json, 'body' => ColumnKind::Text], []));

	expect($changed->needsRebuild())->toBeTrue();

	$changed->beginRebuild();
	$changed->addToRebuild(['id' => 'a', 'tags' => ['one'], 'body' => 'B']);
	$changed->finishRebuild();

	expect($changed->needsRebuild())->toBeFalse();
	expect($changed->get('a'))->toBe(['id' => 'a', 'tags' => ['one'], 'body' => 'B']);
	expect(rebuildColumns($this->path))->toBe(['id', 'tags', 'body']);
	$changed->close();

	// And a later connection agrees: nothing left to rebuild.
	$reopened = new CollectionDatabase($this->path, rebuildLayout(['tags' => ColumnKind::Json, 'body' => ColumnKind::Text], []));
	expect($reopened->needsRebuild())->toBeFalse();
	$reopened->close();
});

it('has the SQL indexes of the layout after the swap', function (): void {
	$this->db->beginRebuild();
	$this->db->finishRebuild();
	expect(rebuildIndexes($this->path))->toBe(['idx_title']);
	$this->db->close();

	$changed = new CollectionDatabase($this->path, rebuildLayout(indexed: ['tags', 'title']));
	$changed->beginRebuild();
	$changed->finishRebuild();

	expect(rebuildIndexes($this->path))->toBe(['idx_tags', 'idx_title']);
	$changed->close();
});

it('keeps a second connection reading the old rows while the rebuild fills', function (): void {
	$this->db->upsert(['id' => 'old', 'title' => 'Old']);
	$reader = new CollectionDatabase($this->path, rebuildLayout());

	$this->db->beginRebuild();
	for ($i = 0; $i < 600; $i++) {
		$this->db->addToRebuild(['id' => 'n' . $i, 'title' => 'New']);
	}

	expect($reader->ids())->toBe(['old'])->and($reader->get('old')['title'])->toBe('Old');

	$this->db->finishRebuild();

	expect($reader->count())->toBe(600)->and($reader->exists('old'))->toBeFalse();
	$reader->close();
});

it('lets a row be written to the live table while a rebuild fills', function (): void {
	$this->db->beginRebuild();
	$this->db->addToRebuild(['id' => 'a', 'title' => 'A']);
	$this->db->upsert(['id' => 'live', 'title' => 'Live']);

	expect($this->db->exists('live'))->toBeTrue();

	$this->db->finishRebuild();

	// The live table was replaced: whoever rebuilds adds what changed meanwhile.
	expect($this->db->ids())->toBe(['a']);
});

it('refuses to add to or finish a rebuild that was not begun', function (): void {
	$this->db->finishRebuild();
})->throws(LogicException::class);
