<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Storage\Exception\CorruptedStorageFileException;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;

/*
 * The index is the collection's table. fetchIndex() returns the listed
 * properties of every row, a save's row shows at once, and a table that is
 * missing or damaged is rebuilt from the object files, never an error.
 */

/** @param list<array<string,mixed>> $objects */
function buildRepoTable(IndexRepository $index, array $objects): void
{
	$database = $index->database('repothings');
	$database->beginRebuild();
	foreach ($objects as $object) {
		$database->addToRebuild($object);
	}
	$database->finishRebuild();
	$index->forgetIndex('repothings');
}

function writeRepoThing(string $id, string $name): void
{
	file_put_contents(collectionPath('repothings') . "{$id}.json", (string)json_encode(['id' => $id, 'name' => $name, 'secret' => 's']));
}

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	$container = bootstrap()->getContainer();

	$container->get(SchemaSaver::class)->saveSchema([
		'id'         => 'repothing',
		'type'       => 'object',
		'properties' => [
			'id'     => ['type' => 'string', 'field' => 'id'],
			'name'   => ['type' => 'string', 'field' => 'text'],
			'secret' => ['type' => 'string', 'field' => 'text'],
		],
		'index' => ['id', 'name'],
	]);
	$container->get(CollectionSaver::class)->saveCollection(['id' => 'repothings', 'name' => 'Repo Things', 'schema' => 'repothing']);

	$this->index  = $container->get(IndexRepository::class);
	$this->reader = $container->get(IndexReader::class);
});

afterEach(function (): void {
	CollectionDatabases::resetAll();
});

it('has no index for a collection whose table was never built', function (): void {
	expect($this->index->fetchIndex('repothings'))->toBeNull();
	expect($this->index->isBuilt('repothings'))->toBeFalse();
});

it('returns the listed properties of every row', function (): void {
	buildRepoTable($this->index, [['id' => 'a', 'name' => 'A', 'secret' => 's']]);

	expect($this->index->fetchIndex('repothings')->objects->all())->toBe([['id' => 'a', 'name' => 'A']]);
	expect($this->index->isBuilt('repothings'))->toBeTrue();
});

it('shows a put and a remove at once, past the persistent cache', function (): void {
	buildRepoTable($this->index, [['id' => 'a', 'name' => 'A', 'secret' => 's']]);
	$this->index->fetchIndex('repothings');                       // warms both caches

	$this->index->putObject('repothings', ['id' => 'b', 'name' => 'B', 'secret' => 's']);
	expect($this->index->fetchIndex('repothings')->objects->pluck('id')->all())->toBe(['a', 'b']);

	$this->index->removeObject('repothings', 'a');
	expect($this->index->fetchIndex('repothings')->objects->all())->toBe([['id' => 'b', 'name' => 'B']]);
});

it('writes a row before the table is built, and still has no index until a build', function (): void {
	$this->index->putObject('repothings', ['id' => 'a', 'name' => 'A', 'secret' => 's']);

	expect(indexIdsOnDiskOf('repothings'))->toBe(['a']);
	expect($this->index->fetchIndex('repothings'))->toBeNull();
});

it('removes nothing, and creates no database, for a collection that has none', function (): void {
	$this->index->removeObject('repothings', 'a');

	expect(is_file(indexPath('repothings')))->toBeFalse();
});

it('lists its ids from the table once it is built, and from the files before that', function (): void {
	writeRepoThing('a', 'A');
	writeRepoThing('b', 'B');
	expect($this->index->fetchObjectIds('repothings'))->toBe(['a', 'b']);

	buildRepoTable($this->index, [['id' => 'a', 'name' => 'A'], ['id' => 'b', 'name' => 'B'], ['id' => 'c', 'name' => 'C']]);

	expect($this->index->fetchObjectIds('repothings'))->toBe(['a', 'b', 'c']);
});

// A folder is read in the file system's own order: by name on a Mac, by
// neither name nor age on Linux. The ids must not depend on which.
it('lists the ids from the files in id order, whatever order the folder is read in', function (): void {
	writeRepoThing('b', 'B');
	writeRepoThing('a.b', 'A dot B');
	writeRepoThing('a', 'A');
	writeRepoThing('a-b', 'A dash B');
	file_put_contents(collectionPath('repothings') . 'a.md', 'A');

	expect($this->index->fetchObjectIdsFromDisk('repothings'))->toBe(['a', 'a-b', 'a.b', 'b']);
});

it('finds rows, building the table first when there is none', function (): void {
	writeRepoThing('a', 'A');
	writeRepoThing('b', 'B');

	expect($this->index->find('repothings', RowQuery::all())->total)->toBe(2);
	expect($this->index->find('repothings', RowQuery::all()->where('name', 'B'))->rows)->toBe([['id' => 'b', 'name' => 'B']]);
	expect($this->reader->find('repothings', RowQuery::all()->where('secret', 's'))->total)->toBe(2);
});

it('builds the index on the first read through the reader', function (): void {
	writeRepoThing('a', 'A');

	expect($this->reader->fetchIndex('repothings')->objects->all())->toBe([['id' => 'a', 'name' => 'A']]);
	expect($this->index->isBuilt('repothings'))->toBeTrue();
});

it('returns an empty index, not an error, for a collection with no objects', function (): void {
	expect($this->reader->fetchIndex('repothings')->objects->all())->toBe([]);
	expect($this->index->isBuilt('repothings'))->toBeTrue();
});

it('rebuilds from the files when the database of a json collection is damaged', function (): void {
	writeRepoThing('a', 'A');
	writeRepoThing('b', 'B');
	$this->reader->fetchIndex('repothings');
	CollectionDatabases::resetAll();
	array_map(unlink(...), glob(indexPath('repothings') . '-*') ?: []);
	file_put_contents(indexPath('repothings'), str_repeat('not a database ', 100));
	$this->index->forgetIndex('repothings');

	expect($this->reader->fetchIndex('repothings')->objects)->toHaveCount(2);
	expect($this->index->find('repothings', RowQuery::all())->total)->toBe(2);
});

it('still saves a row when the database is damaged, by rebuilding it', function (): void {
	writeRepoThing('a', 'A');
	file_put_contents(indexPath('repothings'), str_repeat('not a database ', 100));

	expect($this->index->find('repothings', RowQuery::all())->total)->toBe(1);
});

it('lets the damage through when read from disk', function (): void {
	file_put_contents(indexPath('repothings'), str_repeat('not a database ', 100));

	$this->index->fetchIndexFromDisk('repothings');
})->throws(CorruptedStorageFileException::class);

it('reads from disk past the caches, and has nothing for a table never built', function (): void {
	expect($this->index->fetchIndexFromDisk('repothings'))->toBeNull();

	buildRepoTable($this->index, [['id' => 'a', 'name' => 'A']]);

	expect($this->index->fetchIndexFromDisk('repothings')->objects->all())->toBe([['id' => 'a', 'name' => 'A']]);
});

it('guards the database with a lock file kept out of the collection folder', function (): void {
	$this->index->withIndexLock('repothings', fn () => null);

	expect(is_file(cmsDataDir() . FileLock::lockPath('repothings/.collection.db')))->toBeTrue()
		->and(is_file(indexPath('repothings') . '.lock'))->toBeFalse();
});
