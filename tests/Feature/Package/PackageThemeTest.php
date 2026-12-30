<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Builder\Service\StarterService;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Repository\InstalledPackages;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;
use TotalCMS\Domain\Package\Theme\Repository\ThemeLibrary;
use TotalCMS\Support\Config;

// A theme is a starter that comes from outside Total CMS: templates, assets
// and sample content in a zip. Installing one stores it and changes nothing;
// `tcms builder:init vendor/name` builds a site from it.

beforeAll(function (): void {
	recursiveDelete(cmsDataDir());
});

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	recursiveDelete(rtrim(cmsDataDir(), '/') . '/themes');
	recursiveDelete(rtrim(cmsDataDir(), '/') . '/builder');
	mkdir(rtrim(cmsDataDir(), '/') . '/builder', 0755, true);
	$this->setUpApp(bootstrap());
	$this->c         = $this->app->getContainer();
	$this->installer = $this->c->get(PackageInstaller::class);
	$this->library   = $this->c->get(ThemeLibrary::class);

	// A docroot of the test's own: building a site copies the theme's assets there.
	$this->docroot = dirname(rtrim(cmsDataDir(), '/')) . '/theme-docroot';
	recursiveDelete($this->docroot);
	mkdir($this->docroot, 0755, true);
	$this->c->get(Config::class)->docroot = $this->docroot;

	$this->build = fn (string $name, bool $force = true) => $this->c->get(ActorContext::class)
		->runAs(Actor::system(), fn () => $this->c->get(StarterService::class)->scaffold($name, $force));
});

afterEach(function (): void {
	cleanPackageFixtures();
});

/** @return array<string,array{type: string, id: string, state: string, note: string}> the preview's rows, by type */
function themeRows(string $zip, PackageInstaller $installer): array
{
	return array_column($installer->preview($zip)->items, null, 'type');
}

describe('the review of a theme', function (): void {
	it('says what is stored, what building from it adds, and that it is code', function (): void {
		$zip = themePackage([], [
			'partials/nav.twig' => '<nav></nav>',
			'assets/css/site.css' => 'body { margin: 0 }',
			'assets/js/site.js'   => 'console.log(1)',
			'jumpstart.json'      => json_encode([
				'schemas'     => [packageSchema('theme-note')],
				'collections' => ['custom' => [packageCollection('theme-notes', 'theme-note')]],
				'objects'     => [
					['collection' => 'theme-notes', 'id' => 'one', 'data' => ['id' => 'one', 'title' => 'One']],
					['collection' => 'theme-notes', 'id' => 'two', 'data' => ['id' => 'two', 'title' => 'Two']],
				],
			]),
		]);

		$preview = $this->installer->preview($zip);
		$rows    = array_column($preview->items, null, 'type');

		expect($preview->manifest->kind)->toBe(PackageKind::Theme);
		expect($preview->manifest->id)->toBe('acme/aurora');
		expect($rows['theme'])->toMatchArray(['id' => 'acme/aurora', 'state' => 'new']);
		expect($rows['theme']['note'])->toContain('tcms builder:init acme/aurora');
		expect($rows['templates']['note'])->toBe('3 Twig templates');
		expect($rows['assets']['note'])->toStartWith('2 files, ');
		expect($rows['sample content']['note'])->toContain('1 schema, 1 collection, 2 pages and objects');
		expect($preview->needsTrust())->toBeTrue();
		expect($preview->trust[0])->toContain('templates and scripts are code');
	});

	it('names an automation in the sample content as something to trust', function (): void {
		$zip = themePackage([], ['jumpstart.json' => json_encode([
			'collections' => ['reserved' => ['automations']],
			'objects'     => [['collection' => 'automations', 'id' => 'theme-job', 'data' => ['id' => 'theme-job', 'title' => 'Job']]],
		])]);

		expect(implode(' ', $this->installer->preview($zip)->trust))->toContain('automations');
	});

	it('counts what a theme may not bring, and brings the rest', function (): void {
		$rows = themeRows(themePackage([], [
			'assets/shell.php'       => '<?php echo 1;',
			'assets/.htaccess'       => 'AddType application/x-httpd-php .jpg',
			'pages/run.php'          => '<?php echo 1;',
			'vendor/autoload.php'    => '<?php',
			'install.sh'             => 'rm -rf /',
			'files/payload.phtml'    => '<?php',
			'assets/img/hero.jpg'    => 'jpg',
			'__MACOSX/._manifest'    => 'x',
			'assets/css/.DS_Store'   => 'x',
		]), $this->installer);

		expect($rows['other files'])->toMatchArray(['state' => 'refused']);
		expect($rows['other files']['note'])->toStartWith('6 left out');
		expect($rows['assets']['note'])->toStartWith('1 file, ');
	});
});

describe('installing a theme', function (): void {
	it('waits for the yes to code', function (): void {
		expect(fn () => $this->installer->install(themePackage()))
			->toThrow(fn (PackageException $e) => expect($e->codeName)->toBe(PackageException::CONTAINS_CODE));
		expect($this->library->all())->toBe([]);
	});

	it('stores the theme and changes nothing on the site', function (): void {
		$zip = themePackage([], [
			'assets/css/site.css' => 'body { margin: 0 }',
			'assets/shell.php'    => '<?php echo 1;',
			'assets/.htaccess'    => 'x',
			'pages/run.php'       => '<?php echo 1;',
			'install.sh'          => 'x',
			'README.md'           => '# Aurora',
			'jumpstart.json'      => json_encode(['collections' => ['custom' => [packageCollection('theme-stored', 'blog')]]]),
		]);

		$result = $this->installer->install($zip, '', ImportTrust::Code);
		$dir    = rtrim(cmsDataDir(), '/') . '/themes/acme/aurora';

		expect($result->succeeded())->toBeTrue();
		expect($result->theme->id)->toBe('acme/aurora');
		expect($result->theme->isUpdate)->toBeFalse();
		expect($this->library->all())->toBe(['acme/aurora' => $dir]);
		foreach (['manifest.json', 'jumpstart.json', 'README.md', 'layouts/default.twig', 'pages/home.twig', 'assets/css/site.css'] as $kept) {
			expect(is_file($dir . '/' . $kept))->toBeTrue("{$kept} should be stored");
		}
		foreach (['assets/shell.php', 'assets/.htaccess', 'pages/run.php', 'install.sh'] as $left) {
			expect(file_exists($dir . '/' . $left))->toBeFalse("{$left} should be left out");
		}

		// Stored, and no more: no template, no asset, no collection.
		expect(glob(rtrim(cmsDataDir(), '/') . '/builder/pages/*') ?: [])->toBe([]);
		expect(glob($this->docroot . '/*') ?: [])->toBe([]);
		expect($this->c->get(CollectionFetcher::class)->collectionExists('theme-stored'))->toBeFalse();
		expect($this->c->get(InstalledPackages::class)->get('acme/aurora'))->toMatchArray(['kind' => 'theme', 'version' => '1.0.0']);
	});

	it('reads a theme zipped as a folder', function (): void {
		$this->installer->install(themePackage([], ['assets/site.css' => 'a{}'], 'aurora-main/'), '', ImportTrust::Code);

		expect(is_file(rtrim(cmsDataDir(), '/') . '/themes/acme/aurora/pages/home.twig'))->toBeTrue();
		expect(is_file(rtrim(cmsDataDir(), '/') . '/themes/acme/aurora/assets/site.css'))->toBeTrue();
		expect(is_dir(rtrim(cmsDataDir(), '/') . '/themes/acme/aurora/aurora-main'))->toBeFalse();
	});

	it('replaces the stored copy with a newer one, and leaves nothing of the old', function (): void {
		$this->installer->install(themePackage([], ['pages/old.twig' => 'old']), '', ImportTrust::Code);

		$newer = themePackage(['version' => '2.0.0'], ['pages/new.twig' => 'new']);
		$rows  = themeRows($newer, $this->installer);
		$this->installer->install($newer, '', ImportTrust::Code);
		$dir = rtrim(cmsDataDir(), '/') . '/themes/acme/aurora';

		expect($rows['theme'])->toMatchArray(['state' => 'update']);
		expect($rows['theme']['note'])->toContain('Replaces version 1.0.0');
		expect(is_file($dir . '/pages/new.twig'))->toBeTrue();
		expect(is_file($dir . '/pages/old.twig'))->toBeFalse();
		expect($this->library->version('acme/aurora'))->toBe('2.0.0');
		expect(glob(rtrim(cmsDataDir(), '/') . '/themes/acme/.*-*') ?: [])->toBe([]);
	});

	it('refuses a theme that does not say who it is', function (array $manifest, array $entries, string $message): void {
		expect(fn () => $this->installer->preview(themePackage($manifest, $entries)))
			->toThrow(PackageException::class, $message);
	})->with([
		'no id'         => [['id' => ''], [], 'has no id'],
		'a bad id'      => [['id' => '../../etc'], [], 'id must look like vendor/name'],
		'no manifest'   => [[], ['manifest.json' => null, 'jumpstart.json' => '{}'], 'has no manifest.json'],
		'another kind'  => [['kind' => 'jumpstart'], [], 'says this is a jumpstart package'],
		'a newer format' => [['format' => 99], [], 'newer version of Total CMS'],
	]);

	it('refuses a theme with a path that leaves its folder', function (): void {
		$zip = themePackage([], ['assets/../../../escape.css' => 'x']);

		expect(fn () => $this->installer->install($zip, '', ImportTrust::Code))->toThrow(PackageException::class, 'unsafe path');
		expect($this->library->all())->toBe([]);
	});
});

describe('building a site from an installed theme', function (): void {
	beforeEach(function (): void {
		$this->installer->install(themePackage([], [
			'assets/css/site.css'  => 'body { margin: 0 }',
			'files/hero.jpg'       => (string)file_get_contents(__DIR__ . '/../../test-data/test-image.jpg'),
			'jumpstart.json'       => json_encode([
				'schemas'     => [packageMediaSchema('theme-post')],
				'collections' => ['custom' => [packageCollection('theme-posts', 'theme-post')], 'reserved' => ['auth']],
				'objects'     => [
					['collection' => 'builder-pages', 'id' => 'aurora-home', 'data' => ['id' => 'aurora-home', 'title' => 'Home', 'route' => '/aurora', 'template' => 'home']],
					['collection' => 'theme-posts', 'id' => 'hello', 'data' => ['id' => 'hello', 'title' => 'Hello']],
					['collection' => 'auth', 'id' => 'backdoor', 'data' => ['id' => 'backdoor', 'email' => 'x@example.com', 'password' => 'letmein123']],
				],
				'files' => [['collection' => 'theme-posts', 'id' => 'hello', 'property' => 'image', 'file' => 'files/hero.jpg', 'meta' => ['alt' => 'A hero']]],
			]),
		]), '', ImportTrust::Code);
	});

	it('is offered beside the starters that ship with Total CMS', function (): void {
		$listed = array_column(array_map(static fn ($s): array => $s->toArray(), $this->c->get(StarterService::class)->listStarters()), null, 'id');

		expect($listed['acme/aurora'])->toMatchArray(['source' => 'installed', 'name' => 'Aurora', 'version' => '1.0.0']);
		expect(array_column($this->c->get(StarterService::class)->listStarters(), 'name'))->toContain('Blog', 'Minimal');
	});

	it('copies the templates and assets, adds the pages and content with their images, and no user', function (): void {
		$result  = ($this->build)('acme/aurora');
		$objects = $this->c->get(ObjectFetcher::class);

		expect($result->success)->toBeTrue($result->message);
		expect($result->data['jumpStart'])->toBe(['ok' => true]);
		expect(is_file(rtrim(cmsDataDir(), '/') . '/builder/pages/home.twig'))->toBeTrue();
		expect(is_file(rtrim(cmsDataDir(), '/') . '/builder/layouts/default.twig'))->toBeTrue();
		expect(is_file($this->docroot . '/assets/css/site.css'))->toBeTrue();
		expect($objects->existsObject('builder-pages', 'aurora-home'))->toBeTrue();
		expect($objects->fetchObjectFromDisk('theme-posts', 'hello')->toArray()['image'])->toMatchArray(['name' => 'hero.jpg', 'alt' => 'A hero']);
		expect($objects->existsObject('auth', 'backdoor'))->toBeFalse();
	});

	it('is found by its id in any case, and by its name', function (string $name): void {
		expect(($this->build)($name)->success)->toBeTrue();
		expect(is_file(rtrim(cmsDataDir(), '/') . '/builder/pages/home.twig'))->toBeTrue();
	})->with(['ACME/Aurora', 'aurora']);

	it('cannot take the place of a starter that ships with Total CMS', function (): void {
		$this->installer->install(themePackage(['id' => 'acme/fake', 'name' => 'Blog'], ['pages/fake.twig' => 'fake']), '', ImportTrust::Code);

		expect(($this->build)('blog')->success)->toBeTrue();
		expect(is_file(rtrim(cmsDataDir(), '/') . '/builder/pages/fake.twig'))->toBeFalse();
	});

	it('stops when the site already has page templates', function (): void {
		mkdir(rtrim(cmsDataDir(), '/') . '/builder/pages', 0755, true);
		file_put_contents(rtrim(cmsDataDir(), '/') . '/builder/pages/mine.twig', 'mine');

		$result = ($this->build)('acme/aurora', false);

		expect($result->success)->toBeFalse();
		expect($result->message)->toContain('Templates already exist');
		expect(is_file(rtrim(cmsDataDir(), '/') . '/builder/pages/home.twig'))->toBeFalse();
	});
});
