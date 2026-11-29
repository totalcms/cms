<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use Tests\Fakes\PausingObjectFetcher;
use TotalCMS\Domain\Collection\Repository\CollectionRepository;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Object\Repository\ObjectRepository;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;
use TotalCMS\Factory\LoggerFactory;

/*
 * A build fills the collection's table from its object files: one row per
 * file, holding every property as the file holds it. It runs when the table
 * is missing or a property changed kind, and when someone asks.
 */

/** @param array<string,mixed> $properties more properties, or replacements */
function saveBuildSchema(ContainerInterface $container, array $properties = [], array $index = ['id', 'name']): void
{
	$container->get(SchemaSaver::class)->saveSchema([
		'id'         => 'buildthing',
		'type'       => 'object',
		'properties' => array_merge([
			'id'   => ['type' => 'string', 'field' => 'id'],
			'name' => ['type' => 'string', 'field' => 'text'],
			'tags' => ['type' => 'string', 'field' => 'text'],
		], $properties),
		'index' => $index,
	]);
}

function writeBuildThing(string $id, string $name, int $age = 60): void
{
	$file = collectionPath('buildthings') . "{$id}.json";
	file_put_contents($file, (string)json_encode(['id' => $id, 'name' => $name]));
	touch($file, time() - $age);
}

/** An IndexBuilder whose reads call $afterRead after each object is read. */
function hookedIndexBuilder(ContainerInterface $container, Closure $afterRead): IndexBuilder
{
	return new IndexBuilder(
		$container->get(IndexRepository::class),
		new PausingObjectFetcher($container->get(ObjectRepository::class), $afterRead),
		$container->get(CollectionSaver::class),
		$container->get(LoggerFactory::class),
	);
}

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	$this->container = bootstrap()->getContainer();

	saveBuildSchema($this->container);
	$this->container->get(CollectionSaver::class)->saveCollection(['id' => 'buildthings', 'name' => 'Build Things', 'schema' => 'buildthing']);

	$this->builder = $this->container->get(IndexBuilder::class);
	$this->index   = $this->container->get(IndexRepository::class);
	$this->objects = $this->container->get(ObjectRepository::class);
});

afterEach(function (): void {
	CollectionDatabases::resetAll();
});

it('writes a row holding every property of each object file', function (): void {
	writeBuildThing('a', 'A');
	writeBuildThing('b', 'B');

	$this->builder->buildIndex('buildthings');

	expect($this->index->database('buildthings')->ids())->toBe(['a', 'b']);
	expect($this->index->database('buildthings')->get('a'))->toBe($this->objects->fetchStored('buildthings', 'a'));
	expect($this->index->database('buildthings')->get('a'))->toBe(['id' => 'a', 'name' => 'A', 'tags' => '']);
	expect($this->builder->lastIndexedCount())->toBe(2);
});

it('returns the listing it built', function (): void {
	writeBuildThing('a', 'A');

	expect($this->builder->buildIndex('buildthings')->objects->all())->toBe([['id' => 'a', 'name' => 'A']]);
});

it('builds an empty table for a collection with no objects', function (): void {
	expect($this->builder->buildIndex('buildthings')->objects->all())->toBe([]);
	expect($this->index->isBuilt('buildthings'))->toBeTrue();
});

it('keeps an external code field blank in the row, as the file does', function (): void {
	saveBuildSchema($this->container, [
		'handler' => ['$ref' => 'https://www.totalcms.co/schemas/properties/code.json', 'field' => 'code', 'settings' => ['mode' => 'php', 'external' => true]],
	]);
	$this->container->get(ObjectSaver::class)->saveObject('buildthings', ['id' => 'a', 'name' => 'A', 'handler' => "<?php\nreturn 1;\n"]);

	$this->builder->buildIndex('buildthings');

	expect($this->index->database('buildthings')->get('a')['handler'])->toBe('');
	expect(json_decode((string)file_get_contents(objectPath('buildthings', 'a')), true)['handler'])->toBe('');
	expect($this->objects->fetchObject('buildthings', 'a')->toArray()['handler'])->toBe("<?php\nreturn 1;\n");
});

it('holds a markdown collection\'s body in its column', function (): void {
	$this->container->get(CollectionSaver::class)->saveCollection(['id' => 'builddocs', 'name' => 'Docs', 'schema' => 'blog', 'format' => 'markdown']);
	$this->container->get(ObjectSaver::class)->saveObject('builddocs', ['id' => 'one', 'title' => 'One', 'content' => "# Heading\n\nBody text."]);
	expect(is_file(collectionPath('builddocs') . 'one.md'))->toBeTrue();

	$this->builder->buildIndex('builddocs');

	$row = $this->index->database('builddocs')->get('one');
	expect($row['title'])->toBe('One');
	expect($row['content'])->toContain('Body text.');
	expect($row)->toBe($this->objects->fetchStored('builddocs', 'one'));
});

it('leaves out a file deleted while the build was reading, and reads again one changed meanwhile', function (): void {
	writeBuildThing('a', 'A');
	writeBuildThing('b', 'B');
	writeBuildThing('c', 'C');
	$acted = false;

	hookedIndexBuilder($this->container, function () use (&$acted): void {
		if ($acted) {
			return;
		}
		$acted = true;
		unlink(collectionPath('buildthings') . 'b.json');
		writeBuildThing('c', 'Changed', 0);
	})->buildIndex('buildthings');

	expect($this->index->database('buildthings')->ids())->toBe(['a', 'c']);
	expect($this->index->database('buildthings')->get('c')['name'])->toBe('Changed');
});

it('includes an object saved while the build was running', function (): void {
	writeBuildThing('a', 'A');
	writeBuildThing('b', 'B');
	writeBuildThing('c', 'C');
	$saver = $this->container->get(ObjectSaver::class);
	$saved = false;

	hookedIndexBuilder($this->container, function (string $collection, string $id) use ($saver, &$saved): void {
		if ($id === 'c' && !$saved) {
			$saved = true;
			$saver->saveObject('buildthings', ['id' => 'd', 'name' => 'D']);
		}
	})->buildIndex('buildthings');

	expect($this->index->database('buildthings')->ids())->toBe(['a', 'b', 'c', 'd']);
	expect($this->index->fetchIndex('buildthings')->objects->pluck('id')->all())->toBe(['a', 'b', 'c', 'd']);
});

it('skips a file it cannot read and reports its id', function (): void {
	writeBuildThing('a', 'A');
	file_put_contents(collectionPath('buildthings') . 'broken.json', '{not json');
	touch(collectionPath('buildthings') . 'broken.json', time() - 60);

	$this->builder->buildIndex('buildthings');

	expect($this->builder->lastSkippedIds())->toBe(['broken']);
	expect($this->index->database('buildthings')->ids())->toBe(['a']);
});

it('never lists a password, and keeps its hash in the row', function (): void {
	saveBuildSchema(
		$this->container,
		['password' => ['$ref' => 'https://www.totalcms.co/schemas/properties/password.json', 'field' => 'password']],
		['id', 'name', 'password'],
	);
	$this->container->get(ObjectSaver::class)->saveObject('buildthings', ['id' => 'a', 'name' => 'A', 'password' => 'secret-pass', 'password_confirm' => 'secret-pass']);

	$listing = $this->builder->buildIndex('buildthings')->objects->all();

	expect($listing)->toBe([['id' => 'a', 'name' => 'A']]);
	expect($this->index->database('buildthings')->get('a')['password'])->toStartWith('$2y$');
});

it('puts the collection\'s object count right', function (): void {
	writeBuildThing('a', 'A');
	writeBuildThing('b', 'B');

	$this->builder->buildIndex('buildthings');

	expect($this->container->get(CollectionRepository::class)->fetchCollection('buildthings')->totalObjects)->toBe(2);
});

it('does nothing on syncLayout when the table matches the schema', function (): void {
	writeBuildThing('a', 'A');
	$this->builder->buildIndex('buildthings');
	$before = $this->index->database('buildthings')->builtAt();
	$reads  = 0;

	hookedIndexBuilder($this->container, function () use (&$reads): void {
		$reads++;
	})->syncLayout('buildthings');

	expect($reads)->toBe(0);
	expect($this->index->database('buildthings')->builtAt())->toBe($before);
});

it('builds on syncLayout when there is no table', function (): void {
	writeBuildThing('a', 'A');

	$this->builder->syncLayout('buildthings');

	expect($this->index->isBuilt('buildthings'))->toBeTrue();
	expect($this->index->database('buildthings')->ids())->toBe(['a']);
});

it('adds a column on a schema change without reading any object', function (): void {
	writeBuildThing('a', 'A');
	$this->builder->buildIndex('buildthings');
	$reads = 0;

	saveBuildSchema($this->container, ['subtitle' => ['type' => 'string', 'field' => 'text']]);
	hookedIndexBuilder($this->container, function () use (&$reads): void {
		$reads++;
	})->syncLayout('buildthings');

	expect($reads)->toBe(0);
	expect($this->index->database('buildthings')->get('a'))->toHaveKey('subtitle');
});

it('rebuilds on syncLayout when a property changed kind', function (): void {
	file_put_contents(collectionPath('buildthings') . 'a.json', (string)json_encode(['id' => 'a', 'name' => 'A', 'tags' => 'one']));
	$this->builder->buildIndex('buildthings');
	expect($this->index->database('buildthings')->get('a')['tags'])->toBe('one');

	saveBuildSchema($this->container, ['tags' => ['$ref' => 'https://www.totalcms.co/schemas/properties/list.json', 'field' => 'list']]);

	expect($this->index->isBuilt('buildthings'))->toBeTrue();
	expect($this->index->database('buildthings')->get('a')['tags'])->toBe(['one']);
});

it('records when a build began reading the files', function (): void {
	writeBuildThing('a', 'A');
	$before = time();

	$this->builder->buildIndex('buildthings');

	expect($this->index->database('buildthings')->builtFrom())->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual(time());
});

it('skips a queued rebuild when a build that began after it was queued has finished', function (): void {
	// A job waits on the rebuild lock while a request builds the table;
	// building it again read every file a second time for nothing.
	writeBuildThing('a', 'A');
	$this->builder->buildIndex('buildthings');
	$queuedAt = $this->index->database('buildthings')->builtFrom() - 1;
	$reads    = 0;

	$built = hookedIndexBuilder($this->container, function () use (&$reads): void {
		$reads++;
	})->buildIndexQueuedAt('buildthings', $queuedAt);

	expect($built)->toBeFalse();
	expect($reads)->toBe(0);
});

it('runs a queued rebuild when the last build began in the second it was queued, or earlier', function (int $secondsEarlier): void {
	// The same second is not proof: that build may have read a file before
	// the change that queued the job.
	writeBuildThing('a', 'A');
	$this->builder->buildIndex('buildthings');
	$queuedAt = $this->index->database('buildthings')->builtFrom() + $secondsEarlier;
	writeBuildThing('b', 'B');

	$built = $this->builder->buildIndexQueuedAt('buildthings', $queuedAt);

	expect($built)->toBeTrue();
	expect($this->index->database('buildthings')->ids())->toBe(['a', 'b']);
	expect($this->builder->lastIndexedCount())->toBe(2);
})->with([0, 5]);

it('runs a queued rebuild for a table that was never built', function (): void {
	writeBuildThing('a', 'A');

	expect($this->builder->buildIndexQueuedAt('buildthings', time() - 60))->toBeTrue();
	expect($this->index->database('buildthings')->ids())->toBe(['a']);
});

it('does not build a collection again from inside its own build', function (): void {
	writeBuildThing('a', 'A');
	$nested  = null;
	$builder = null;
	$builder = hookedIndexBuilder($this->container, function () use (&$nested, &$builder): void {
		$nested = $builder->buildIndex('buildthings')->objects->all();
		$builder->syncLayout('buildthings');
	});

	$builder->buildIndex('buildthings');

	expect($nested)->toBe([]);
	expect($this->index->database('buildthings')->ids())->toBe(['a']);
});

it('refuses to build for a collection that does not exist', function (): void {
	$this->builder->buildIndex('no-such-collection');
})->throws(UnexpectedValueException::class);
