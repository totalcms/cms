<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Storage\Exception\CorruptedStorageFileException;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabase;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\Connection;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;
use TotalCMS\Domain\Storage\Sqlite\TableLayoutFactory;

/*
 * One collection's database: a table with a row per object and a column per
 * property. What a save gives it is exactly what a read returns.
 */

/**
 * The layout of TableLayoutTest's schema, built by hand so these tests need
 * no app.
 *
 * @param array<string,ColumnKind> $extra
 * @param list<string>|null        $indexed
 */
function thingsLayout(array $extra = [], ?array $indexed = null): TableLayout
{
	$columns = array_merge([
		'title'    => ColumnKind::Text,
		'draft'    => ColumnKind::Bool,
		'price'    => ColumnKind::Real,
		'tags'     => ColumnKind::Json,
		'image'    => ColumnKind::Json,
		'password' => ColumnKind::Text,
	], $extra);

	return new TableLayout($columns, ['id', 'title', 'draft', 'tags'], $indexed ?? ['title', 'draft'], ['password']);
}

/** @return list<string> the names of the SQL indexes on the objects table */
function sqlIndexes(string $path): array
{
	$pdo   = new PDO('sqlite:' . $path);
	$names = array_column($pdo->query('PRAGMA index_list(objects)')->fetchAll(PDO::FETCH_ASSOC), 'name');
	$names = array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'idx_')));
	sort($names);

	return $names;
}

beforeEach(function (): void {
	$this->dir = tcmsTestTempDir('sqlite');
	mkdir($this->dir, 0755, true);
	$this->path = $this->dir . '/' . CollectionDatabases::FILE;
	$this->db   = new CollectionDatabase($this->path, thingsLayout());
});

afterEach(function (): void {
	CollectionDatabases::resetAll();
	$this->db->close();
	exec('/bin/rm -rf ' . escapeshellarg($this->dir));
});

it('returns exactly the object it was given', function (array $object): void {
	$this->db->upsert($object);

	expect($this->db->get($object['id']))->toBe($object);
})->with([
	'text that looks like a number' => [['id' => 'a', 'title' => '007', 'draft' => false, 'price' => 2.0, 'tags' => [], 'image' => ['alt' => 'x'], 'password' => '$2y$04$abc']],
	'text that looks like JSON'     => [['id' => '42', 'title' => '[1]', 'draft' => true, 'price' => 0.0, 'tags' => ['a', 'b'], 'image' => [], 'password' => null]],
	'nulls and a non-ASCII id'      => [['id' => 'ünï', 'title' => '', 'draft' => null, 'price' => null, 'tags' => null, 'image' => null, 'password' => null]],
]);

it('keeps every digit of a float', function (): void {
	$this->db->upsert(['id' => 'a', 'price' => 0.1 + 0.2, 'image' => ['ratio' => 1 / 3]]);

	expect($this->db->get('a')['price'])->toBe(0.1 + 0.2);
	expect($this->db->get('a')['image'])->toBe(['ratio' => 1 / 3]);
});

it('has no object for an id it does not hold', function (): void {
	expect($this->db->get('nope'))->toBeNull()->and($this->db->exists('nope'))->toBeFalse();
});

it('replaces a row with the same id, and deletes one', function (): void {
	$this->db->upsert(['id' => 'a', 'title' => 'One']);
	$this->db->upsert(['id' => 'a', 'title' => 'Two']);

	expect($this->db->count())->toBe(1)->and($this->db->get('a')['title'])->toBe('Two')->and($this->db->exists('a'))->toBeTrue();

	$this->db->delete('a');

	expect($this->db->count())->toBe(0)->and($this->db->exists('a'))->toBeFalse();
});

it('lists its ids in order', function (): void {
	foreach (['b', 'a', 'c'] as $id) {
		$this->db->upsert(['id' => $id]);
	}

	expect($this->db->ids())->toBe(['a', 'b', 'c']);
});

it('lists only the listed columns, ordered by id', function (): void {
	$this->db->upsert(['id' => 'b', 'title' => 'B', 'draft' => true, 'price' => 1.5, 'tags' => ['x'], 'password' => 'hash']);
	$this->db->upsert(['id' => 'a', 'title' => 'A', 'draft' => false, 'price' => 2.5, 'tags' => [], 'password' => 'hash']);

	expect(iterator_to_array($this->db->listed(), false))->toBe([
		['id' => 'a', 'title' => 'A', 'draft' => false, 'tags' => []],
		['id' => 'b', 'title' => 'B', 'draft' => true, 'tags' => ['x']],
	]);
});

it('works when properties are named like SQL keywords', function (): void {
	$names  = ['order', 'group', 'index', 'default', 'values', 'select', 'a"b', 'two words'];
	$layout = new TableLayout(array_fill_keys($names, ColumnKind::Text), ['id', ...$names], $names);
	$db     = new CollectionDatabase($this->dir . '/keywords.sqlite', $layout);
	$object = ['id' => 'a'] + array_combine($names, $names);

	$db->upsert($object);

	expect($db->get('a'))->toBe($object);
	expect(iterator_to_array($db->listed(), false))->toBe([$object]);
	$db->close();
});

it('adds a column when the layout gains a property, without a rebuild', function (): void {
	$this->db->upsert(['id' => 'a', 'title' => 'A']);
	$this->db->beginRebuild();
	$this->db->addToRebuild(['id' => 'a', 'title' => 'A']);
	$this->db->finishRebuild();
	$this->db->close();

	$reopened = new CollectionDatabase($this->path, thingsLayout(['subtitle' => ColumnKind::Text]));

	expect($reopened->needsRebuild())->toBeFalse();
	expect($reopened->get('a'))->toHaveKey('subtitle')->and($reopened->get('a')['subtitle'])->toBeNull();

	$reopened->upsert(['id' => 'b', 'subtitle' => 'Sub']);
	expect($reopened->get('b')['subtitle'])->toBe('Sub');
	$reopened->close();
});

it('needs a rebuild when a column changes kind', function (): void {
	$this->db->beginRebuild();
	$this->db->finishRebuild();
	expect($this->db->needsRebuild())->toBeFalse();
	$this->db->close();

	$reopened = new CollectionDatabase($this->path, thingsLayout(['title' => ColumnKind::Json]));

	expect($reopened->needsRebuild())->toBeTrue();
	$reopened->close();
});

it('still reads a row whose column holds text of the old kind', function (): void {
	$this->db->upsert(['id' => 'a', 'title' => 'plain text']);
	$this->db->close();

	$reopened = new CollectionDatabase($this->path, thingsLayout(['title' => ColumnKind::Json]));

	expect($reopened->get('a')['title'])->toBe('plain text');
	$reopened->close();
});

it('keeps a column the layout no longer has, and ignores it', function (): void {
	$this->db->upsert(['id' => 'a', 'title' => 'A', 'price' => 3.0]);
	$this->db->close();

	$layout   = new TableLayout(['title' => ColumnKind::Text], ['id', 'title'], []);
	$reopened = new CollectionDatabase($this->path, $layout);

	expect($reopened->get('a'))->toBe(['id' => 'a', 'title' => 'A']);
	$reopened->close();
});

it('creates and drops SQL indexes to match the layout', function (): void {
	$this->db->count();
	expect(sqlIndexes($this->path))->toBe(['idx_draft', 'idx_title']);
	$this->db->close();

	$reopened = new CollectionDatabase($this->path, thingsLayout(indexed: ['price']));
	$reopened->count();

	expect(sqlIndexes($this->path))->toBe(['idx_price']);
	$reopened->close();
});

it('is not built until a rebuild has finished', function (): void {
	$this->db->upsert(['id' => 'a']);

	expect($this->db->isBuilt())->toBeFalse()->and($this->db->needsRebuild())->toBeTrue()->and($this->db->builtAt())->toBe(0);
});

it('throws CorruptedStorageFileException for a file that is not a database', function (): void {
	$this->db->close();
	file_put_contents($this->path, str_repeat('not a database ', 100));

	(new CollectionDatabase($this->path, thingsLayout()))->count();
})->throws(CorruptedStorageFileException::class, 'SQLite database');

it('hands out one database per collection, and closes them all on reset', function (): void {
	recursiveDelete(cmsDataDir());
	$container = bootstrap()->getContainer();
	$container->get(CollectionSaver::class)->saveCollection(['id' => 'things', 'schema' => 'blog']);
	$databases = $container->get(CollectionDatabases::class);

	$first = $databases->for('things');

	expect($databases->for('things'))->toBe($first);
	expect($databases->path('things'))->toBe(cmsDataDir() . 'things/' . CollectionDatabases::FILE);
	expect($databases->exists('things'))->toBeFalse();

	$first->upsert(['id' => 'a']);
	expect($databases->exists('things'))->toBeTrue();

	CollectionDatabases::resetAll();
	expect($databases->for('things'))->not->toBe($first);
	expect($databases->for('things')->exists('a'))->toBeTrue();

	$databases->destroy('things');
	expect($databases->exists('things'))->toBeFalse();
	expect(glob(cmsDataDir() . 'things/' . CollectionDatabases::FILE . '*'))->toBe([]);
});

it('opens a collection with the layout of its schema as it is now', function (): void {
	recursiveDelete(cmsDataDir());
	$container = bootstrap()->getContainer();
	$saver     = $container->get(CollectionSaver::class);
	$saver->saveCollection(['id' => 'things', 'schema' => 'blog']);
	$databases = $container->get(CollectionDatabases::class);
	$layouts   = $container->get(TableLayoutFactory::class);

	$blog = $layouts->forCollection('things')->hash();
	expect($databases->for('things')->layout()->hash())->toBe($blog);

	$saver->updateCollection('things', ['id' => 'things', 'schema' => 'feed']);

	expect($layouts->forCollection('things')->hash())->not->toBe($blog);
	expect($databases->for('things')->layout()->hash())->toBe($layouts->forCollection('things')->hash());
});

it('names the missing extension when PHP has no pdo_sqlite', function (): void {
	Connection::requireDriver(false);
})->throws(RuntimeException::class, 'pdo_sqlite');
