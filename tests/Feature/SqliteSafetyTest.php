<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TotalCMS\Domain\Collection\Repository\CollectionRepository;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionFormatConverter;
use TotalCMS\Domain\Collection\Service\CollectionFormatGuard;
use TotalCMS\Domain\Collection\Service\CollectionRemover;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Export\Service\CollectionZipper;
use TotalCMS\Domain\Index\Data\IndexData;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Object\Repository\ObjectFiles;
use TotalCMS\Domain\Object\Repository\ObjectRepository;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

/*
 * A sqlite collection's database is the only copy of its objects. Nothing
 * here may lose one: not a conversion that stops halfway, not a collection
 * recreated over an old database, not a rebuild somebody asked for, not a
 * lock file another user made.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'posts', 'name' => 'Posts', 'schema' => 'blog']);
	$this->saver = $this->c->get(ObjectSaver::class);
	foreach (['one', 'two', 'three'] as $id) {
		$this->saver->saveObject('posts', ['id' => $id, 'title' => ucfirst($id), 'content' => "<p>{$id}</p>"]);
	}
	$this->converter = $this->c->get(CollectionFormatConverter::class);
	$this->index     = $this->c->get(IndexRepository::class);
	$this->databases = $this->c->get(CollectionDatabases::class);
	$this->format    = fn (string $collection = 'posts'): string => $this->c->get(CollectionFetcher::class)->fetchCollection($collection)->format;
	$this->title     = fn (string $id): string => (string)$this->c->get(ObjectFetcher::class)->fetchObject('posts', $id)->toArray()['title'];
	$this->files     = fn (): array => array_map('basename', glob(collectionPath('posts') . '*.{json,md}', GLOB_BRACE) ?: []);

	// A converter whose build can be followed by something: what another
	// request does between the build and the change of format.
	$this->converterWith = function (Closure $afterBuild): CollectionFormatConverter {
		$builder = new class($this->index, $this->c->get(ObjectFetcher::class), $this->c->get(CollectionSaver::class), $this->c->get(LoggerFactory::class)) extends IndexBuilder {
			public ?Closure $after = null;

			public function buildIndex(string $collection): IndexData
			{
				$index = parent::buildIndex($collection);
				($this->after)();

				return $index;
			}
		};
		$builder->after = $afterBuild;

		return new CollectionFormatConverter(
			$this->c->get(CollectionFetcher::class),
			$this->c->get(CollectionRepository::class),
			$this->c->get(ObjectRepository::class),
			$this->index,
			$builder,
			$this->c->get(CollectionFormatGuard::class),
			$this->c->get(ObjectFiles::class),
			new NullLogger(),
		);
	};
});

describe('converting out of sqlite', function (): void {
	beforeEach(function (): void {
		$this->converter->convert('posts', 'sqlite');
	});

	it('writes each row as its file and saves nothing again: a row an ordinary save would refuse still converts', function (): void {
		// A unique property with the same value twice: a save is refused,
		// and the old conversion went through a save for every object.
		$this->index->database('posts')->upsert(['id' => 'four', 'title' => 'Four', 'permalink' => 'same'] + $this->index->getObject('posts', 'one'));
		$this->index->database('posts')->upsert(['id' => 'five', 'title' => 'Five', 'permalink' => 'same'] + $this->index->getObject('posts', 'one'));
		$before = array_map(fn (string $id): ?array => $this->index->getObject('posts', $id), ['five', 'four', 'one', 'three', 'two']);

		$report = $this->converter->convert('posts', 'json');

		expect($report->failed)->toBe([])->and($report->converted)->toBe(5);
		expect(($this->format)())->toBe('json');
		expect(($this->files)())->toBe(['five.json', 'four.json', 'one.json', 'three.json', 'two.json']);
		$objects = $this->c->get(ObjectRepository::class);
		expect(array_map(fn (string $id): ?array => $objects->fetchStored('posts', $id), ['five', 'four', 'one', 'three', 'two']))->toBe($before);
	});

	it('replaces a stale file left in the folder, and removes one whose object is gone', function (): void {
		// What a conversion stopped halfway, or a request that was in flight
		// when the format changed, leaves behind.
		file_put_contents(collectionPath('posts') . 'one.json', (string)json_encode(['id' => 'one', 'title' => 'Stale']));
		file_put_contents(collectionPath('posts') . 'gone.json', (string)json_encode(['id' => 'gone', 'title' => 'Deleted long ago']));
		file_put_contents(collectionPath('posts') . 'gone-too.md', "---\ntitle: Deleted\n---\n");

		$this->converter->convert('posts', 'json');

		expect(($this->files)())->toBe(['one.json', 'three.json', 'two.json']);
		expect(($this->title)('one'))->toBe('One');
		$this->c->get(IndexBuilder::class)->buildIndex('posts');
		expect($this->index->fetchObjectIdsFromTable('posts'))->toBe(['one', 'three', 'two']);
	});

	it('is still a sqlite collection, with every row, while its files are being written', function (): void {
		// The flag changes last. Seen from the one place that can look in the
		// middle: the moment a file cannot be written.
		mkdir(collectionPath('posts') . 'two.json');

		$report = $this->converter->convert('posts', 'json');

		expect($report->failed)->toBe(['two' => 'write']);
		expect(($this->format)())->toBe('sqlite');
		expect($this->databases->marksData('posts'))->toBeTrue();
		expect($this->index->fetchObjectIdsFromTable('posts'))->toBe(['one', 'three', 'two']);
		rmdir(collectionPath('posts') . 'two.json');
		expect(($this->files)())->toBe([]);
	});
});

describe('a database that holds a collection\'s objects says so itself', function (): void {
	it('is marked when the collection is sqlite, and not when it is a copy of files', function (): void {
		$this->index->database('posts')->count();
		expect($this->databases->marksData('posts'))->toBeFalse();

		$this->converter->convert('posts', 'sqlite');
		$this->index->database('posts')->count();
		expect($this->databases->marksData('posts'))->toBeTrue();

		$this->converter->convert('posts', 'json');
		expect($this->databases->marksData('posts'))->toBeFalse();
	});

	it('is not rebuilt from files, whatever the collection record says', function (): void {
		$this->converter->convert('posts', 'sqlite');
		// A collection record that lost its format: restored from an old
		// backup, or held stale by a long-running worker.
		$meta           = json_decode((string)file_get_contents(metaPath('posts')), true);
		$meta['format'] = 'json';
		file_put_contents(metaPath('posts'), (string)json_encode($meta));
		$this->c->get(CollectionFetcher::class)->clearCache('posts');
		CollectionDatabases::resetAll();

		try {
			$this->c->get(IndexBuilder::class)->buildIndex('posts');
		} catch (Throwable) {
			// Refusing loudly is fine. Emptying the table is not.
		}

		expect($this->databases->tableIds('posts', false))->toBe(['one', 'three', 'two']);
	});

	it('is where its objects are read, saved, deleted and counted, whatever the collection record says', function (): void {
		$this->converter->convert('posts', 'sqlite');
		$meta           = json_decode((string)file_get_contents(metaPath('posts')), true);
		$meta['format'] = 'json';
		file_put_contents(metaPath('posts'), (string)json_encode($meta));
		$this->c->get(CollectionFetcher::class)->clearCache('posts');
		CollectionDatabases::resetAll();

		$objects = $this->c->get(ObjectRepository::class);
		$objects->clearCollectionCache('posts');

		// Read from the rows: there is no file to read.
		expect($objects->existsObject('posts', 'two'))->toBeTrue();
		expect($objects->fetchObjectFromDisk('posts', 'two')?->toArray()['title'])->toBe('Two');
		expect($objects->objectPath('posts', 'two'))->toBeNull();
		expect($this->index->fetchStoredObjectIds('posts'))->toBe(['one', 'three', 'two']);

		// A save is a row, with no file beside it for a rebuild to believe.
		$this->saver->saveObject('posts', ['id' => 'four', 'title' => 'Four', 'content' => '<p>four</p>']);
		expect(($this->files)())->toBe([]);
		expect($this->databases->tableIds('posts', false))->toBe(['four', 'one', 'three', 'two']);

		// A delete removes the row.
		expect($objects->deleteObject('posts', 'one'))->toBeTrue();
		expect($this->databases->tableIds('posts', false))->toBe(['four', 'three', 'two']);

		// And the count is of the rows, not of the files that are not there.
		$this->c->get(CollectionSaver::class)->recountTotalObjects('posts');
		$this->c->get(CollectionFetcher::class)->clearCache('posts');
		expect($this->c->get(CollectionFetcher::class)->fetchCollection('posts')->totalObjects)->toBe(3);
	});

	it('is never deleted as if it were a copy', function (): void {
		$this->converter->convert('posts', 'sqlite');

		expect(fn () => $this->databases->destroy('posts'))->toThrow(RuntimeException::class);
		expect($this->databases->tableIds('posts', false))->toBe(['one', 'three', 'two']);
	});

	it('refuses a collection of files where a SQLite collection\'s database was left behind', function (): void {
		$this->converter->convert('posts', 'sqlite');
		// Deleting a collection removes its record and keeps its folder.
		$this->c->get(CollectionRemover::class)->deleteCollection('posts');
		CollectionDatabases::resetAll();

		expect(fn () => $this->c->get(CollectionSaver::class)->saveCollection(['id' => 'posts', 'name' => 'Posts', 'schema' => 'blog']))
			->toThrow(DomainException::class, 'SQLite');
		expect($this->databases->tableIds('posts', false))->toBe(['one', 'three', 'two']);

		// Created as SQLite, it has its objects back.
		$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'posts', 'name' => 'Posts', 'schema' => 'blog', 'format' => 'sqlite']);
		expect(($this->title)('two'))->toBe('Two');
	});
});

describe('a rebuild somebody asks for', function (): void {
	it('leaves a sqlite collection\'s table alone when nothing is wrong with it', function (): void {
		$schema = fn (array $more): array => [
			'id'         => 'thing',
			'properties' => ['id' => ['type' => 'string', 'field' => 'id'], 'title' => ['type' => 'string', 'field' => 'text']] + $more,
			'required'   => ['id'],
			'index'      => ['id', 'title'],
		];
		$note = ['note' => ['type' => 'string', 'field' => 'text']];
		$this->c->get(SchemaSaver::class)->saveSchema($schema($note));
		$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'things', 'name' => 'Things', 'schema' => 'thing', 'format' => 'sqlite']);
		$this->saver->saveObject('things', ['id' => 'a', 'title' => 'A', 'note' => 'keep me']);

		// The schema is, for now, without the property: a parent schema that
		// cannot be read during a deploy does the same.
		$this->c->get(SchemaSaver::class)->saveSchema($schema([]));
		$this->c->get(IndexBuilder::class)->buildIndex('things');
		$this->c->get(SchemaSaver::class)->saveSchema($schema($note));

		expect($this->c->get(ObjectFetcher::class)->fetchObject('things', 'a')->toArray()['note'])->toBe('keep me');
	});
});

describe('a lock file another user made', function (): void {
	it('is still a lock: readable is enough', function (): void {
		$lock = new FileLock($this->c->get(Config::class)->datadir);
		$path = $lock->file('posts/readonly-thing');
		touch($path);
		chmod($path, 0444);

		try {
			expect($lock->withLock('posts/readonly-thing', fn (): string => 'held'))->toBe('held');
		} finally {
			chmod($path, 0644);
		}
	});

	it('does not stop a save', function (): void {
		$lock  = $this->c->get(FileLock::class);
		$locks = [$lock->file('posts/.collection.db'), $lock->file('posts/.collection.db.rebuild')];
		foreach ($locks as $path) {
			touch($path);
			chmod($path, 0444);
		}

		try {
			$this->saver->saveObject('posts', ['id' => 'four', 'title' => 'Four']);
			expect(($this->title)('four'))->toBe('Four');
			expect($this->index->hasObject('posts', 'four'))->toBeTrue();
		} finally {
			array_map(fn (string $path): bool => chmod($path, 0644), $locks);
		}
	});
});

describe('a schema with two properties that differ only by case', function (): void {
	beforeEach(function (): void {
		// 3.6 let this be saved. Written to disk as it would be there.
		if (!is_dir(dirname(schemaPath('cased')))) {
			mkdir(dirname(schemaPath('cased')), 0777, true);
		}
		file_put_contents(schemaPath('cased'), (string)json_encode([
			'$schema'    => 'https://json-schema.org/draft/2020-12/schema',
			'$id'        => 'https://www.totalcms.co/schemas/custom/cased.json',
			'id'         => 'cased',
			'type'       => 'object',
			'required'   => ['id'],
			'index'      => ['id', 'name', 'Name'],
			'properties' => [
				'id'   => ['type' => 'string', 'field' => 'id'],
				'name' => ['type' => 'string', 'field' => 'text'],
				'Name' => ['type' => 'string', 'field' => 'text'],
			],
		]));
	});

	it('cannot be the schema of a new SQLite collection', function (): void {
		// In a table the second property's column has a made-up name, and
		// which property owns it changes when the first is removed. A copy of
		// files recovers from its files. A table that is the data cannot.
		expect(fn () => $this->c->get(CollectionSaver::class)->saveCollection(['id' => 'caseds', 'name' => 'Cased', 'schema' => 'cased', 'format' => 'sqlite']))
			->toThrow(DomainException::class, 'differ only by case');
	});

	it('cannot be converted to SQLite', function (): void {
		$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'caseds', 'name' => 'Cased', 'schema' => 'cased']);
		file_put_contents(objectPath('caseds', 'a'), (string)json_encode(['id' => 'a', 'name' => 'lower', 'Name' => 'Upper']));

		expect(fn () => $this->converter->convert('caseds', 'sqlite'))->toThrow(DomainException::class, 'differ only by case');
		expect(($this->format)('caseds'))->toBe('json');
		expect(is_file(objectPath('caseds', 'a')))->toBeTrue();
	});
});

describe('converting into sqlite', function (): void {
	it('does not mistake a value made at read time for a difference', function (): void {
		// An object written before its schema had an image: the image's
		// upload date is "now" each time the file is read, and the build and
		// the check read it a second apart.
		file_put_contents(objectPath('posts', 'raw'), (string)json_encode(['id' => 'raw', 'title' => 'Raw']));

		$report = ($this->converterWith)(fn () => usleep(1_100_000))->convert('posts', 'sqlite');

		expect($report->failed)->toBe([])->and($report->converted)->toBe(4);
		expect(($this->format)())->toBe('sqlite');
	});

	it('refuses, and says so, when an object appears while it runs', function (): void {
		$converter = ($this->converterWith)(fn () => file_put_contents(objectPath('posts', 'late'), (string)json_encode(['id' => 'late', 'title' => 'Late'])));

		expect(fn () => $converter->convert('posts', 'sqlite'))->toThrow(DomainException::class, 'changed while');
		expect(($this->format)())->toBe('json');
		expect(($this->files)())->toBe(['late.json', 'one.json', 'three.json', 'two.json']);
	});
});

describe('a zip of a collection', function (): void {
	it('keeps an uploaded file whose name ends in .lock', function (): void {
		mkdir(collectionPath('posts') . 'one/files', 0777, true);
		file_put_contents(collectionPath('posts') . 'one/files/composer.lock', '{}');
		$this->index->database('posts')->count();

		$zip = new ZipArchive();
		$zip->open($this->c->get(CollectionZipper::class)->createCollectionZip('posts'));
		$names = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$names[] = (string)$zip->getNameIndex($i);
		}
		$zip->close();

		expect($names)->toContain('posts/one/files/composer.lock');
		expect(array_filter($names, fn (string $name): bool => str_contains($name, '.collection.db')))->toBe([]);
	});
});
