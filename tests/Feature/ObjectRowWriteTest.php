<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Index\Exception\IndexWriteException;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Object\Repository\ObjectRepository;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;

use function TotalCMS\Slim\Pest\deleteJson;
use function TotalCMS\Slim\Pest\getJson;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\putJson;

/*
 * A save writes one row to the collection's table, and a delete removes one.
 * Nothing rebuilds the index on a save any more, so no other object file is
 * read, however large the collection.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$this->container = $this->app->getContainer();

	$this->container->get(SchemaSaver::class)->saveSchema([
		'id'         => 'rowthing',
		'type'       => 'object',
		'properties' => [
			'id'       => ['type' => 'string', 'field' => 'id'],
			'name'     => ['type' => 'string', 'field' => 'text'],
			'notes'    => ['type' => 'string', 'field' => 'text'],
			'password' => ['$ref' => 'https://www.totalcms.co/schemas/properties/password.json', 'field' => 'password'],
		],
		'index' => ['id', 'name', 'password'],
	]);
	$this->container->get(CollectionSaver::class)->saveCollection(['id' => 'rowthings', 'name' => 'Row Things', 'schema' => 'rowthing']);

	$this->saver = $this->container->get(ObjectSaver::class);
	$this->index = $this->container->get(IndexRepository::class);

	// One object, and the collection listed once: the table is built.
	$this->saver->saveObject('rowthings', ['id' => 'a', 'name' => 'A']);
	$this->container->get(IndexReader::class)->fetchIndex('rowthings');
	$this->builtAt = $this->index->database('rowthings')->builtAt();
});

it('has the new object in the listing after one save, with no rebuild', function (): void {
	postJson('/api/collections/rowthings', ['id' => 'b', 'name' => 'B'])->assertOk();

	$listing = json_decode((string)getJson('/api/collections/rowthings/query?sort=id:asc')->assertOk()->getBody(), true);

	expect(array_column($listing['data'], 'id'))->toBe(['a', 'b']);
	expect($this->index->fetchIndex('rowthings')->objects->pluck('id')->all())->toBe(['a', 'b']);
	expect($this->index->database('rowthings')->builtAt())->toBe($this->builtAt);
});

it('holds every property in the row, as the object file does', function (): void {
	$this->saver->saveObject('rowthings', ['id' => 'b', 'name' => 'B', 'notes' => 'not listed']);

	$file = json_decode((string)file_get_contents(objectPath('rowthings', 'b')), true);

	expect($this->index->database('rowthings')->get('b'))->toBe($file);
	expect($file['notes'])->toBe('not listed');
	expect($this->index->fetchIndex('rowthings')->objects->firstWhere('id', 'b'))->toBe(['id' => 'b', 'name' => 'B']);
});

it('updates the row on an update and removes it on a delete', function (): void {
	putJson('/api/collections/rowthings/a', ['id' => 'a', 'name' => 'Renamed'])->assertOk();
	expect($this->index->database('rowthings')->get('a')['name'])->toBe('Renamed');
	expect($this->index->fetchIndex('rowthings')->objects->all())->toBe([['id' => 'a', 'name' => 'Renamed']]);

	deleteJson('/api/collections/rowthings/a')->assertOk();
	expect($this->index->database('rowthings')->exists('a'))->toBeFalse();
	expect($this->index->fetchIndex('rowthings')->objects->all())->toBe([]);
	expect($this->index->database('rowthings')->builtAt())->toBe($this->builtAt);
});

it('updates and removes the row through the services too', function (): void {
	$this->container->get(ObjectUpdater::class)->updateObject('rowthings', 'a', ['id' => 'a', 'name' => 'Updated']);
	expect($this->index->database('rowthings')->get('a')['name'])->toBe('Updated');

	$this->container->get(ObjectRemover::class)->deleteObject('rowthings', 'a');
	expect($this->index->database('rowthings')->ids())->toBe([]);
});

it('does not open any other object file on a save', function (): void {
	// A second object whose file cannot be read. A rebuild would skip it and
	// drop its row; a save that reads only what it writes leaves it alone.
	$this->saver->saveObject('rowthings', ['id' => 'b', 'name' => 'B']);
	file_put_contents(objectPath('rowthings', 'b'), '{not json');

	$this->saver->saveObject('rowthings', ['id' => 'c', 'name' => 'C']);

	expect($this->index->fetchIndex('rowthings')->objects->pluck('id')->all())->toBe(['a', 'b', 'c']);
	expect($this->index->database('rowthings')->builtAt())->toBe($this->builtAt);
});

it('keeps the password hash in the row and out of the listing', function (): void {
	$this->saver->saveObject('rowthings', ['id' => 'u', 'name' => 'User', 'password' => 'secret-pass', 'password_confirm' => 'secret-pass']);

	expect($this->index->database('rowthings')->get('u')['password'])->toStartWith('$2y$');
	expect($this->index->fetchIndex('rowthings')->objects->firstWhere('id', 'u'))->toBe(['id' => 'u', 'name' => 'User']);
	expect((string)getJson('/api/collections/rowthings/query')->assertOk()->getBody())->toContain('"User"')->not->toContain('$2y$');
});

it('still reads the object by id from its file', function (): void {
	$this->saver->saveObject('rowthings', ['id' => 'b', 'name' => 'B']);
	file_put_contents(objectPath('rowthings', 'b'), (string)json_encode(['id' => 'b', 'name' => 'Edited by hand']));
	$this->container->get(ObjectRepository::class)->clearCollectionCache('rowthings');

	expect($this->container->get(ObjectFetcher::class)->fetchObject('rowthings', 'b')->toArray()['name'])->toBe('Edited by hand');

	// The listing shows the hand edit after a rebuild, as the docs say.
	expect($this->index->fetchIndex('rowthings')->objects->firstWhere('id', 'b')['name'])->toBe('B');
	$this->container->get(IndexBuilder::class)->buildIndex('rowthings');
	expect($this->index->fetchIndex('rowthings')->objects->firstWhere('id', 'b')['name'])->toBe('Edited by hand');
});

/**
 * Make a collection's database read-only for $during, so a row write fails
 * after the object file was written. SQLite creates its -wal and -shm files
 * with the database's own permissions, so they are removed on the way out.
 */
function withReadOnlyIndex(string $collection, Closure $during): void
{
	CollectionDatabases::resetAll();
	array_map(unlink(...), glob(indexPath($collection) . '-*') ?: []);
	chmod(indexPath($collection), 0444);

	try {
		$during();
	} finally {
		CollectionDatabases::resetAll();
		chmod(indexPath($collection), 0644);
		array_map(unlink(...), glob(indexPath($collection) . '-*') ?: []);
	}
}

it('reports a row that could not be written, with the file already holding the new data', function (): void {
	withReadOnlyIndex('rowthings', function (): void {
		expect(fn () => $this->saver->saveObject('rowthings', ['id' => 'c', 'name' => 'C']))
			->toThrow(IndexWriteException::class, 'The object was saved, but its index row could not be written. Save it again, or run tcms repair:index.');
	});

	// The file holds the new data, reading by id returns it, and the listing
	// does not show it yet.
	expect(json_decode((string)file_get_contents(objectPath('rowthings', 'c')), true)['name'])->toBe('C');
	expect($this->container->get(ObjectFetcher::class)->fetchObject('rowthings', 'c')->toArray()['name'])->toBe('C');
	expect(indexIdsOnDiskOf('rowthings'))->toBe(['a']);

	// Saving it again writes the row.
	$this->container->get(ObjectUpdater::class)->updateObject('rowthings', 'c', ['id' => 'c', 'name' => 'C']);
	expect($this->index->fetchIndex('rowthings')->objects->pluck('id')->all())->toBe(['a', 'c']);
});

it('puts the listing right with a rebuild after a row could not be written', function (): void {
	withReadOnlyIndex('rowthings', function (): void {
		expect(fn () => $this->saver->saveObject('rowthings', ['id' => 'c', 'name' => 'C']))->toThrow(IndexWriteException::class);
	});

	$this->container->get(IndexBuilder::class)->buildIndex('rowthings');

	expect($this->index->fetchIndex('rowthings')->objects->pluck('id')->all())->toBe(['a', 'c']);
});

it('reports a row that could not be removed', function (): void {
	withReadOnlyIndex('rowthings', function (): void {
		expect(fn () => $this->container->get(ObjectRemover::class)->deleteObject('rowthings', 'a'))->toThrow(IndexWriteException::class);
	});

	expect(is_file(objectPath('rowthings', 'a')))->toBeFalse();
});
