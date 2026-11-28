<?php

declare(strict_types=1);

use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Domain\Collection\Repository\CollectionRepository;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Schema\Service\SchemaSaver;

/*
 * A save writes its row under the collection's index lock, and reads nothing
 * from a cache to do it. Two saves at once used to each rewrite the whole
 * index and write over the other's change; a row write cannot, but the lock
 * and the "never from cache" rule are still what make that true.
 */

function removeConcurrencyCollection(): void
{
	if (is_dir(collectionPath('racenotes'))) {
		exec('/bin/rm -rf ' . escapeshellarg(collectionPath('racenotes')));
	}
}

/** @return list<string> */
function indexIdsOnDisk(): array
{
	return indexIdsOnDiskOf('racenotes');
}

/** Add a row and its file behind the repository's back, leaving its cache stale. */
function addEntryBehindTheCache(string $id): void
{
	$pdo = new PDO('sqlite:' . indexPath('racenotes'));
	$pdo->prepare('INSERT INTO objects ("id", "title") VALUES (?, ?)')->execute([$id, strtoupper($id)]);
	$pdo = null;
	file_put_contents(collectionPath('racenotes') . "{$id}.json", (string)json_encode(['id' => $id, 'title' => strtoupper($id)]));
}

beforeEach(function (): void {
	$this->setUpApp(bootstrap());
	$container = $this->app->getContainer();
	removeConcurrencyCollection();

	$container->get(SchemaSaver::class)->saveSchema([
		'id'         => 'racenote',
		'type'       => 'object',
		'properties' => [
			'id'    => ['type' => 'string', 'field' => 'id'],
			'title' => ['type' => 'string', 'field' => 'text'],
		],
		'index' => ['id', 'title'],
	]);
	$container->get(CollectionSaver::class)->saveCollection(['id' => 'racenotes', 'name' => 'Race Notes', 'schema' => 'racenote']);

	$saver = $container->get(ObjectSaver::class);
	foreach (['a', 'b'] as $id) {
		$saver->saveObject('racenotes', ['id' => $id, 'title' => strtoupper($id)]);
	}

	$this->builder = $container->get(IndexBuilder::class);
	$this->index   = $container->get(IndexRepository::class);
	// List the collection, as a request would: the first listing builds the
	// table, and the caches are warm from then on.
	expect($container->get(IndexReader::class)->fetchIndex('racenotes')->objects->count())->toBe(2);
	expect($container->get(IndexRepository::class)->fetchIndex('racenotes')?->objects->count())->toBe(2);
});

afterEach(function (): void {
	removeConcurrencyCollection();
});

test('a row write keeps a row written since the index was cached', function (): void {
	addEntryBehindTheCache('c');

	$this->index->putObject('racenotes', ['id' => 'd', 'title' => 'D']);

	expect(indexIdsOnDisk())->toBe(['a', 'b', 'c', 'd']);
});

test('a row removal keeps a row written since the index was cached', function (): void {
	addEntryBehindTheCache('c');

	$this->index->removeObject('racenotes', 'a');

	expect(indexIdsOnDisk())->toBe(['b', 'c']);
});

test('a row write waits for another process that holds the index lock', function (): void {
	[$proc, $pipes] = holdLockInChild($this->app->getContainer()->get(FileLock::class)->file('racenotes/.collection.db'), 1.0);

	$start = microtime(true);
	$this->index->putObject('racenotes', ['id' => 'd', 'title' => 'D']);
	$waited = microtime(true) - $start;

	fclose($pipes[1]);
	proc_close($proc);
	expect($waited)->toBeGreaterThan(0.8);
	expect(indexIdsOnDisk())->toBe(['a', 'b', 'd']);
});

test('a save waits for another process that holds the index lock', function (): void {
	[$proc, $pipes] = holdLockInChild($this->app->getContainer()->get(FileLock::class)->file('racenotes/.collection.db'), 1.0);

	$start = microtime(true);
	$this->app->getContainer()->get(ObjectSaver::class)->saveObject('racenotes', ['id' => 'd', 'title' => 'D']);
	$waited = microtime(true) - $start;

	fclose($pipes[1]);
	proc_close($proc);
	expect($waited)->toBeGreaterThan(0.8);
	expect(indexIdsOnDisk())->toBe(['a', 'b', 'd']);
});

test('a second rebuild waits for the one that holds the rebuild lock', function (): void {
	[$proc, $pipes] = holdLockInChild($this->app->getContainer()->get(FileLock::class)->file('racenotes/.collection.db.rebuild'), 1.0);

	$start = microtime(true);
	$this->builder->buildIndex('racenotes');
	$waited = microtime(true) - $start;

	fclose($pipes[1]);
	proc_close($proc);
	expect($waited)->toBeGreaterThan(0.8);
	expect(indexIdsOnDisk())->toBe(['a', 'b']);
});

test('a save does not wait for a rebuild that is reading files', function (): void {
	[$proc, $pipes] = holdLockInChild($this->app->getContainer()->get(FileLock::class)->file('racenotes/.collection.db.rebuild'), 1.0);

	$start = microtime(true);
	$this->app->getContainer()->get(ObjectSaver::class)->saveObject('racenotes', ['id' => 'd', 'title' => 'D']);
	$waited = microtime(true) - $start;

	fclose($pipes[1]);
	proc_close($proc);
	expect($waited)->toBeLessThan(0.5);
});

test('a rebuild waits for another process that holds the index lock', function (): void {
	[$proc, $pipes] = holdLockInChild($this->app->getContainer()->get(FileLock::class)->file('racenotes/.collection.db'), 1.0);

	$start = microtime(true);
	$this->builder->buildIndex('racenotes');
	$waited = microtime(true) - $start;

	fclose($pipes[1]);
	proc_close($proc);
	expect($waited)->toBeGreaterThan(0.8);
	expect(indexIdsOnDisk())->toEqualCanonicalizing(['a', 'b']);
});

test('a metadata change waits for another process that holds the meta lock', function (): void {
	$saver          = $this->app->getContainer()->get(CollectionSaver::class);
	$before         = json_decode((string)file_get_contents(collectionPath('racenotes') . '.meta.json'), true);
	[$proc, $pipes] = holdLockInChild($this->app->getContainer()->get(FileLock::class)->file('racenotes/.meta.json'), 1.0);

	$start = microtime(true);
	$saver->recordCreated('racenotes', true);
	$waited = microtime(true) - $start;

	fclose($pipes[1]);
	proc_close($proc);
	$after = json_decode((string)file_get_contents(collectionPath('racenotes') . '.meta.json'), true);
	expect($waited)->toBeGreaterThan(0.8);
	expect($after['totalObjects'])->toBe($before['totalObjects'] + 1);
});

test('collection.updated fires after the meta lock is released', function (): void {
	// Listeners can save to the same collection (an automation reading its
	// index triggers a rebuild that patches totalObjects). Fired under the
	// lock, that second save waited on the first forever.
	$container = $this->app->getContainer();
	$lockFile  = $container->get(FileLock::class)->file('racenotes/.meta.json');
	$seen      = [];
	$container->get(EventDispatcher::class)->listen(CoreEvent::COLLECTION_UPDATED, function () use ($lockFile, &$seen): void {
		$code   = sprintf('$h = fopen(%s, "c"); echo flock($h, LOCK_EX | LOCK_NB) ? "free" : "held";', var_export($lockFile, true));
		$seen[] = shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code));
	});

	$container->get(CollectionSaver::class)->recordCreated('racenotes', true);

	expect($seen)->not->toBeEmpty();
	expect(array_unique($seen))->toBe(['free']);
});

test('the recount after a rebuild sees a file written after the rebuild listed the folder', function (): void {
	// A rebuild used to patch totalObjects with the count it took when it
	// listed the files, wiping out a create that landed in between.
	$saver = $this->app->getContainer()->get(CollectionSaver::class);
	addEntryBehindTheCache('c');

	$saver->recountTotalObjects('racenotes');

	$meta = json_decode((string)file_get_contents(collectionPath('racenotes') . '.meta.json'), true);
	expect($meta['totalObjects'])->toBe(3);
});

test('a settings save cannot lower the lifetime count', function (): void {
	// updateCollection() used to write the caller's snapshot, undoing creates
	// committed since; a lower count reissues an ${oid} already in use.
	$saver    = $this->app->getContainer()->get(CollectionSaver::class);
	$snapshot = $this->app->getContainer()->get(CollectionRepository::class)->fetchCollection('racenotes');
	$saver->incrementCount('racenotes', 3);
	$counted = json_decode((string)file_get_contents(collectionPath('racenotes') . '.meta.json'), true)['count'];

	$saver->updateCollection('racenotes', array_merge($snapshot->toArray(), ['name' => 'Renamed']), $snapshot);

	$meta = json_decode((string)file_get_contents(collectionPath('racenotes') . '.meta.json'), true);
	expect($meta['name'])->toBe('Renamed');
	expect($meta['count'])->toBe($counted);
});
