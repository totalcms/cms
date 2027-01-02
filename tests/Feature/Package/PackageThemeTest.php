<?php

declare(strict_types=1);

use TotalCMS\Domain\Builder\Service\StarterService;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Repository\InstalledPackages;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;
use TotalCMS\Support\Config;

// A theme is a package that comes from outside Total CMS: templates, assets,
// pages and sample content in a zip. Installing one builds the site from it
// in one step, and keeps no copy of the zip.

beforeAll(function (): void {
	recursiveDelete(cmsDataDir());
});

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	recursiveDelete(rtrim(cmsDataDir(), '/') . '/builder');
	mkdir(rtrim(cmsDataDir(), '/') . '/builder', 0755, true);
	@unlink(rtrim(cmsDataDir(), '/') . '/.system/packages.json');
	$this->setUpApp(bootstrap());
	$this->c         = $this->app->getContainer();
	$this->installer = $this->c->get(PackageInstaller::class);
	$this->builder   = rtrim(cmsDataDir(), '/') . '/builder';

	// A docroot of the test's own: installing a theme copies its assets there.
	$this->docroot = dirname(rtrim(cmsDataDir(), '/')) . '/theme-docroot';
	recursiveDelete($this->docroot);
	mkdir($this->docroot, 0755, true);
	$this->c->get(Config::class)->docroot = $this->docroot;
});

afterEach(function (): void {
	cleanPackageFixtures();
});

/** @return array<string,array{type: string, id: string, state: string, note: string}> the preview's rows, by type and state */
function themeRows(string $zip, PackageInstaller $installer, bool $replace = false): array
{
	$rows = [];
	foreach ($installer->preview($zip, null, $replace)->items as $item) {
		$rows[$item['type'] . ' ' . $item['state']] = $item;
	}

	return $rows;
}

describe('the review of a theme', function (): void {
	it('says what the install adds, and that it is code', function (): void {
		$zip = themePackage([], [
			'partials/nav.twig'   => '<nav></nav>',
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
		$rows    = themeRows($zip, $this->installer);

		expect($preview->manifest->kind)->toBe(PackageKind::Theme);
		expect($preview->manifest->id)->toBe('acme/aurora');
		expect($rows['theme new'])->toMatchArray(['id' => 'acme/aurora']);
		expect($rows['theme new']['note'])->toContain('Builds this site from it')->toContain('already has is kept')->not->toContain('builder:init');
		expect($rows['templates new']['note'])->toBe('3 Twig templates');
		expect($rows['assets new']['note'])->toStartWith('2 files, ');
		expect($rows['sample content new']['note'])->toContain('1 schema, 1 collection, 2 pages and objects');
		expect($preview->needsTrust())->toBeTrue();
		expect($preview->trust[0])->toContain('templates and scripts are code');
	});

	it('names the files the site already has, as kept or as replaced', function (): void {
		mkdir($this->builder . '/pages', 0755, true);
		file_put_contents($this->builder . '/pages/home.twig', 'mine');
		mkdir($this->docroot . '/assets/css', 0755, true);
		file_put_contents($this->docroot . '/assets/css/site.css', 'mine');
		$zip = themePackage([], ['assets/css/site.css' => 'body { margin: 0 }', 'assets/js/site.js' => 'console.log(1)']);

		$kept = themeRows($zip, $this->installer);
		expect($kept['templates new']['note'])->toBe('1 Twig template');
		expect($kept['templates exists']['note'])->toBe('1 template this site already has: pages/home.twig');
		expect($kept['assets new']['note'])->toStartWith('1 file, ');
		expect($kept['assets exists']['note'])->toBe('1 file this site already has: css/site.css');

		$replaced = themeRows($zip, $this->installer, true);
		expect($replaced['templates update']['note'])->toBe('1 template this site already has: pages/home.twig');
		expect($replaced['assets update']['note'])->toBe('1 file this site already has: css/site.css');
		expect($replaced['theme new']['note'])->toContain('is replaced by the theme');
	});

	it('says so when the site has no document root for the assets', function (): void {
		$this->c->get(Config::class)->docroot = '';

		$rows = themeRows(themePackage([], ['assets/css/site.css' => 'a{}']), $this->installer);

		expect($rows['assets refused']['note'])->toContain('1 file left out')->toContain('no document root');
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

		expect($rows['other files refused']['note'])->toStartWith('6 left out');
		expect($rows['assets new']['note'])->toStartWith('1 file, ');
	});
});

describe('installing a theme', function (): void {
	it('waits for the yes to code', function (): void {
		expect(fn () => $this->installer->install(themePackage()))
			->toThrow(fn (PackageException $e) => expect($e->codeName)->toBe(PackageException::CONTAINS_CODE));
		expect(glob($this->builder . '/*') ?: [])->toBe([]);
		expect($this->c->get(InstalledPackages::class)->get('acme/aurora'))->toBeNull();
	});

	it('builds the site: templates, assets, pages and content with their images, and no user', function (): void {
		$zip = themePackage([], [
			'assets/css/site.css' => 'body { margin: 0 }',
			'assets/shell.php'    => '<?php echo 1;',
			'assets/.htaccess'    => 'x',
			'pages/run.php'       => '<?php echo 1;',
			'install.sh'          => 'x',
			'files/hero.jpg'      => (string)file_get_contents(__DIR__ . '/../../test-data/test-image.jpg'),
			'jumpstart.json'      => json_encode([
				'schemas'     => [packageMediaSchema('theme-post')],
				'collections' => ['custom' => [packageCollection('theme-posts', 'theme-post')], 'reserved' => ['auth']],
				'objects'     => [
					['collection' => 'builder-pages', 'id' => 'aurora-home', 'data' => ['id' => 'aurora-home', 'title' => 'Home', 'route' => '/aurora', 'template' => 'home']],
					['collection' => 'theme-posts', 'id' => 'hello', 'data' => ['id' => 'hello', 'title' => 'Hello']],
					['collection' => 'auth', 'id' => 'backdoor', 'data' => ['id' => 'backdoor', 'email' => 'x@example.com', 'password' => 'letmein123']],
				],
				'files' => [['collection' => 'theme-posts', 'id' => 'hello', 'property' => 'image', 'file' => 'files/hero.jpg', 'meta' => ['alt' => 'A hero']]],
			]),
		]);

		$result  = $this->installer->install($zip, '', ImportTrust::Code);
		$objects = $this->c->get(ObjectFetcher::class);

		expect($result->succeeded())->toBeTrue($result->theme->contentError);
		expect($result->theme->toArray())->toMatchArray([
			'id' => 'acme/aurora', 'templates' => 2, 'templatesKept' => 0, 'assets' => 1, 'assetsKept' => 0, 'contentImported' => true, 'isUpdate' => false,
		]);
		expect(is_file($this->builder . '/pages/home.twig'))->toBeTrue();
		expect(is_file($this->builder . '/layouts/default.twig'))->toBeTrue();
		expect(is_file($this->docroot . '/assets/css/site.css'))->toBeTrue();
		foreach (['assets/shell.php', 'assets/.htaccess'] as $left) {
			expect(file_exists($this->docroot . '/' . $left))->toBeFalse("{$left} should be left out");
		}
		expect(file_exists($this->builder . '/pages/run.php'))->toBeFalse();
		expect($objects->existsObject('builder-pages', 'aurora-home'))->toBeTrue();
		expect($objects->fetchObjectFromDisk('theme-posts', 'hello')->toArray()['image'])->toMatchArray(['name' => 'hero.jpg', 'alt' => 'A hero']);
		expect($objects->existsObject('auth', 'backdoor'))->toBeFalse();
		expect($this->c->get(InstalledPackages::class)->get('acme/aurora'))->toMatchArray(['kind' => 'theme', 'version' => '1.0.0']);
	});

	it('keeps no copy of the theme', function (): void {
		$tmp = rtrim($this->c->get(Config::class)->tmpdir, '/');

		$this->installer->install(themePackage([], ['assets/site.css' => 'a{}']), '', ImportTrust::Code);

		expect(is_dir(rtrim(cmsDataDir(), '/') . '/themes'))->toBeFalse();
		expect(glob($tmp . '/theme-*') ?: [])->toBe([]);
		expect($this->c->get(StarterService::class)->listStarters())->each(fn ($starter) => $starter->name->not->toBe('Aurora'));
	});

	it('reads a theme zipped as a folder', function (): void {
		$this->installer->install(themePackage([], ['assets/site.css' => 'a{}'], 'aurora-main/'), '', ImportTrust::Code);

		expect(is_file($this->builder . '/pages/home.twig'))->toBeTrue();
		expect(is_file($this->docroot . '/assets/site.css'))->toBeTrue();
		expect(is_dir($this->builder . '/aurora-main'))->toBeFalse();
	});

	it('keeps the templates and assets the site has, and the content it has', function (): void {
		$content = json_encode([
			'schemas'     => [packageSchema('theme-keep')],
			'collections' => ['custom' => [packageCollection('theme-keeps', 'theme-keep')]],
			'objects'     => [['collection' => 'theme-keeps', 'id' => 'one', 'data' => ['id' => 'one', 'title' => 'From the theme']]],
		]);
		$this->installer->install(themePackage([], ['assets/site.css' => 'theme', 'jumpstart.json' => $content]), '', ImportTrust::Code);
		file_put_contents($this->builder . '/pages/home.twig', 'mine');
		file_put_contents($this->docroot . '/assets/site.css', 'mine');

		$newer  = themePackage(['version' => '2.0.0'], ['pages/new.twig' => 'new', 'assets/site.css' => 'theme 2', 'jumpstart.json' => $content]);
		$rows   = themeRows($newer, $this->installer);
		$result = $this->installer->install($newer, '', ImportTrust::Code);

		expect($rows['theme update']['note'])->toContain('installed version 1.0.0 of it before');
		expect($result->theme->toArray())->toMatchArray(['templates' => 1, 'templatesKept' => 2, 'assets' => 0, 'assetsKept' => 1, 'isUpdate' => true, 'previousVersion' => '1.0.0']);
		expect(file_get_contents($this->builder . '/pages/home.twig'))->toBe('mine');
		expect(file_get_contents($this->docroot . '/assets/site.css'))->toBe('mine');
		expect(is_file($this->builder . '/pages/new.twig'))->toBeTrue();
		expect($this->c->get(InstalledPackages::class)->get('acme/aurora'))->toMatchArray(['version' => '2.0.0']);
	});

	it('replaces the templates and assets the site has when told to, and still only adds content', function (): void {
		$this->installer->install(themePackage([], ['assets/site.css' => 'theme']), '', ImportTrust::Code);
		file_put_contents($this->builder . '/pages/home.twig', 'mine');
		file_put_contents($this->docroot . '/assets/site.css', 'mine');

		$result = $this->installer->install(themePackage(['version' => '2.0.0'], ['assets/site.css' => 'theme 2']), '', ImportTrust::Code, null, true);

		expect($result->theme->toArray())->toMatchArray(['templates' => 2, 'templatesKept' => 0, 'assets' => 1, 'assetsKept' => 0]);
		expect(file_get_contents($this->builder . '/pages/home.twig'))->toContain('Aurora');
		expect(file_get_contents($this->docroot . '/assets/site.css'))->toBe('theme 2');
	});

	it('refuses a theme that does not say who it is', function (array $manifest, array $entries, string $message): void {
		expect(fn () => $this->installer->preview(themePackage($manifest, $entries)))
			->toThrow(PackageException::class, $message);
	})->with([
		'no id'          => [['id' => ''], [], 'has no id'],
		'a bad id'       => [['id' => '../../etc'], [], 'id must look like vendor/name'],
		'no manifest'    => [[], ['manifest.json' => null, 'jumpstart.json' => '{}'], 'has no manifest.json'],
		'another kind'   => [['kind' => 'jumpstart'], [], 'says this is a jumpstart package'],
		'a newer format' => [['format' => 99], [], 'newer version of Total CMS'],
	]);

	it('refuses a theme with a path that leaves its folder', function (): void {
		$zip = themePackage([], ['assets/../../../escape.css' => 'x']);

		expect(fn () => $this->installer->install($zip, '', ImportTrust::Code))->toThrow(PackageException::class, 'unsafe path');
		expect(glob($this->builder . '/*') ?: [])->toBe([]);
		expect(glob($this->docroot . '/*') ?: [])->toBe([]);
	});
});

describe('a theme is not a starter', function (): void {
	it('is not found by builder:init, which builds from the starters Total CMS ships', function (): void {
		$this->installer->install(themePackage(), '', ImportTrust::Code);

		$result = $this->c->get(StarterService::class)->scaffold('acme/aurora', true);

		expect($result->success)->toBeFalse();
		expect($result->message)->toContain("Starter 'acme/aurora' not found");
	});
});
