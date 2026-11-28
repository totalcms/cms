<?php

declare(strict_types=1);

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\Domain\Admin\TotalFormFactory;
use TotalCMS\CLI\Command\Maintenance\RepairIndexCommand;
use TotalCMS\Domain\Collection\Repository\CollectionRepository;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Object\Repository\ObjectRepository;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Storage\Exception\CorruptedStorageFileException;
use TotalCMS\Domain\Collection\Service\CollectionFormatGuard;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabase;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\SqliteSupportCheck;
use TotalCMS\TotalCMS;

use function TotalCMS\Slim\Pest\deleteJson;
use function TotalCMS\Slim\Pest\getJson;
use function TotalCMS\Slim\Pest\patchJson;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\putJson;

/*
 * A sqlite collection keeps its objects as rows of its table and has no
 * object files. It is an ordinary collection in every other way: the same
 * schema, the same API, the same listings, the same uploaded files on disk.
 */

/** @param array<string,mixed> $properties more properties, or replacements */
function recordSchema(array $properties = []): array
{
	$ref = 'https://www.totalcms.co/schemas/properties/';

	return [
		'id'         => 'record',
		'type'       => 'object',
		'properties' => array_merge([
			'id'       => ['type' => 'string', 'field' => 'id'],
			'title'    => ['type' => 'string', 'field' => 'text'],
			'draft'    => ['type' => 'boolean', 'field' => 'toggle'],
			'price'    => ['type' => 'number', 'field' => 'number'],
			'count'    => ['type' => 'integer', 'field' => 'number'],
			'tags'     => ['$ref' => $ref . 'list.json', 'field' => 'list'],
			'image'    => ['$ref' => $ref . 'image.json', 'field' => 'image'],
			'when'     => ['$ref' => $ref . 'date.json', 'field' => 'datetime'],
			'notes'    => ['type' => 'string', 'field' => 'textarea'],
			'handler'  => ['$ref' => $ref . 'code.json', 'field' => 'code', 'settings' => ['mode' => 'php', 'external' => true]],
			'password' => ['$ref' => $ref . 'password.json', 'field' => 'password'],
		], $properties),
		'index' => ['id', 'title', 'draft', 'price'],
	];
}

/** @return array<string,mixed> */
function recordObject(string $id = 'a', array $changes = []): array
{
	return $changes + [
		'id'      => $id,
		'title'   => '007',
		'draft'   => false,
		'price'   => 2.0,
		'count'   => 3,
		'tags'    => ['x', 'y'],
		'when'    => '2026-11-27T10:00:00+00:00',
		'notes'   => "line one\nline two",
		'handler' => "<?php\nreturn 1;\n",
	];
}

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();

	$this->c->get(SchemaSaver::class)->saveSchema(recordSchema());
	$collections = $this->c->get(CollectionSaver::class);
	$collections->saveCollection(['id' => 'records', 'name' => 'Records', 'schema' => 'record', 'format' => 'sqlite']);
	$collections->saveCollection(['id' => 'jsonrecords', 'name' => 'JSON Records', 'schema' => 'record']);

	$this->index   = $this->c->get(IndexRepository::class);
	$this->objects = $this->c->get(ObjectFetcher::class);
	$this->saver   = $this->c->get(ObjectSaver::class);
});

it('knows it is a sqlite collection', function (): void {
	$collection = $this->c->get(CollectionFetcher::class)->fetchCollection('records');

	expect($collection->format)->toBe('sqlite')->and($collection->isSqlite())->toBeTrue()->and($collection->isMarkdown())->toBeFalse();
	expect($this->c->get(CollectionFetcher::class)->fetchCollection('jsonrecords')->isSqlite())->toBeFalse();
});

it('saves an object with no object file', function (): void {
	postJson('/api/collections/records', recordObject())->assertOk();

	expect(glob(collectionPath('records') . '*.json'))->toBe([]);
	expect(glob(collectionPath('records') . '*.md'))->toBe([]);
	expect($this->c->get(ObjectRepository::class)->objectPath('records', 'a'))->toBeNull();
	expect($this->c->get(ObjectRepository::class)->existsObject('records', 'a'))->toBeTrue();
	expect($this->c->get(ObjectRepository::class)->existsObject('records', 'nope'))->toBeFalse();
	expect($this->index->database('records')->get('a')['title'])->toBe('007');
});

it('reads the same array a json collection would, for every field type', function (): void {
	$this->saver->saveObject('records', recordObject(changes: ['password' => 'secret-pass', 'password_confirm' => 'secret-pass']));
	$this->saver->saveObject('jsonrecords', recordObject(changes: ['password' => 'secret-pass', 'password_confirm' => 'secret-pass']));

	$sqlite = $this->objects->fetchObject('records', 'a')->toArray();
	$json   = $this->objects->fetchObject('jsonrecords', 'a')->toArray();

	// Two hashes of one password differ, and so may the second each save
	// stamped on the (empty) image; everything else is identical.
	expect($sqlite['password'])->toStartWith('$2y$');
	unset($sqlite['password'], $json['password'], $sqlite['image']['uploadDate'], $json['image']['uploadDate']);
	expect($sqlite)->toBe($json);
	expect($sqlite['title'])->toBe('007')->and($sqlite['price'])->toBe(2.0)->and($sqlite['draft'])->toBeFalse()->and($sqlite['tags'])->toBe(['x', 'y']);

	// From disk too, past every cache.
	$fresh = $this->objects->fetchObjectFromDisk('records', 'a')->toArray();
	unset($fresh['password'], $fresh['image']['uploadDate']);
	expect($fresh)->toBe($sqlite);
});

it('answers the API the same as a json collection', function (): void {
	postJson('/api/collections/records', recordObject())->assertOk();
	postJson('/api/collections/jsonrecords', recordObject())->assertOk();

	$sqlite = json_decode((string)getJson('/api/collections/records/a')->assertOk()->getBody(), true)['data'];
	$json   = json_decode((string)getJson('/api/collections/jsonrecords/a')->assertOk()->getBody(), true)['data'];
	unset($sqlite['image']['uploadDate'], $json['image']['uploadDate']);

	expect($sqlite)->toBe($json);
});

it('updates, patches one property, and deletes', function (): void {
	postJson('/api/collections/records', recordObject())->assertOk();

	putJson('/api/collections/records/a', recordObject(changes: ['title' => 'Renamed']))->assertOk();
	expect($this->objects->fetchObject('records', 'a')->toArray()['title'])->toBe('Renamed');

	patchJson('/api/collections/records/a', ['price' => 9.5])->assertOk();
	$object = $this->objects->fetchObject('records', 'a')->toArray();
	expect($object['price'])->toBe(9.5)->and($object['title'])->toBe('Renamed')->and($object['tags'])->toBe(['x', 'y']);

	deleteJson('/api/collections/records/a')->assertOk();
	expect($this->c->get(ObjectRepository::class)->existsObject('records', 'a'))->toBeFalse();
	getJson('/api/collections/records/a')->assertStatus(404);
	expect($this->index->database('records')->ids())->toBe([]);
});

it('refuses a second object with the same id', function (): void {
	postJson('/api/collections/records', recordObject())->assertOk();

	postJson('/api/collections/records', recordObject(changes: ['title' => 'Again']))->assertStatus(400);
	expect($this->objects->fetchObject('records', 'a')->toArray()['title'])->toBe('007');
});

it('keeps an uploaded file on disk under the object\'s folder, and removes it with the object', function (): void {
	$this->saver->saveObject('records', recordObject());
	$files = objectFilesPath('records', 'a');
	mkdir($files . '/image', 0755, true);
	file_put_contents($files . '/image/photo.jpg', 'jpg');

	$this->c->get(ObjectUpdater::class)->updateObject('records', 'a', recordObject(changes: ['title' => 'Still here']));
	expect(is_file($files . '/image/photo.jpg'))->toBeTrue();

	$this->c->get(ObjectRemover::class)->deleteObject('records', 'a');
	expect(is_dir($files))->toBeFalse();
});

it('keeps an external code field in its sidecar file and returns it on read', function (): void {
	$this->saver->saveObject('records', recordObject());

	expect((string)file_get_contents(cmsDataDir() . 'records/a/handler/handler.php'))->toBe("<?php\nreturn 1;\n");
	expect($this->index->database('records')->get('a')['handler'])->toBe('');
	expect($this->objects->fetchObject('records', 'a')->toArray()['handler'])->toBe("<?php\nreturn 1;\n");
});

it('lists, counts and finds its objects', function (): void {
	foreach (['b', 'a', 'c'] as $id) {
		$this->saver->saveObject('records', recordObject($id, ['title' => strtoupper($id), 'price' => $id === 'c' ? 50.0 : 2.0]));
	}

	expect($this->c->get(IndexReader::class)->fetchIndex('records')->objects->all())->toBe([
		['id' => 'a', 'title' => 'A', 'draft' => false, 'price' => 2.0],
		['id' => 'b', 'title' => 'B', 'draft' => false, 'price' => 2.0],
		['id' => 'c', 'title' => 'C', 'draft' => false, 'price' => 50.0],
	]);
	expect($this->index->fetchObjectIds('records'))->toBe(['a', 'b', 'c']);
	expect($this->c->get(CollectionRepository::class)->fetchCollection('records')->totalObjects)->toBe(3);
	expect(array_column($this->index->find('records', RowQuery::all()->where('price', 10, '>'))->rows, 'id'))->toBe(['c']);

	$listing = json_decode((string)getJson('/api/collections/records/query?sort=id:desc')->assertOk()->getBody(), true);
	expect(array_column($listing['data'], 'id'))->toBe(['c', 'b', 'a']);
});

it('is listed as empty, with no error, before it holds anything', function (): void {
	expect($this->c->get(IndexReader::class)->fetchIndex('records')->objects->all())->toBe([]);
	expect($this->index->fetchObjectIds('records'))->toBe([]);
	expect($this->index->find('records', RowQuery::all())->total)->toBe(0);
});

it('never reads object files for a build: a stray file in its folder is not an object', function (): void {
	$this->saver->saveObject('records', recordObject());
	file_put_contents(collectionPath('records') . 'stray.json', (string)json_encode(recordObject('stray')));

	$this->c->get(IndexBuilder::class)->buildIndex('records');

	expect($this->index->database('records')->ids())->toBe(['a']);
});

it('rebuilds its table from its own rows after a property changes kind, losing no object', function (): void {
	foreach (['a', 'b', 'c'] as $id) {
		$this->saver->saveObject('records', recordObject($id, ['notes' => "note {$id}"]));
	}

	// `notes` text -> list; `count` leaves the schema; `extra` joins it.
	$schema = recordSchema(['notes' => ['$ref' => 'https://www.totalcms.co/schemas/properties/list.json', 'field' => 'list'], 'extra' => ['type' => 'string', 'field' => 'text']]);
	unset($schema['properties']['count']);
	$this->c->get(SchemaSaver::class)->saveSchema($schema);

	expect($this->index->isBuilt('records'))->toBeTrue();
	expect($this->index->database('records')->count())->toBe(3);

	$b = $this->objects->fetchObject('records', 'b')->toArray();
	expect($b['notes'])->toBe(['note b'])->and($b['title'])->toBe('007')->and($b['tags'])->toBe(['x', 'y'])->and($b['extra'])->toBe('');
	expect($b)->not->toHaveKey('count');
});

it('keeps every row when a rebuild meets one it cannot read, and reports its id', function (): void {
	$this->saver->saveObject('records', recordObject('a'));
	$this->saver->saveObject('records', recordObject('b'));
	// A row the factory refuses: a date that is not a date in a text column
	// is fine, so break it another way: an id the schema's slug rule changes.
	$pdo = new PDO('sqlite:' . indexPath('records'));
	$pdo->exec("INSERT INTO objects (\"id\", \"title\") VALUES ('Odd Id', 'kept')");
	// And a table that needs its rebuild, as after a property changed kind:
	// a sound one is left alone.
	$pdo->exec("UPDATE meta SET value = '0' WHERE key = 'built'");
	$pdo = null;
	CollectionDatabases::resetAll();

	$builder = $this->c->get(IndexBuilder::class);
	$builder->buildIndex('records');

	expect($this->index->database('records')->count())->toBe(3);
	expect($this->index->database('records')->get('Odd Id')['title'])->toBe('kept');
	expect($builder->lastSkippedIds())->toBe(['Odd Id']);
});

it('never deletes a damaged database', function (): void {
	$this->saver->saveObject('records', recordObject());
	CollectionDatabases::resetAll();
	array_map(unlink(...), glob(indexPath('records') . '-*') ?: []);
	file_put_contents(indexPath('records'), str_repeat('not a database ', 100));
	$this->index->forgetIndex('records');

	expect(fn () => $this->c->get(IndexReader::class)->fetchIndex('records'))->toThrow(CorruptedStorageFileException::class);
	expect(fn () => $this->index->find('records', RowQuery::all()))->toThrow(CorruptedStorageFileException::class);
	expect(fn () => $this->c->get(IndexBuilder::class)->buildIndex('records'))->toThrow(CorruptedStorageFileException::class);
	expect(file_get_contents(indexPath('records')))->toStartWith('not a database');
});

it('reports a sqlite collection as consistent in repair:index --check', function (): void {
	$this->saver->saveObject('records', recordObject('a'));
	$this->saver->saveObject('records', recordObject('b'));

	$totalcms = $this->createMock(TotalCMS::class);
	$totalcms->method('collectionFetcher')->willReturn($this->c->get(CollectionFetcher::class));
	$totalcms->method('container')->willReturn($this->c);
	$totalcms->method('indexBuilder')->willReturn($this->c->get(IndexBuilder::class));
	$totalcms->method('objectFetcher')->willReturn($this->objects);
	$app = new Application();
	$app->addCommand(new RepairIndexCommand($totalcms));
	$repair = new CommandTester($app->find('repair:index'));

	expect($repair->execute(['collection' => 'records', '--check' => true]))->toBe(0, $repair->getDisplay());
	expect($repair->getDisplay())->toContain("'records' is consistent — 2 object(s)");

	// A sound table is left as it is, and the count is still its objects.
	expect($repair->execute(['collection' => 'records']))->toBe(0);
	expect($repair->getDisplay())->toContain('2 object(s)');
	expect($this->index->database('records')->ids())->toBe(['a', 'b']);
});

it('writes each row to disk before the save returns', function (): void {
	$this->saver->saveObject('records', recordObject());

	$this->saver->saveObject('jsonrecords', recordObject());

	// A copy may lose its last rows in a power cut and be rebuilt. This is
	// the data: FULL (2) syncs every commit, NORMAL (1) does not. The setting
	// is per connection, so ask the ones the app uses.
	$connection = new ReflectionProperty(CollectionDatabase::class, 'connection');

	expect($connection->getValue($this->index->database('records'))->value('PRAGMA synchronous'))->toBe(2);
	expect($connection->getValue($this->index->database('jsonrecords'))->value('PRAGMA synchronous'))->toBe(1);
});

describe('choosing the format', function (): void {
	it('creates a sqlite collection through the API when the data folder can hold a database', function (): void {
		postJson('/api/collections', ['id' => 'apirecords', 'schema' => 'record', 'name' => 'API Records', 'format' => 'sqlite'])->assertOk();

		expect($this->c->get(CollectionFetcher::class)->fetchCollection('apirecords')->isSqlite())->toBeTrue();
		expect(glob(cmsDataDir() . '.sqlite-check*'))->toBe([]);
	});

	it('refuses to create one when the data folder cannot hold a database, naming the reason', function (): void {
		$this->c->set(SqliteSupportCheck::class, new SqliteSupportCheck('/nonexistent/folder'));
		$this->c->set(CollectionFormatGuard::class, $this->c->make(CollectionFormatGuard::class));
		$saver = $this->c->make(CollectionSaver::class);

		expect(fn () => $saver->saveCollection(['id' => 'norecords', 'schema' => 'record', 'name' => 'No', 'format' => 'sqlite']))
			->toThrow(DomainException::class, 'could not');
		expect($this->c->get(CollectionRepository::class)->collectionExists('norecords'))->toBeFalse();

		// The other formats do not need a database to hold objects.
		expect($saver->saveCollection(['id' => 'yesrecords', 'schema' => 'record', 'name' => 'Yes'])->format)->toBe('json');
	});

	it('answers 400 from the API when the check fails', function (): void {
		$this->c->set(SqliteSupportCheck::class, new SqliteSupportCheck('/nonexistent/folder'));
		$this->c->set(CollectionFormatGuard::class, $this->c->make(CollectionFormatGuard::class));
		$this->c->set(CollectionSaver::class, $this->c->make(CollectionSaver::class));

		$response = postJson('/api/collections', ['id' => 'norecords', 'schema' => 'record', 'name' => 'No', 'format' => 'sqlite']);

		$response->assertStatus(400);
		expect((string)$response->getBody())->toContain('could not');
	});

	it('offers SQLite on the collection form', function (): void {
		$html = $this->c->get(TotalFormFactory::class)->collection();

		expect($html)->toContain('value="sqlite"')->toContain('SQLite');
		expect($html)->toContain('no file per object');
	});

	it('fixes the format after creation, as for the other formats, and names a format to convert to', function (): void {
		$html = $this->c->get(TotalFormFactory::class)->collection(['id' => 'records']);

		expect($html)->toContain('tcms collection:convert records --to=json');

		$saver = $this->c->get(CollectionSaver::class);
		expect(fn () => $saver->updateCollection('records', ['id' => 'records', 'name' => 'Records', 'schema' => 'record', 'format' => 'json']))
			->toThrow(DomainException::class, 'tcms collection:convert');
	});
});
