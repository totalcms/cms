<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Migration\Migration\RetireSidecarLocksMigration;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Support\Config;

/*
 * Lock files used to sit beside the file they guarded. They are all under
 * .system/locks now, so the old ones lock nothing: this removes them, and
 * nothing else.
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
	$this->container->get(CollectionSaver::class)->saveCollection(['id' => 'oldthings', 'name' => 'Old Things', 'schema' => 'oldthing']);

	$this->file = static function (string $relative, string $contents = ''): string {
		$path = cmsDataDir() . $relative;
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0755, true);
		}
		file_put_contents($path, $contents);

		return $path;
	};

	$this->migration = new RetireSidecarLocksMigration(
		$this->container->get(CollectionLister::class),
		$this->container->get(Config::class)->datadir,
		new NullLogger(),
	);
});

it('removes the lock files an older version left beside what they guarded', function (): void {
	$old = array_map($this->file, [
		'oldthings/.meta.json.lock',
		'oldthings/.index.json.lock',
		'oldthings/.create.lock',
		'.system/apikeys.json.lock',
		'.system/extension-data/acme/shop/counts.json.lock',
		'.system/.processJobs.lock',
		'.system/.processAutomations.lock',
	]);

	expect($this->migration->run())->toBe(count($old));
	foreach ($old as $path) {
		expect(file_exists($path))->toBeFalse($path);
	}
	// Nothing left to do the second time.
	expect($this->migration->run())->toBe(0);
});

it('leaves every lock that is still one, and everything that is not a lock', function (): void {
	$kept = array_map($this->file, [
		// Where locks are kept now.
		'.system/locks/oldthings/.meta.json.lock',
		'.system/locks/system/apikeys.json.lock',
		// ImageWorks holds these while it renders.
		'.system/imageworks-slots/slot-1.lock',
		// A file somebody uploaded.
		'oldthings/a/files/composer.lock',
		'oldthings/notes.lock',
	]);
	$meta = cmsDataDir() . 'oldthings/.meta.json';

	expect($this->migration->run())->toBe(0);
	foreach ([...$kept, $meta] as $path) {
		expect(file_exists($path))->toBeTrue($path);
	}
});
