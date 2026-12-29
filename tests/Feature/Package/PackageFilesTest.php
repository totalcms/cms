<?php

declare(strict_types=1);

use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackagePreview;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Support\Config;

// A JumpStart's JSON carries no binaries. A package zip does: its `files`
// list names the images and files under `files/`, and each goes on the
// object the package added, the way an upload in the admin would.

beforeAll(function (): void {
	recursiveDelete(cmsDataDir());
});

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$container       = $this->app->getContainer();
	$this->installer = $container->get(PackageInstaller::class);
	$this->objects   = $container->get(ObjectFetcher::class);
	$this->photo     = (string)file_get_contents(__DIR__ . '/../../test-data/test-image.jpg');
});

afterEach(function (): void {
	cleanPackageFixtures();
});

/**
 * A package that adds one collection with the media fields, and the objects given.
 *
 * @param list<string>              $objectIds
 * @param list<array<string,mixed>> $fileList
 * @param array<string,string>      $files
 */
function mediaPackage(string $collection, array $objectIds, array $fileList, array $files): string
{
	return jumpStartPackage([
		'schemas'     => [packageMediaSchema($collection)],
		'collections' => ['custom' => [packageCollection($collection, $collection)]],
		'objects'     => array_map(static fn (string $id): array => ['collection' => $collection, 'id' => $id, 'data' => ['id' => $id, 'title' => ucfirst($id)]], $objectIds),
		'files'       => $fileList,
	], ['id' => 'acme/' . $collection, 'name' => 'Media Kit'], $files);
}

/** @return list<array{type: string, id: string, state: string, note: string}> */
function fileItems(PackagePreview $preview): array
{
	return array_values(array_filter($preview->items, static fn (array $item): bool => $item['type'] === 'files'));
}

it('puts an image, a gallery, a file and a depot file on the object the package adds', function (): void {
	$zip = mediaPackage('pkgfiles-menu', ['latte'], [
		['collection' => 'pkgfiles-menu', 'id' => 'latte', 'property' => 'image', 'file' => 'files/latte.jpg', 'meta' => ['alt' => 'A latte', 'size' => 1, 'credit' => ['author' => 'Nadin', 'authorUrl' => 'javascript:alert(1)']]],
		['collection' => 'pkgfiles-menu', 'id' => 'latte', 'property' => 'gallery', 'file' => 'files/gallery/one.jpg'],
		['collection' => 'pkgfiles-menu', 'id' => 'latte', 'property' => 'gallery', 'file' => 'files/gallery/two.jpg', 'meta' => ['alt' => 'Second']],
		['collection' => 'pkgfiles-menu', 'id' => 'latte', 'property' => 'file', 'file' => 'files/menu.txt'],
		['collection' => 'pkgfiles-menu', 'id' => 'latte', 'property' => 'depot', 'file' => 'files/docs/allergens.txt', 'folder' => 'guides'],
	], [
		'files/latte.jpg'          => $this->photo,
		'files/gallery/one.jpg'    => $this->photo,
		'files/gallery/two.jpg'    => $this->photo,
		'files/menu.txt'           => 'Latte 4.50',
		'files/docs/allergens.txt' => 'Milk',
	]);

	$preview = $this->installer->preview($zip);
	expect(fileItems($preview))->toHaveCount(1);
	expect(fileItems($preview)[0])->toMatchArray(['id' => 'pkgfiles-menu', 'state' => 'new']);
	expect(fileItems($preview)[0]['note'])->toStartWith('5 images and files, ');
	expect($preview->needsTrust())->toBeFalse();

	$result = $this->installer->install($zip);
	$latte  = $this->objects->fetchObject('pkgfiles-menu', 'latte')->toArray();

	expect($result->succeeded())->toBeTrue();
	expect($result->import->data['summary']['files_attached'])->toBe(5);

	// The image is stored as an upload is: its own data is read from the
	// bytes, and only the descriptive keys of `meta` are taken.
	expect($latte['image'])->toMatchArray(['name' => 'latte.jpg', 'alt' => 'A latte']);
	expect($latte['image']['size'])->toBe(strlen($this->photo));
	expect($latte['image']['credit'])->toBe(['author' => 'Nadin']);
	expect(array_column($latte['gallery'], 'name'))->toBe(['one.jpg', 'two.jpg']);
	expect($latte['gallery'][1]['alt'])->toBe('Second');
	expect($latte['file']['name'])->toBe('menu.txt');
	expect(json_encode($latte['depot']))->toContain('allergens.txt')->toContain('guides');

	$stored = $this->app->getContainer()->get(Config::class)->datadir . '/pkgfiles-menu/latte/image/latte.jpg';
	expect(is_file($stored))->toBeTrue();
	expect(glob($this->app->getContainer()->get(Config::class)->tmpdir . '/jumpstart-files/*'))->toBe([]);
});

it('leaves the files of an object the site already has', function (): void {
	$this->installer->install(mediaPackage('pkgfiles-keep', ['mocha'], [], []));
	expect($this->objects->fetchObject('pkgfiles-keep', 'mocha')->toArray()['image']['name'] ?? '')->toBe('');

	$zip = mediaPackage('pkgfiles-keep', ['mocha', 'cortado'], [
		['collection' => 'pkgfiles-keep', 'id' => 'mocha', 'property' => 'image', 'file' => 'files/mocha.jpg'],
		['collection' => 'pkgfiles-keep', 'id' => 'cortado', 'property' => 'image', 'file' => 'files/cortado.jpg'],
		// Not an object of this package at all.
		['collection' => 'pkgfiles-keep', 'id' => 'stranger', 'property' => 'image', 'file' => 'files/cortado.jpg'],
	], ['files/mocha.jpg' => $this->photo, 'files/cortado.jpg' => $this->photo]);

	expect(fileItems($this->installer->preview($zip))[0]['note'])->toStartWith('1 image or file, ');

	$result = $this->installer->install($zip);

	expect($result->succeeded())->toBeTrue();
	expect($this->objects->fetchObject('pkgfiles-keep', 'mocha')->toArray()['image']['name'] ?? '')->toBe('');
	expect($this->objects->fetchObject('pkgfiles-keep', 'cortado')->toArray()['image']['name'])->toBe('cortado.jpg');
	expect($this->objects->existsObject('pkgfiles-keep', 'stranger'))->toBeFalse();
});

it('leaves out a file of a kind the site refuses, and says so first', function (): void {
	$zip = mediaPackage('pkgfiles-refuse', ['shell'], [
		['collection' => 'pkgfiles-refuse', 'id' => 'shell', 'property' => 'file', 'file' => 'files/run.php'],
		['collection' => 'pkgfiles-refuse', 'id' => 'shell', 'property' => 'depot', 'file' => 'files/readme.txt'],
	], ['files/run.php' => '<?php echo 1;', 'files/readme.txt' => 'hello']);

	$items = fileItems($this->installer->preview($zip));
	expect(array_column($items, 'state'))->toBe(['new', 'refused']);
	expect($items[1]['note'])->toContain('1 left out');

	$result = $this->installer->install($zip);
	$shell  = $this->objects->fetchObject('pkgfiles-refuse', 'shell')->toArray();

	expect($result->succeeded())->toBeTrue();
	expect($shell['file']['name'] ?? '')->toBe('');
	expect(json_encode($shell['depot']))->toContain('readme.txt');
});

it('reaches no file outside the files folder', function (string $path): void {
	$zip = mediaPackage('pkgfiles-paths', ['one'], [
		['collection' => 'pkgfiles-paths', 'id' => 'one', 'property' => 'file', 'file' => $path],
	], ['files/ok.txt' => 'ok', 'secret.txt' => 'secret']);

	$preview = $this->installer->preview($zip);
	expect(fileItems($preview))->toBe([]);
	expect(implode(' ', $preview->warnings))->toContain('could not be read');

	$this->installer->install($zip);
	expect($this->objects->fetchObject('pkgfiles-paths', 'one')->toArray()['file']['name'] ?? '')->toBe('');
})->with([
	'beside the definition' => ['secret.txt'],
	'the definition itself' => ['jumpstart.json'],
	'up and out'            => ['files/../secret.txt'],
	'absolute'              => ['/etc/passwd'],
	'a folder'              => ['files/'],
]);

it('warns about a listed file the package does not hold, and installs the rest', function (): void {
	$zip = mediaPackage('pkgfiles-missing', ['one'], [
		['collection' => 'pkgfiles-missing', 'id' => 'one', 'property' => 'image', 'file' => 'files/gone.jpg'],
		['collection' => 'pkgfiles-missing', 'id' => 'one', 'property' => 'file', 'file' => 'files/here.txt'],
	], ['files/here.txt' => 'here']);

	$preview = $this->installer->preview($zip);
	expect(implode(' ', $preview->warnings))->toContain('1 image or file that is not in it');

	$result = $this->installer->install($zip);

	expect($result->succeeded())->toBeTrue();
	expect($this->objects->fetchObject('pkgfiles-missing', 'one')->toArray()['file']['name'])->toBe('here.txt');
});

it('reads the files of a package zipped as a folder', function (): void {
	$collection = 'pkgfiles-folder';
	$zip        = buildTestZip([
		'kit/manifest.json'   => json_encode(['format' => 1, 'name' => 'Folder Kit']),
		'kit/jumpstart.json'  => json_encode([
			'schemas'     => [packageMediaSchema($collection)],
			'collections' => ['custom' => [packageCollection($collection, $collection)]],
			'objects'     => [['collection' => $collection, 'id' => 'one', 'data' => ['id' => 'one', 'title' => 'One']]],
			'files'       => [['collection' => $collection, 'id' => 'one', 'property' => 'image', 'file' => 'files/one.jpg']],
		]),
		'kit/files/one.jpg'   => $this->photo,
	], 'tcms-package');

	expect($this->installer->install($zip)->succeeded())->toBeTrue();
	expect($this->objects->fetchObject($collection, 'one')->toArray()['image']['name'])->toBe('one.jpg');
});

it('says a JumpStart file on its own does not carry its files', function (): void {
	$dir = tcmsTestTempDir('tcms-package');
	mkdir($dir, 0755, true);
	$file = $dir . '/kit.json';
	file_put_contents($file, json_encode([
		'schemas'     => [packageMediaSchema('pkgfiles-bare')],
		'collections' => ['custom' => [packageCollection('pkgfiles-bare', 'pkgfiles-bare')]],
		'objects'     => [['collection' => 'pkgfiles-bare', 'id' => 'one', 'data' => ['id' => 'one', 'title' => 'One']]],
		'files'       => [['collection' => 'pkgfiles-bare', 'id' => 'one', 'property' => 'image', 'file' => 'files/one.jpg']],
	]));
	// A file lying beside it is not the package's to take.
	mkdir($dir . '/files');
	file_put_contents($dir . '/files/one.jpg', $this->photo);

	$preview = $this->installer->preview($file);
	expect(implode(' ', $preview->warnings))->toContain('does not carry them');

	expect($this->installer->install($file)->succeeded())->toBeTrue();
	expect($this->objects->fetchObject('pkgfiles-bare', 'one')->toArray()['image']['name'] ?? '')->toBe('');
});

it('refuses a package that lists more files than a package may bring', function (): void {
	$list = array_fill(0, 2001, ['collection' => 'pkgfiles-many', 'id' => 'one', 'property' => 'gallery', 'file' => 'files/a.jpg']);

	expect(fn () => $this->installer->preview(mediaPackage('pkgfiles-many', ['one'], $list, ['files/a.jpg' => 'x'])))
		->toThrow(PackageException::class, 'a package may bring 2000');
	expect($this->app->getContainer()->get(SchemaFetcher::class)->schemaExists('pkgfiles-many'))->toBeFalse();
});

it('reports each collection once, after its files are on', function (): void {
	$seen = [];
	$this->app->getContainer()->get(EventDispatcher::class)->listen(CoreEvent::IMPORT_COMPLETED, function (array $payload) use (&$seen): void {
		$seen[] = [
			'collection' => $payload['collection'],
			'image'      => $this->objects->fetchObject($payload['collection'], 'one')->toArray()['image']['name'] ?? null,
		];
	});
	$updates = 0;
	$this->app->getContainer()->get(EventDispatcher::class)->listen(CoreEvent::OBJECT_UPDATED, function () use (&$updates): void {
		$updates++;
	});

	$this->installer->install(mediaPackage('pkgfiles-events', ['one'], [
		['collection' => 'pkgfiles-events', 'id' => 'one', 'property' => 'image', 'file' => 'files/one.jpg', 'meta' => ['alt' => 'One']],
	], ['files/one.jpg' => $this->photo]));

	expect($seen)->toBe([['collection' => 'pkgfiles-events', 'image' => 'one.jpg']]);
	expect($updates)->toBe(0);
});
