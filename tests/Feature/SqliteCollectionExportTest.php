<?php

declare(strict_types=1);

use TotalCMS\Domain\Backup\Service\BackupStore;
use TotalCMS\Domain\Backup\Service\ObjectRestorer;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Export\Service\ObjectZipper;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\JumpStart\Service\JumpStartExporter;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Schema\Service\SchemaSaver;

/*
 * A sqlite collection has no object files, and everything that used to pick
 * up an object's file has to get the object another way: its history, a zip
 * of it, an export of the site. They all still work, and what they produce
 * is JSON, as for any collection.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();

	$this->c->get(SchemaSaver::class)->saveSchema([
		'id'         => 'ledgerline',
		'type'       => 'object',
		'properties' => [
			'id'     => ['type' => 'string', 'field' => 'id'],
			'title'  => ['type' => 'string', 'field' => 'text'],
			'amount' => ['type' => 'number', 'field' => 'number'],
			'tags'   => ['$ref' => 'https://www.totalcms.co/schemas/properties/list.json', 'field' => 'list'],
		],
		'index' => ['id', 'title'],
	]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'ledger', 'name' => 'Ledger', 'schema' => 'ledgerline', 'format' => 'sqlite']);

	$this->saver   = $this->c->get(ObjectSaver::class);
	$this->updater = $this->c->get(ObjectUpdater::class);
	$this->fetcher = $this->c->get(ObjectFetcher::class);
	$this->backups = $this->c->get(BackupStore::class);

	$this->saver->saveObject('ledger', ['id' => 'a', 'title' => 'First', 'amount' => 1.5, 'tags' => ['x']]);
});

it('snapshots a sqlite object before an update, and restores it', function (): void {
	$this->updater->updateObject('ledger', 'a', ['id' => 'a', 'title' => 'Second', 'amount' => 2.5, 'tags' => ['y']]);
	$this->updater->updateObject('ledger', 'a', ['id' => 'a', 'title' => 'Third', 'amount' => 3.5, 'tags' => ['z']]);

	$snapshots = $this->backups->listObjectSnapshots('ledger', 'a');
	expect($snapshots)->toHaveCount(2);

	// The oldest snapshot holds the first values.
	$files  = array_column($snapshots, 'file');
	$oldest = null;
	foreach ($files as $file) {
		$data = json_decode((string)$this->backups->readObjectSnapshot('ledger', 'a', $file), true);
		if (($data['title'] ?? '') === 'First') {
			$oldest = $file;
		}
	}
	expect($oldest)->not->toBeNull();

	$this->c->get(ObjectRestorer::class)->restore('ledger', 'a', $oldest);

	$restored = $this->fetcher->fetchObject('ledger', 'a')->toArray();
	expect($restored['title'])->toBe('First')->and($restored['amount'])->toBe(1.5)->and($restored['tags'])->toBe(['x']);
	expect(glob(collectionPath('ledger') . '*.json'))->toBe([]);
});

it('snapshots a sqlite object from its row when asked to back it up by id', function (): void {
	// The path an import takes before it overwrites an object: there is no
	// file to copy, so the row is what gets kept.
	$this->backups->backupObject('ledger', 'a');

	$snapshots = $this->backups->listObjectSnapshots('ledger', 'a');
	expect($snapshots)->toHaveCount(1);
	$data = json_decode((string)$this->backups->readObjectSnapshot('ledger', 'a', $snapshots[0]['file']), true);
	expect($data)->toBe(['id' => 'a', 'title' => 'First', 'amount' => 1.5, 'tags' => ['x']]);

	// An object that is not there has nothing to keep.
	$this->backups->backupObject('ledger', 'nope');
	expect($this->backups->listObjectSnapshots('ledger', 'nope'))->toBe([]);
});

it('keeps a deleted sqlite object in its history and restores it', function (): void {
	$this->c->get(ObjectRemover::class)->deleteObject('ledger', 'a');
	expect($this->c->get(IndexRepository::class)->hasObject('ledger', 'a'))->toBeFalse();

	expect($this->backups->listObjectIds('ledger'))->toContain('a');
	$latest = $this->backups->latestObjectSnapshot('ledger', 'a');
	expect($latest)->not->toBeNull();

	$this->c->get(ObjectRestorer::class)->restore('ledger', 'a', (string)$latest);

	expect($this->fetcher->fetchObject('ledger', 'a')->toArray()['title'])->toBe('First');
	expect($this->c->get(IndexRepository::class)->database('ledger')->ids())->toBe(['a']);
});

it('puts {id}.json and the object\'s files in an object zip', function (): void {
	mkdir(objectFilesPath('ledger', 'a') . '/image', 0755, true);
	file_put_contents(objectFilesPath('ledger', 'a') . '/image/photo.jpg', 'jpg');

	$path = $this->c->get(ObjectZipper::class)->createObjectZip('ledger', 'a');

	$zip = new ZipArchive();
	expect($zip->open($path))->toBeTrue();
	$names = [];
	for ($i = 0; $i < $zip->numFiles; $i++) {
		$names[] = $zip->getNameIndex($i);
	}
	expect($names)->toContain('a.json')->toContain('a/image/photo.jpg');
	expect(json_decode((string)$zip->getFromName('a.json'), true))->toBe(['id' => 'a', 'title' => 'First', 'amount' => 1.5, 'tags' => ['x']]);
	$zip->close();
	unlink($path);

	expect(fn () => $this->c->get(ObjectZipper::class)->createObjectZip('ledger', 'nope'))->toThrow(RuntimeException::class);
});

it('exports and imports a sqlite collection through JumpStart with every object intact', function (): void {
	$this->saver->saveObject('ledger', ['id' => 'b', 'title' => 'Other', 'amount' => 9.0, 'tags' => []]);
	$before = [
		$this->fetcher->fetchObject('ledger', 'a')->toArray(),
		$this->fetcher->fetchObject('ledger', 'b')->toArray(),
	];

	$export  = $this->c->get(JumpStartExporter::class)->exportCurrentData();
	$objects = array_values(array_filter($export->objects, static fn (array $object): bool => ($object['collection'] ?? '') === 'ledger'));
	expect($objects)->toHaveCount(2);

	// Wipe the collection's objects, then bring them back from the export.
	$remover = $this->c->get(ObjectRemover::class);
	$remover->deleteObject('ledger', 'a');
	$remover->deleteObject('ledger', 'b');
	expect($this->c->get(IndexRepository::class)->database('ledger')->ids())->toBe([]);

	$this->c->get(JumpStartImporter::class)->importFromDefinition(['objects' => $objects], upsert: true);

	expect($this->fetcher->fetchObject('ledger', 'a')->toArray())->toBe($before[0]);
	expect($this->fetcher->fetchObject('ledger', 'b')->toArray())->toBe($before[1]);
	expect($this->c->get(CollectionFetcher::class)->fetchCollection('ledger')->format)->toBe('sqlite');
	expect(glob(collectionPath('ledger') . '*.json'))->toBe([]);
});
