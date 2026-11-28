<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\JobQueue\Service\JobQueuer;
use TotalCMS\Domain\Migration\Migration\SqliteIndexMigration;
use TotalCMS\Domain\Migration\Service\MigrationRunner;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Storage\StorageAdapterInterface;

/*
 * The update from a version that kept each collection's index in
 * .index.json. The old file is removed and a build is queued; a collection
 * read before its build has run builds on that read.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	$this->container = bootstrap()->getContainer();

	$this->container->get(SchemaSaver::class)->saveSchema([
		'id'         => 'oldthing',
		'type'       => 'object',
		'properties' => ['id' => ['type' => 'string', 'field' => 'id'], 'name' => ['type' => 'string', 'field' => 'text']],
		'index'      => ['id', 'name'],
	]);
	$collections = $this->container->get(CollectionSaver::class);
	$collections->saveCollection(['id' => 'oldthings', 'name' => 'Old Things', 'schema' => 'oldthing']);
	$collections->saveCollection(['id' => 'newthings', 'name' => 'New Things', 'schema' => 'oldthing']);

	// A site as the previous version left it: object files and an index file.
	foreach (['a' => 'A', 'b' => 'B'] as $id => $name) {
		file_put_contents(collectionPath('oldthings') . "{$id}.json", (string)json_encode(['id' => $id, 'name' => $name]));
	}
	$this->oldIndex = collectionPath('oldthings') . '.index.json';
	file_put_contents($this->oldIndex, (string)json_encode(['objects' => [['id' => 'a', 'name' => 'A'], ['id' => 'b', 'name' => 'B']]]));
	file_put_contents($this->oldIndex . '.lock', '');

	$this->queued = [];
	$queuer       = $this->createMock(JobQueuer::class);
	$queuer->method('queueBuildIndex')->willReturnCallback(function (string $collection): void {
		$this->queued[] = $collection;
	});

	$this->migration = new SqliteIndexMigration(
		$this->container->get(CollectionLister::class),
		$this->container->get(StorageAdapterInterface::class),
		$queuer,
		new NullLogger(),
	);
});

it('removes each collection\'s .index.json and queues a build', function (): void {
	$touched = $this->migration->run();

	expect(file_exists($this->oldIndex))->toBeFalse();
	expect(glob(cmsDataDir() . '*/.index.json'))->toBe([]);
	expect($this->queued)->toContain('oldthings')->not->toContain('newthings');
	expect($touched)->toBe(count($this->queued));
});

it('leaves the old lock file where it is', function (): void {
	// A lock file is never deleted: a process waiting on it would be handed
	// a different lock from the one the holder has.
	$this->migration->run();

	expect(file_exists($this->oldIndex . '.lock'))->toBeTrue();
});

it('lists the collection again on the first read, before the queued build has run', function (): void {
	$this->migration->run();

	expect($this->container->get(IndexReader::class)->fetchIndex('oldthings')->objects->all())
		->toBe([['id' => 'a', 'name' => 'A'], ['id' => 'b', 'name' => 'B']]);
	expect($this->container->get(IndexRepository::class)->isBuilt('oldthings'))->toBeTrue();
});

it('touches nothing on a second run', function (): void {
	$this->migration->run();
	$this->queued = [];

	expect($this->migration->run())->toBe(0);
	expect($this->queued)->toBe([]);
});

it('is one of the migrations an update runs', function (): void {
	$ids = array_map(
		static fn (TotalCMS\Domain\Migration\Contract\MigrationInterface $migration): string => $migration->id(),
		(new ReflectionProperty(MigrationRunner::class, 'migrations'))->getValue($this->container->get(MigrationRunner::class)),
	);

	expect($ids)->toContain('sqlite-index');
	expect($this->migration->id())->toBe('sqlite-index');
	expect($this->migration->description())->not->toBe('');
});
