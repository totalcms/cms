<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Login\Service\FirstLoginChecker;
use TotalCMS\Domain\Collection\Repository\CollectionRepository;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Export\Service\CollectionZipper;
use TotalCMS\Domain\Index\Exception\IndexWriteException;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\JobQueue\Service\JobQueuer;
use TotalCMS\Domain\Object\Exception\UniqueValueException;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;

/*
 * A collection's table is a copy of its object files, so nothing that goes
 * wrong with the copy may stop the site: a save still saves, a sign-in still
 * signs in, and the copy is put right the next time it is read. Only a
 * sqlite collection, whose table is the data, reports a row it could not
 * write, because then nothing was saved.
 */

/** Write garbage over the middle of a collection's database, past its first page. */
function damageTable(string $collection): void
{
	CollectionDatabases::resetAll();
	$path = indexPath($collection);
	$pdo  = new PDO('sqlite:' . $path);
	$pdo->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
	$pdo = null;
	clearstatcache();

	$handle = fopen($path, 'r+');
	fseek($handle, 4096 * 3);
	fwrite($handle, random_bytes(4096 * 12));
	fclose($handle);
}

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();

	$this->queued = [];
	$queuer       = $this->createStub(JobQueuer::class);
	$queuer->method('queueBuildIndex')->willReturnCallback(function (string $collection): void {
		$this->queued[] = $collection;
	});
	$this->c->set(JobQueuer::class, $queuer);

	$this->schema = fn (array $properties = [], array $index = ['id', 'name']): array => [
		'id'         => 'hardy',
		'type'       => 'object',
		'properties' => array_merge([
			'id'    => ['type' => 'string', 'field' => 'id'],
			'name'  => ['type' => 'string', 'field' => 'text'],
			'email' => ['type' => 'string', 'field' => 'text', 'unique' => true],
		], $properties),
		'index' => $index,
	];
	$this->c->get(SchemaSaver::class)->saveSchema(($this->schema)());
	$collections = $this->c->get(CollectionSaver::class);
	$collections->saveCollection(['id' => 'hardies', 'name' => 'Hardies', 'schema' => 'hardy']);
	$collections->saveCollection(['id' => 'hardrows', 'name' => 'Hard Rows', 'schema' => 'hardy', 'format' => 'sqlite']);

	$this->saver  = $this->c->get(ObjectSaver::class);
	$this->index  = $this->c->get(IndexRepository::class);
	$this->reader = $this->c->get(IndexReader::class);

	$this->saver->saveObject('hardies', ['id' => 'a', 'name' => 'A', 'email' => 'a@example.com']);
	$this->saver->saveObject('hardrows', ['id' => 'a', 'name' => 'A', 'email' => 'a@example.com']);
	$this->reader->fetchIndex('hardies');
	$this->queued = [];
});

describe('a row that cannot be written', function (): void {
	it('does not stop a save into a collection of files: the object is saved, its event fires, and the listing is put right', function (): void {
		$events = [];
		$this->c->get(EventDispatcher::class)->listen(CoreEvent::OBJECT_CREATED, function (array $payload) use (&$events): void {
			$events[] = $payload['id'];
		});

		withReadOnlyIndex('hardies', function (): void {
			$this->saver->saveObject('hardies', ['id' => 'c', 'name' => 'C', 'email' => 'c@example.com']);
		});

		expect($events)->toBe(['c']);
		expect(is_file(objectPath('hardies', 'c')))->toBeTrue();
		expect($this->c->get(ObjectFetcher::class)->fetchObject('hardies', 'c')->toArray()['name'])->toBe('C');
		expect($this->reader->fetchIndex('hardies')->objects->pluck('id')->all())->toBe(['a', 'c']);
		expect($this->c->get(CollectionRepository::class)->fetchCollection('hardies')->totalObjects)->toBe(2);
	});

	it('does not stop an update or a delete either, as a sign-in that stamps the user\'s last login is one', function (): void {
		withReadOnlyIndex('hardies', function (): void {
			$this->c->get(ObjectUpdater::class)->updateObject('hardies', 'a', ['id' => 'a', 'name' => 'Renamed', 'email' => 'a@example.com']);
		});
		expect($this->reader->fetchIndex('hardies')->objects->all())->toBe([['id' => 'a', 'name' => 'Renamed']]);

		withReadOnlyIndex('hardies', function (): void {
			$this->c->get(ObjectRemover::class)->deleteObject('hardies', 'a');
		});
		expect($this->reader->fetchIndex('hardies')->objects->all())->toBe([]);
	});

	it('is reported by a sqlite collection, where nothing was saved', function (): void {
		withReadOnlyIndex('hardrows', function (): void {
			expect(fn () => $this->saver->saveObject('hardrows', ['id' => 'c', 'name' => 'C', 'email' => 'c@example.com']))
				->toThrow(IndexWriteException::class, 'could not be saved');
		});

		expect($this->index->database('hardrows')->ids())->toBe(['a']);
		expect(file_exists(indexPath('hardrows')))->toBeTrue();
	});
});

describe('a damaged table', function (): void {
	beforeEach(function (): void {
		for ($i = 0; $i < 300; $i++) {
			file_put_contents(objectPath('hardies', "o{$i}"), (string)json_encode(['id' => "o{$i}", 'name' => str_repeat("Name {$i} ", 20), 'email' => "o{$i}@example.com"]));
		}
		$this->c->get(IndexBuilder::class)->buildIndex('hardies');
		damageTable('hardies');
		$this->index->forgetIndex('hardies');
	});

	it('is rebuilt by a lookup, which then answers', function (): void {
		expect($this->index->find('hardies', RowQuery::all()->where('email', 'o7@example.com'))->total)->toBe(1);
		expect($this->index->find('hardies', RowQuery::all())->total)->toBe(301);
	});

	it('is rebuilt by a save with a unique property, which then saves', function (): void {
		$this->saver->saveObject('hardies', ['id' => 'new', 'name' => 'New', 'email' => 'new@example.com']);

		expect(fn () => $this->saver->saveObject('hardies', ['id' => 'dup', 'name' => 'Dup', 'email' => 'o7@example.com']))
			->toThrow(UniqueValueException::class);
		expect($this->reader->fetchIndex('hardies')->objects)->toHaveCount(302);
	});

	it('is rebuilt by tcms repair:index, the tool the docs name', function (): void {
		$this->c->get(IndexBuilder::class)->buildIndex('hardies');

		expect($this->index->isBuilt('hardies'))->toBeTrue();
		expect($this->index->database('hardies')->count())->toBe(301);
	});
});

describe('the index file of an older version', function (): void {
	it('means the table is not built, however it is marked, and goes once the table is built', function (): void {
		// Update, roll back to 3.6 (which writes files and .index.json but no
		// rows), update again: the table still says it is built, and is stale.
		file_put_contents(objectPath('hardies', 'late'), (string)json_encode(['id' => 'late', 'name' => 'Late', 'email' => 'late@example.com']));
		file_put_contents(collectionPath('hardies') . '.index.json', '{"objects":[]}');
		$this->index->forgetIndex('hardies');

		expect($this->index->isBuilt('hardies'))->toBeFalse();
		expect($this->index->fetchIndex('hardies'))->toBeNull();

		expect($this->reader->fetchIndex('hardies')->objects->pluck('id')->all())->toBe(['a', 'late']);
		expect(file_exists(collectionPath('hardies') . '.index.json'))->toBeFalse();
		expect($this->index->isBuilt('hardies'))->toBeTrue();
	});

	it('takes its lock file with it, which nothing locks any more', function (): void {
		file_put_contents(collectionPath('hardies') . '.index.json', '{"objects":[]}');
		file_put_contents(collectionPath('hardies') . '.index.json.lock', '');
		$this->index->forgetIndex('hardies');

		$this->reader->fetchIndex('hardies');

		expect(file_exists(collectionPath('hardies') . '.index.json.lock'))->toBeFalse();
	});

	it('removes a lock file left behind after the index file had already gone', function (): void {
		file_put_contents(collectionPath('hardies') . '.index.json.lock', '');

		$this->c->get(IndexBuilder::class)->buildIndex('hardies');

		expect(file_exists(collectionPath('hardies') . '.index.json.lock'))->toBeFalse();
	});
});

describe('a schema change', function (): void {
	it('drops the cached listing of a collection whose schema inherits the saved one', function (): void {
		$schemas = $this->c->get(SchemaSaver::class);
		$schemas->saveSchema(['id' => 'hardychild', 'type' => 'object', 'inheritFrom' => ['hardy'], 'properties' => ['extra' => ['type' => 'string', 'field' => 'text']]]);
		$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'hardykids', 'name' => 'Kids', 'schema' => 'hardychild']);
		$this->saver->saveObject('hardykids', ['id' => 'k', 'name' => 'K', 'email' => 'k@example.com', 'extra' => 'x']);
		expect($this->reader->fetchIndex('hardykids')->objects->all())->toBe([['id' => 'k', 'name' => 'K']]);

		// The parent now lists `email` too.
		$schemas->saveSchema(($this->schema)([], ['id', 'name', 'email']));

		expect($this->reader->fetchIndex('hardykids')->objects->all())->toBe([['id' => 'k', 'name' => 'K', 'email' => 'k@example.com']]);
	});

	it('queues a rebuild of each collection that uses the schema, for what a new definition does to old values', function (): void {
		$this->c->get(SchemaSaver::class)->saveSchema(($this->schema)(['name' => ['type' => 'string', 'field' => 'textarea']]));

		expect($this->queued)->toContain('hardies');
		// Not a sqlite collection: its rows are the data, and a property
		// whose kind changed has already been rebuilt in place.
		expect($this->queued)->not->toContain('hardrows');
	});

	it('reads a list that names only properties that are gone as ids only, not as everything', function (): void {
		$this->c->get(SchemaSaver::class)->saveSchema(($this->schema)([], ['gone', 'alsogone']));

		expect($this->c->get(SchemaFetcher::class)->fetchSchema('hardy')->index)->toBe(['id']);
	});
});

describe('a schema from an older version whose properties differ only by case', function (): void {
	beforeEach(function (): void {
		// 3.6 let this be saved. Written to disk as it would be there.
		$schema       = ($this->schema)(['Name' => ['type' => 'string', 'field' => 'text']], ['id', 'name', 'Name']);
		$schema       = ['$schema' => 'https://json-schema.org/draft/2020-12/schema', '$id' => 'https://www.totalcms.co/schemas/custom/cased.json', 'required' => ['id']] + ['id' => 'cased'] + $schema;
		$schema['id'] = 'cased';
		file_put_contents(schemaPath('cased'), (string)json_encode($schema));
		$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'caseds', 'name' => 'Cased', 'schema' => 'cased']);
		file_put_contents(objectPath('caseds', 'a'), (string)json_encode(['id' => 'a', 'name' => 'lower', 'Name' => 'Upper', 'email' => 'a@example.com']));
	});

	it('still lists, with each property holding its own value', function (): void {
		expect($this->reader->fetchIndex('caseds')->objects->all())->toBe([['id' => 'a', 'name' => 'lower', 'Name' => 'Upper']]);
	});

	it('still saves, reads and looks up', function (): void {
		$this->saver->saveObject('caseds', ['id' => 'b', 'name' => 'l2', 'Name' => 'U2', 'email' => 'b@example.com']);

		expect($this->c->get(ObjectFetcher::class)->fetchObject('caseds', 'b')->toArray())->toMatchArray(['name' => 'l2', 'Name' => 'U2']);
		expect($this->index->database('caseds')->get('b'))->toMatchArray(['name' => 'l2', 'Name' => 'U2']);
		expect(array_column($this->index->find('caseds', RowQuery::all()->where('Name', 'U2'))->rows, 'id'))->toBe(['b']);
		expect(array_column($this->index->find('caseds', RowQuery::all()->where('name', 'lower'))->rows, 'id'))->toBe(['a']);
		expect(array_column($this->index->find('caseds', RowQuery::all()->orderBy('Name', desc: true))->rows, 'id'))->toBe(['a', 'b']);
	});

	it('survives a rebuild', function (): void {
		$this->c->get(IndexBuilder::class)->buildIndex('caseds');

		expect($this->index->database('caseds')->get('a'))->toMatchArray(['name' => 'lower', 'Name' => 'Upper']);
	});
});

describe('whether this is a new installation', function (): void {
	it('is, when the auth collection holds no user', function (): void {
		array_map(unlink(...), glob(collectionPath('auth') . '*.json') ?: []);
		$this->index->forgetIndex('auth');

		expect($this->c->get(FirstLoginChecker::class)->isNewInstallation())->toBeTrue();
	});

	it('is not, when users are on disk and the auth table is empty or cannot be read', function (): void {
		expect(glob(collectionPath('auth') . '*.json'))->not->toBe([]);

		// A table built while the collection was empty, and users copied in
		// afterwards by hand or from a backup: the table still says "no users".
		$database = $this->index->database('auth');
		$database->beginRebuild();
		$database->finishRebuild();
		$this->index->forgetIndex('auth');
		expect($this->c->get(FirstLoginChecker::class)->isNewInstallation())->toBeFalse();

		// And a table that cannot be read at all.
		CollectionDatabases::resetAll();
		array_map(unlink(...), glob(indexPath('auth') . '-*') ?: []);
		file_put_contents(indexPath('auth'), str_repeat('not a database ', 100));
		chmod(indexPath('auth'), 0444);
		chmod(collectionPath('auth'), 0555);
		$this->index->forgetIndex('auth');

		try {
			expect($this->c->get(FirstLoginChecker::class)->isNewInstallation())->toBeFalse();
		} finally {
			chmod(collectionPath('auth'), 0755);
			chmod(indexPath('auth'), 0644);
		}
	});
});

it('makes no folder and no lock for a collection that does not exist', function (): void {
	$this->c->get(IndexBuilder::class)->syncLayout('no-such-collection');

	expect(is_dir(collectionPath('no-such-collection')))->toBeFalse();
});

it('lists a collection\'s ids from its files when its table cannot be read', function (): void {
	withReadOnlyIndex('hardies', function (): void {
		chmod(indexPath('hardies'), 0000);
		try {
			$this->index->forgetIndex('hardies');
			expect($this->index->fetchObjectIds('hardies'))->toBe(['a']);
		} finally {
			chmod(indexPath('hardies'), 0444);
		}
	});
});

describe('a zip of a collection', function (): void {
	$names = function (string $path): array {
		$zip = new ZipArchive();
		$zip->open($path);
		$names = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$names[] = (string)$zip->getNameIndex($i);
		}
		$zip->close();
		unlink($path);
		sort($names);

		return $names;
	};

	it('holds the object files and leaves out the table, its companions and the lock files', function () use ($names): void {
		$files = $names($this->c->get(CollectionZipper::class)->createCollectionZip('hardies'));

		expect($files)->toContain('hardies/a.json')->toContain('hardies/.meta.json');
		expect(array_values(array_filter($files, static fn (string $name): bool => str_contains($name, '.collection.db') || str_ends_with($name, '.lock'))))->toBe([]);
	});

	it('holds a sqlite collection\'s objects as the JSON files they would be', function () use ($names): void {
		$path = $this->c->get(CollectionZipper::class)->createCollectionZip('hardrows');
		$zip  = new ZipArchive();
		$zip->open($path);
		$object = json_decode((string)$zip->getFromName('hardrows/a.json'), true);
		$zip->close();

		expect($object)->toBe(['id' => 'a', 'name' => 'A', 'email' => 'a@example.com']);
		expect(array_values(array_filter($names($path), static fn (string $name): bool => str_contains($name, '.collection.db'))))->toBe([]);
	});
});
