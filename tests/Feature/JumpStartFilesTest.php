<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\UploadedFile;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\Action\Import\ImportJumpStartAction;
use TotalCMS\CLI\Command\JumpStartExportCommand;
use TotalCMS\CLI\Command\JumpStartImportCommand;
use TotalCMS\Domain\Collection\Service\CollectionRemover;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Data\JumpStartExportOptions;
use TotalCMS\Domain\JumpStart\Service\Export\JumpStartArchive;
use TotalCMS\Domain\JumpStart\Service\Import\FileSource;
use TotalCMS\Domain\JumpStart\Service\JumpStartExporter;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;
use TotalCMS\Domain\Schema\Service\SchemaRemover;
use TotalCMS\Support\Config;
use TotalCMS\TotalCMS;

use function TotalCMS\Slim\Pest\get;

// A JumpStart export can bring the images and files of its objects, as a
// zip, and a JumpStart import reads that zip back. Secrets stay home at every
// depth, with or without files.

beforeAll(function (): void {
	recursiveDelete(cmsDataDir());
});

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$container       = $this->app->getContainer();
	$this->exporter  = $container->get(JumpStartExporter::class);
	$this->importer  = $container->get(JumpStartImporter::class);
	$this->archive   = $container->get(JumpStartArchive::class);
	$this->objects   = $container->get(ObjectFetcher::class);
	$this->datadir   = $container->get(Config::class)->datadir;
	$this->photo     = (string)file_get_contents(__DIR__ . '/../test-data/test-image.jpg');
	$this->made      = [];

	// Take a menu off the site, objects and files too (deleting a collection
	// keeps its data folder), so an import has somewhere to put it back.
	$this->forget = function (string $id) use ($container): void {
		$container->get(CollectionRemover::class)->deleteCollection($id);
		recursiveDelete($this->datadir . '/' . $id);
		$this->objects->clearCollectionCache($id);
		foreach ([$id, "{$id}-badge", "{$id}-base"] as $schema) {
			$container->get(SchemaRemover::class)->deleteSchema($schema);
		}
	};
	$this->only = static fn (string $id, bool $files = false): JumpStartExportOptions => new JumpStartExportOptions(
		schemaFilter: [$id, "{$id}-badge", "{$id}-base"],
		collectionFilter: [$id],
		objectFilter: [$id],
		templateFilter: [],
		files: $files,
	);
});

afterEach(function (): void {
	foreach ($this->made as $file) {
		@unlink($file);
	}
	cleanPackageFixtures();
});

it('keeps passwords and secrets out of an export, inside a card too', function (): void {
	buildShareMenu($this->app->getContainer()->get(PackageInstaller::class), $this->photo, 'js-secrets');

	$data  = $this->exporter->exportCurrentData(($this->only)('js-secrets'));
	$latte = $data->objects[0];

	expect($latte)->toMatchArray(['collection' => 'js-secrets', 'id' => 'latte']);
	expect($latte['data'])->toMatchArray(['title' => 'Latte', 'origin' => 'Italy']);
	expect($latte['data']['badge'])->toBe(['label' => 'Gold']);
	foreach (['id', 'apikey', 'image', 'gallery', 'depot'] as $key) {
		expect($latte['data'])->not->toHaveKey($key);
	}
	expect($data->toJson())->not->toContain('top-secret')->not->toContain('card-secret');

	// Without files asked for, none are listed and the JSON has no `files` key.
	expect($data->media)->toBe([]);
	expect($data->toArray())->not->toHaveKey('files');
});

it('writes the export and its images and files into one zip', function (): void {
	buildShareMenu($this->app->getContainer()->get(PackageInstaller::class), $this->photo, 'js-zip');

	$zip          = $this->archive->write($this->exporter->exportCurrentData(($this->only)('js-zip', true)));
	$this->made[] = $zip->path;
	$read         = readShare($zip->path);

	expect([$zip->files, $zip->bytes, $zip->notes])->toBe([5, 4 * strlen($this->photo) + 4, []]);
	// A JumpStart of your own has no manifest: that is for a package in the store.
	expect($read['names'])->toBe([
		'files/js-zip/latte/badge/icon/icon.jpg',
		'files/js-zip/latte/depot/guides/allergens.txt',
		'files/js-zip/latte/gallery/one.jpg',
		'files/js-zip/latte/gallery/two.jpg',
		'files/js-zip/latte/image/latte.jpg',
		'jumpstart.json',
	]);
	expect(array_column($read['jumpstart']['files'], 'file'))->toBe([
		'files/js-zip/latte/image/latte.jpg',
		'files/js-zip/latte/gallery/one.jpg',
		'files/js-zip/latte/gallery/two.jpg',
		'files/js-zip/latte/depot/guides/allergens.txt',
		'files/js-zip/latte/badge/icon/icon.jpg',
	]);
	expect($read['jumpstart']['files'][0]['meta'])->toBe(['alt' => 'A latte', 'credit' => ['author' => 'Nadin']]);
	expect($read['jumpstart']['collections']['custom'][0]['id'])->toBe('js-zip');
	expect((string)json_encode($read['jumpstart']))->not->toContain('top-secret')->not->toContain('card-secret');
});

it('puts the objects back with their images and files when the zip is imported', function (): void {
	buildShareMenu($this->app->getContainer()->get(PackageInstaller::class), $this->photo, 'js-round');

	$zip          = $this->archive->write($this->exporter->exportCurrentData(($this->only)('js-round', true)));
	$this->made[] = $zip->path;
	($this->forget)('js-round');

	$result = $this->importer->importFromFile($zip->path);
	$back   = $this->objects->fetchObject('js-round', 'latte')->toArray();

	expect($result->data['errors'])->toBe([]);
	expect($result->data['summary']['files_attached'])->toBe(5);
	expect($back)->toMatchArray(['title' => 'Latte', 'origin' => 'Italy']);
	expect($back['image'])->toMatchArray(['name' => 'latte.jpg', 'alt' => 'A latte']);
	expect(array_column($back['gallery'], 'name'))->toBe(['one.jpg', 'two.jpg']);
	expect($back['badge']['label'])->toBe('Gold');
	expect($back['badge']['icon']['name'])->toBe('icon.jpg');
	expect(is_file($this->datadir . '/js-round/latte/depot/guides/allergens.txt'))->toBeTrue();
});

it('downloads a zip from the export page when images and files are ticked', function (): void {
	buildShareMenu($this->app->getContainer()->get(PackageInstaller::class), $this->photo, 'js-api');

	$query    = 'configured=1&collections[]=js-api&schemas[]=js-api&include[]=objects&include[]=files';
	$response = get('/api/export/jumpstart?' . $query);

	expect($response->getStatusCode())->toBe(200);
	expect($response->getHeaderLine('Content-Type'))->toBe('application/zip');
	expect($response->getHeaderLine('Content-Disposition'))->toMatch('/filename=".*\.zip"/');

	$path = sys_get_temp_dir() . '/tcms-package-js-api-' . getmypid() . '-' . uniqid() . '.zip';
	file_put_contents($path, (string)$response->getBody());
	$this->made[] = $path;
	expect(readShare($path)['names'])->toContain('jumpstart.json')->toContain('files/js-api/latte/image/latte.jpg');
});

it('exports plain JSON when files are ticked without the objects they belong to', function (): void {
	buildShareMenu($this->app->getContainer()->get(PackageInstaller::class), $this->photo, 'js-plain');

	$plain = get('/api/export/jumpstart?configured=1&collections[]=js-plain&include[]=files');

	expect($plain->getHeaderLine('Content-Type'))->toBe('application/json');
	expect(json_decode((string)$plain->getBody(), true))->toHaveKey('objects', [])->not->toHaveKey('files');
});

it('imports an uploaded zip, files included, and removes the upload afterwards', function (): void {
	buildShareMenu($this->app->getContainer()->get(PackageInstaller::class), $this->photo, 'js-upload');

	$zip = $this->archive->write($this->exporter->exportCurrentData(($this->only)('js-upload', true)));
	($this->forget)('js-upload');

	$before  = glob(sys_get_temp_dir() . '/jumpstart-upload-*') ?: [];
	$request = (new Psr17Factory())->createServerRequest('POST', '/api/import/jumpstart')
		->withUploadedFiles(['jumpstart' => new UploadedFile($zip->path, (int)filesize($zip->path), UPLOAD_ERR_OK, 'menu.zip', 'application/zip')]);

	$response = $this->app->getContainer()->get(ImportJumpStartAction::class)($request, new Response());
	$body     = json_decode((string)$response->getBody(), true);

	expect($body['errors'])->toBe([]);
	expect($body['summary']['files_attached'])->toBe(5);
	expect($this->objects->fetchObject('js-upload', 'latte')->toArray()['image']['name'])->toBe('latte.jpg');
	expect(glob(sys_get_temp_dir() . '/jumpstart-upload-*') ?: [])->toBe($before);
});

it('refuses an uploaded zip that is not a JumpStart', function (): void {
	$path = sys_get_temp_dir() . '/tcms-package-js-bad-' . getmypid() . '-' . uniqid() . '.zip';
	$zip  = new ZipArchive();
	$zip->open($path, ZipArchive::CREATE);
	$zip->addFromString('readme.txt', 'nothing here');
	$zip->close();

	$request = (new Psr17Factory())->createServerRequest('POST', '/api/import/jumpstart')
		->withUploadedFiles(['jumpstart' => new UploadedFile($path, (int)filesize($path), UPLOAD_ERR_OK, 'other.zip', 'application/zip')]);

	expect(fn () => $this->app->getContainer()->get(ImportJumpStartAction::class)($request, new Response()))
		->toThrow(Slim\Exception\HttpBadRequestException::class, 'no jumpstart.json');
});

it('exports and imports a zip from the command line', function (): void {
	buildShareMenu($this->app->getContainer()->get(PackageInstaller::class), $this->photo, 'js-cli');

	$totalcms = $this->createStub(TotalCMS::class);
	$totalcms->method('container')->willReturn($this->app->getContainer());
	$totalcms->method('jumpStartExporter')->willReturn($this->exporter);
	$totalcms->method('jumpStartImporter')->willReturn($this->importer);
	$console = new Application();
	$console->addCommand(new JumpStartExportCommand($totalcms));
	$console->addCommand(new JumpStartImportCommand($totalcms));

	$path         = sys_get_temp_dir() . '/tcms-package-js-cli-' . getmypid() . '-' . uniqid() . '.zip';
	$this->made[] = $path;
	$export       = new CommandTester($console->find('jumpstart:export'));
	$export->execute(['--files' => true, '--output' => $path, '--json' => true]);
	$summary = json_decode($export->getDisplay(), true);

	expect($summary['success'])->toBeTrue();
	// The whole site is exported, so at least the menu's five files are in it.
	expect($summary['files'])->toBeGreaterThanOrEqual(5);
	expect(readShare($path)['names'])->toContain('files/js-cli/latte/image/latte.jpg');

	($this->forget)('js-cli');
	$import = new CommandTester($console->find('jumpstart:import'));
	$import->execute(['file' => $path, '--json' => true]);

	expect($this->objects->fetchObject('js-cli', 'latte')->toArray()['image']['name'])->toBe('latte.jpg');
});

it('holds an uploaded zip to the file limit, and the command line to none', function (): void {
	$files = [];
	for ($i = 0; $i < 2001; $i++) {
		$files[] = ['collection' => 'nowhere', 'id' => 'none', 'property' => 'image', 'file' => "files/{$i}.jpg"];
	}
	$source = new class() implements FileSource {
		public function size(string $path): ?int
		{
			return null;
		}

		public function copyTo(string $path, string $target): bool
		{
			return false;
		}
	};

	$limited = $this->importer->importFromDefinition(['files' => $files], false, ImportTrust::None, $source);
	expect(implode("\n", $limited->data['errors']))->toContain('the limit is 2000');

	$trusted = $this->importer->importFromDefinition(['files' => $files], false, ImportTrust::WholeSite, $source);
	expect(implode("\n", $trusted->data['errors']))->not->toContain('the limit is 2000');
});

it('tells a zip by what the upload holds, not by its name', function (): void {
	$path = sys_get_temp_dir() . '/tcms-package-js-named-' . getmypid() . '-' . uniqid() . '.json';
	$zip  = new ZipArchive();
	$zip->open($path, ZipArchive::CREATE);
	$zip->addFromString('readme.txt', 'nothing here');
	$zip->close();

	$request = (new Psr17Factory())->createServerRequest('POST', '/api/import/jumpstart')
		->withUploadedFiles(['jumpstart' => new UploadedFile($path, (int)filesize($path), UPLOAD_ERR_OK, 'other.json', 'application/json')]);

	// Read as the zip it is, and refused as one.
	expect(fn () => $this->app->getContainer()->get(ImportJumpStartAction::class)($request, new Response()))
		->toThrow(Slim\Exception\HttpBadRequestException::class, 'no jumpstart.json');
});
