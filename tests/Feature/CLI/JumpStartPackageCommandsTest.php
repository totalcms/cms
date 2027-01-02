<?php

declare(strict_types=1);

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\CLI\Command\BuilderInitCommand;
use TotalCMS\CLI\Command\JumpStartExportCommand;
use TotalCMS\CLI\Command\JumpStartImportCommand;
use TotalCMS\CLI\Command\PackageInstallCommand;
use TotalCMS\Domain\JumpStart\Service\Import\FileSection;
use TotalCMS\Domain\JumpStart\Service\JumpStartExporter;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Install\Repository\InstalledPackages;
use TotalCMS\Domain\Package\Install\Service\PackageDownloader;
use TotalCMS\Domain\Package\Install\Service\PackageHosts;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpResponse;
use TotalCMS\Support\RemoteFileDownloader;
use TotalCMS\TotalCMS;

// The commands that take or make a package, against a real container:
// `tcms package:install`, `jumpstart:import` and `jumpstart:export --share`.

beforeAll(function (): void {
	recursiveDelete(cmsDataDir());
});

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$this->schemas = $this->app->getContainer()->get(SchemaFetcher::class);
});

afterEach(function (): void {
	cleanPackageFixtures();
});

function packageTester(mixed $app, string $name): CommandTester
{
	$totalcms = test()->createStub(TotalCMS::class);
	$totalcms->method('container')->willReturn($app->getContainer());
	$totalcms->method('jumpStartImporter')->willReturn($app->getContainer()->get(JumpStartImporter::class));
	$totalcms->method('jumpStartExporter')->willReturn($app->getContainer()->get(JumpStartExporter::class));

	$console = new Application();
	$console->addCommand(new JumpStartImportCommand($totalcms));
	$console->addCommand(new JumpStartExportCommand($totalcms));
	$console->addCommand(new PackageInstallCommand($totalcms));

	return new CommandTester($console->find($name));
}

describe('tcms package:install, a JumpStart', function (): void {
	it('shows what a file would add and imports nothing on a dry run', function (): void {
		$zip    = jumpStartPackage(['schemas' => [packageSchema('pkgcli-dry')]], ['id' => 'acme/dry', 'name' => 'Dry Kit']);
		$tester = packageTester($this->app, 'package:install');

		$exit = $tester->execute(['source' => $zip, '--dry-run' => true]);

		expect($exit)->toBe(0);
		expect($tester->getDisplay())->toContain('Dry Kit (acme/dry)')->toContain('add      schema pkgcli-dry')->toContain('nothing was changed');
		expect($this->schemas->schemaExists('pkgcli-dry'))->toBeFalse();
	});

	it('imports a file when the operator says yes', function (): void {
		$zip    = jumpStartPackage(['schemas' => [packageSchema('pkgcli-yes')]], ['name' => 'Yes Kit']);
		$tester = packageTester($this->app, 'package:install');
		$tester->setInputs(['y']);

		$exit = $tester->execute(['source' => $zip]);

		expect($exit)->toBe(0);
		expect($tester->getDisplay())->toContain('Imported Yes Kit.');
		expect($this->schemas->schemaExists('pkgcli-yes'))->toBeTrue();
	});

	it('imports nothing when the operator says no', function (): void {
		$zip    = jumpStartPackage(['schemas' => [packageSchema('pkgcli-no')]]);
		$tester = packageTester($this->app, 'package:install');
		$tester->setInputs(['n']);

		$tester->execute(['source' => $zip]);

		expect($tester->getDisplay())->toContain('Aborted.');
		expect($this->schemas->schemaExists('pkgcli-no'))->toBeFalse();
	});

	it('does not take --force as a yes to code', function (): void {
		$zip = jumpStartPackage([
			'schemas' => [packageSchema('pkgcli-code')],
			'objects' => [['collection' => 'automations', 'id' => 'pkgcli-pwn', 'data' => ['title' => 'pwn', 'trigger' => 'webhook']]],
		]);
		$tester = packageTester($this->app, 'package:install');

		$exit = $tester->execute(['source' => $zip, '--force' => true]);

		expect($exit)->toBe(1);
		expect($tester->getDisplay())->toContain('--trust');
		expect($this->schemas->schemaExists('pkgcli-code'))->toBeFalse();
		expect($this->app->getContainer()->get(ObjectFetcher::class)->existsObject('automations', 'pkgcli-pwn'))->toBeFalse();
	});

	it('downloads a file from an address, checks its hash, and records where it came from', function (): void {
		$zip       = jumpStartPackage(['schemas' => [packageSchema('pkgcli-url')]], ['id' => 'acme/url-kit', 'name' => 'URL Kit', 'version' => '3.1.0']);
		$bytes     = (string)file_get_contents($zip);
		$container = $this->app->getContainer();
		$config    = $container->get(Config::class);
		$container->set(PackageDownloader::class, new PackageDownloader(
			new RemoteFileDownloader($config, stubPublicHttp(createMockHttpClient(new HttpResponse(200, $bytes)))),
			new PackageHosts($config),
		));

		$wrong = packageTester($this->app, 'package:install');
		$exit  = $wrong->execute(['source' => 'https://packages.example.com/url-kit.zip', '--sha256' => str_repeat('0', 64), '--force' => true]);
		expect($exit)->toBe(1);
		expect($wrong->getDisplay())->toContain('SHA-256 does not match');
		expect($this->schemas->schemaExists('pkgcli-url'))->toBeFalse();

		$missing = packageTester($this->app, 'package:install');
		expect($missing->execute(['source' => 'https://packages.example.com/url-kit.zip', '--force' => true]))->toBe(1);
		expect($missing->getDisplay())->toContain('needs its SHA-256');

		$tester = packageTester($this->app, 'package:install');
		$exit   = $tester->execute(['source' => 'https://packages.example.com/url-kit.zip', '--sha256' => hash('sha256', $bytes), '--force' => true]);
		expect($exit)->toBe(0);
		expect($this->schemas->schemaExists('pkgcli-url'))->toBeTrue();
		expect(glob($config->tmpdir . '/package-*.zip'))->toBe([]);

		expect($container->get(InstalledPackages::class)->get('acme/url-kit'))->toMatchArray(['version' => '3.1.0', 'url' => 'https://packages.example.com/url-kit.zip']);
	});

	it('says so when the file is not a package', function (): void {
		$tester = packageTester($this->app, 'package:install');

		expect($tester->execute(['source' => '/no/such/package.zip']))->toBe(1);
		expect($tester->getDisplay())->toContain('File not found');
	});
});

describe('tcms package:install, a theme', function (): void {
	beforeEach(function (): void {
		recursiveDelete(rtrim(cmsDataDir(), '/') . '/builder');
		mkdir(rtrim(cmsDataDir(), '/') . '/builder', 0755, true);
		$this->docroot = dirname(rtrim(cmsDataDir(), '/')) . '/cli-theme-docroot';
		recursiveDelete($this->docroot);
		mkdir($this->docroot, 0755, true);
		$this->app->getContainer()->get(Config::class)->docroot = $this->docroot;
	});

	it('builds the site from a theme in one step, and keeps no copy of it', function (): void {
		$zip    = themePackage(['id' => 'acme/cli-theme', 'name' => 'Cli Theme'], ['assets/css/site.css' => 'body { margin: 0 }']);
		$tester = packageTester($this->app, 'package:install');
		$tester->setInputs(['y']);

		$exit = $tester->execute(['source' => $zip]);

		expect($exit)->toBe(0);
		expect($tester->getDisplay())
			->toContain('Kind:    Theme')
			->toContain('templates and scripts are code')
			->toContain('Installed the theme acme/cli-theme')
			->toContain('templates: 2 written, 0 kept')
			->toContain('assets: 1 written, 0 kept');
		expect(is_file(rtrim(cmsDataDir(), '/') . '/builder/pages/home.twig'))->toBeTrue();
		expect(is_file($this->docroot . '/assets/css/site.css'))->toBeTrue();
		expect(is_dir(rtrim(cmsDataDir(), '/') . '/themes'))->toBeFalse();
		expect($this->app->getContainer()->get(InstalledPackages::class)->get('acme/cli-theme'))->toMatchArray(['kind' => 'theme', 'version' => '1.0.0']);
	});

	it('keeps the files the site has, and replaces them with --replace, as the dry run says', function (): void {
		$pages = rtrim(cmsDataDir(), '/') . '/builder/pages';
		mkdir($pages, 0755, true);
		file_put_contents($pages . '/home.twig', 'mine');
		$zip = themePackage(['id' => 'acme/cli-keep']);

		$dry = packageTester($this->app, 'package:install');
		$dry->execute(['source' => $zip, '--dry-run' => true]);
		expect($dry->getDisplay())->toContain('add      templates — 1 Twig template')->toContain('keep     templates — 1 template this site already has: pages/home.twig');

		$keep = packageTester($this->app, 'package:install');
		expect($keep->execute(['source' => $zip, '--force' => true, '--trust' => true]))->toBe(0);
		expect($keep->getDisplay())->toContain('templates: 1 written, 1 kept');
		expect(file_get_contents($pages . '/home.twig'))->toBe('mine');

		$dry = packageTester($this->app, 'package:install');
		$dry->execute(['source' => $zip, '--dry-run' => true, '--replace' => true]);
		expect($dry->getDisplay())->toContain('update   templates — 2 templates this site already has: layouts/default.twig, pages/home.twig');

		$replace = packageTester($this->app, 'package:install');
		expect($replace->execute(['source' => $zip, '--force' => true, '--trust' => true, '--replace' => true]))->toBe(0);
		expect($replace->getDisplay())->toContain('templates: 2 written, 0 kept');
		expect(file_get_contents($pages . '/home.twig'))->toContain('Aurora');
	});

	it('does not install a theme without the yes to code', function (): void {
		$tester = packageTester($this->app, 'package:install');

		$exit = $tester->execute(['source' => themePackage(['id' => 'acme/cli-refused']), '--force' => true]);

		expect($exit)->toBe(1);
		expect($tester->getDisplay())->toContain('pass --trust');
		expect(is_file(rtrim(cmsDataDir(), '/') . '/builder/pages/home.twig'))->toBeFalse();
		expect($this->app->getContainer()->get(InstalledPackages::class)->get('acme/cli-refused'))->toBeNull();
	});

	it('is not offered by builder:init', function (): void {
		packageTester($this->app, 'package:install')->execute(['source' => themePackage(['id' => 'acme/cli-listed', 'name' => 'Listed']), '--force' => true, '--trust' => true]);

		$totalcms = test()->createStub(TotalCMS::class);
		$totalcms->method('container')->willReturn($this->app->getContainer());
		$console = new Application();
		$console->addCommand(new BuilderInitCommand($totalcms));
		$list = new CommandTester($console->find('builder:init'));
		$list->execute(['--list' => true]);

		expect($list->getDisplay())->toContain('Blog')->not->toContain('acme/cli-listed');
	});

	it('sends a theme and an extension to the command that takes them', function (): void {
		$import = packageTester($this->app, 'jumpstart:import');
		expect($import->execute(['file' => themePackage(['id' => 'acme/cli-wrong'])]))->toBe(1);
		expect($import->getDisplay())->toContain('Use tcms package:install for a theme');
		expect(is_file(rtrim(cmsDataDir(), '/') . '/builder/pages/home.twig'))->toBeFalse();

		$extension = buildTestZip(['extension.json' => json_encode(['id' => 'acme/cli-ext', 'name' => 'Ext', 'version' => '1.0.0']), 'Extension.php' => '<?php'], 'tcms-package');
		$package   = packageTester($this->app, 'package:install');
		expect($package->execute(['source' => $extension, '--force' => true, '--trust' => true]))->toBe(1);
		expect($package->getDisplay())->toContain('tcms extension:install');
	});
});

describe('tcms jumpstart:export --share', function (): void {
	beforeEach(function (): void {
		$kit = jumpStartPackage([
			'schemas'     => [packageSchema('pkgcli-share')],
			'collections' => ['custom' => [packageCollection('pkgcli-share', 'pkgcli-share')]],
			'objects'     => [['collection' => 'pkgcli-share', 'id' => 'one', 'data' => ['id' => 'one', 'title' => 'One']]],
		], ['name' => 'Seed']);
		packageTester($this->app, 'package:install')->execute(['source' => $kit, '--force' => true]);

		$this->out = tcmsTestTempDir('tcms-package');
		mkdir($this->out, 0755, true);
	});

	it('writes a package another site can install', function (): void {
		$tester = packageTester($this->app, 'jumpstart:export');

		$exit = $tester->execute(['--share' => true, 'collections' => ['pkgcli-share'], '--name' => 'Shared Kit', '--id' => 'acme/shared-kit', '--content' => true, '--output' => $this->out]);
		$file = $this->out . '/shared-kit-1.0.0.zip';

		expect($exit)->toBe(0);
		expect(is_file($file))->toBeTrue();
		expect($tester->getDisplay())
			->toContain('Wrote ' . $file)
			->toContain('1 collection, 1 schema, 1 object, 0 images and files')
			->toContain('SHA-256: ' . hash_file('sha256', $file))
			->toContain('tcms package:install shared-kit-1.0.0.zip');

		$dry = packageTester($this->app, 'package:install');
		$dry->execute(['source' => $file, '--dry-run' => true]);
		expect($dry->getDisplay())->toContain('Shared Kit (acme/shared-kit)');
	});

	it('does not write over a file that is there, unless told to', function (): void {
		$tester = packageTester($this->app, 'jumpstart:export');
		$file   = $this->out . '/kit.zip';
		file_put_contents($file, 'mine');

		expect($tester->execute(['--share' => true, 'collections' => ['pkgcli-share'], '--name' => 'Kit', '--output' => $file]))->toBe(1);
		expect($tester->getDisplay())->toContain('is already there');
		expect(file_get_contents($file))->toBe('mine');

		expect($tester->execute(['--share' => true, 'collections' => ['pkgcli-share'], '--name' => 'Kit', '--output' => $file, '--force' => true]))->toBe(0);
		expect(file_get_contents($file))->toStartWith('PK');
	});

	it('says what is wrong with a share it cannot make', function (): void {
		$tester = packageTester($this->app, 'jumpstart:export');

		expect($tester->execute(['--share' => true, 'collections' => ['pkgcli-share']]))->toBe(1);
		expect($tester->getDisplay())->toContain('Give the package a name with --name.');

		expect($tester->execute(['--share' => true, 'collections' => ['pkgcli-nowhere'], '--name' => 'Kit', '--output' => $this->out]))->toBe(1);
		expect($tester->getDisplay())->toContain('There is no collection "pkgcli-nowhere" on this site.');
		expect(glob($this->out . '/*'))->toBe([]);
	});

	it('lists the collections and says which can be shared', function (): void {
		$tester = packageTester($this->app, 'jumpstart:export');

		expect($tester->execute(['--list' => true, '--json' => true]))->toBe(0);
		$rows = array_column(json_decode($tester->getDisplay(), true), null, 'id');

		expect($rows['pkgcli-share'])->toMatchArray(['schema' => 'pkgcli-share', 'objects' => 1, 'reason' => '']);
	});
});

describe('tcms jumpstart:import, plain', function (): void {
	it('shows on a dry run that it replaces what the site has, and changes nothing', function (): void {
		$first = packageSchema('pkgcli-plain');
		packageTester($this->app, 'package:install')->execute(['source' => jumpStartPackage(['schemas' => [$first]]), '--force' => true]);

		$changed                                = $first;
		$changed['properties']['extra']         = ['type' => 'string', 'field' => 'text', 'label' => 'Extra'];
		$zip                                    = jumpStartPackage(['schemas' => [$changed, packageSchema('pkgcli-plain-new')]]);

		$addOnly = packageTester($this->app, 'package:install');
		$addOnly->execute(['source' => $zip, '--dry-run' => true]);
		expect($addOnly->getDisplay())->toContain('keep     schema pkgcli-plain');

		$plain = packageTester($this->app, 'jumpstart:import');
		expect($plain->execute(['file' => $zip, '--dry-run' => true]))->toBe(0);
		expect($plain->getDisplay())
			->toContain('update   schema pkgcli-plain')
			->toContain('add      schema pkgcli-plain-new')
			->toContain('nothing was changed');
		expect($this->schemas->schemaExists('pkgcli-plain-new'))->toBeFalse();

		// The import itself does what the dry run said.
		$import = packageTester($this->app, 'jumpstart:import');
		expect($import->execute(['file' => $zip]))->toBe(0);
		expect($import->getDisplay())->toContain('JumpStart import complete.');
		expect($this->schemas->schemaExists('pkgcli-plain-new'))->toBeTrue();
		expect($this->schemas->fetchSchema('pkgcli-plain')->properties)->toHaveKey('extra');
	});
});

// The dry run and the import are one plan: what the first says is what the
// second does, and neither is held to the limits of a file somebody uploaded.
describe('tcms jumpstart:import, plain: the dry run is the import', function (): void {
	it('creates the user it said it would, with a password nobody knows', function (): void {
		$file = sys_get_temp_dir() . '/tcms-plain-user-' . uniqid() . '.json';
		file_put_contents($file, json_encode([
			'name'    => 'Users',
			'version' => '1.0.0',
			'objects' => [['collection' => 'auth', 'id' => 'pkgcli-plain-user', 'data' => ['id' => 'pkgcli-plain-user', 'name' => 'Plain User', 'email' => 'plain-user@example.test']]],
		]));

		$dry = packageTester($this->app, 'jumpstart:import');
		expect($dry->execute(['file' => $file, '--dry-run' => true]))->toBe(0);
		expect($dry->getDisplay())->toContain('add      objects auth — 1 new user account')->toContain('it gets a random one');

		$objects = $this->app->getContainer()->get(ObjectFetcher::class);
		expect($objects->existsObject('auth', 'pkgcli-plain-user'))->toBeFalse();

		$import = packageTester($this->app, 'jumpstart:import');
		expect($import->execute(['file' => $file]))->toBe(0);
		expect($import->getDisplay())->toContain('objects_created: 1')->not->toContain('Errors:');
		expect($objects->existsObject('auth', 'pkgcli-plain-user'))->toBeTrue();
		@unlink($file);
	});

	it('shows a file larger than an upload may be, as the import takes it', function (): void {
		$files = [];
		for ($i = 0; $i <= FileSection::MAX_FILES; $i++) {
			$files[] = ['collection' => 'pkgcli-big', 'id' => 'one', 'property' => 'file', 'file' => "files/pkgcli-big/one/file/{$i}.txt"];
		}
		$zip = jumpStartPackage([
			'schemas'     => [packageSchema('pkgcli-big')],
			'collections' => ['custom' => [packageCollection('pkgcli-big', 'pkgcli-big')]],
			'objects'     => [['collection' => 'pkgcli-big', 'id' => 'one', 'data' => ['id' => 'one', 'title' => 'One']]],
			'files'       => $files,
		]);

		// A package is refused for it; your own file from the command line is not.
		$addOnly = packageTester($this->app, 'package:install');
		expect($addOnly->execute(['source' => $zip, '--dry-run' => true]))->toBe(1);
		expect($addOnly->getDisplay())->toContain('a package may bring ' . FileSection::MAX_FILES);

		$dry = packageTester($this->app, 'jumpstart:import');
		expect($dry->execute(['file' => $zip, '--dry-run' => true]))->toBe(0);
		expect($dry->getDisplay())->toContain('add      objects pkgcli-big — 1 new')->toContain('nothing was changed');
	});

	it('refuses a theme the same way with and without --dry-run', function (): void {
		$theme = themePackage(['id' => 'acme/cli-plain-theme']);

		foreach ([['--dry-run' => true], []] as $options) {
			$tester = packageTester($this->app, 'jumpstart:import');
			expect($tester->execute(['file' => $theme] + $options))->toBe(1);
			expect($tester->getDisplay())->toContain('This file is not a JumpStart');
		}
	});
});

describe('tcms jumpstart:export, plain', function (): void {
	it('exports only the collections named, with the schemas behind them', function (): void {
		$kit = jumpStartPackage([
			'schemas'     => [packageSchema('pkgcli-own'), packageSchema('pkgcli-other')],
			'collections' => ['custom' => [packageCollection('pkgcli-own', 'pkgcli-own'), packageCollection('pkgcli-other', 'pkgcli-other')]],
			'objects'     => [
				['collection' => 'pkgcli-own', 'id' => 'one', 'data' => ['id' => 'one', 'title' => 'One']],
				['collection' => 'pkgcli-other', 'id' => 'two', 'data' => ['id' => 'two', 'title' => 'Two']],
			],
		]);
		packageTester($this->app, 'package:install')->execute(['source' => $kit, '--force' => true]);
		$file = tcmsTestTempDir('tcms-package') . '.json';

		$tester = packageTester($this->app, 'jumpstart:export');
		expect($tester->execute(['collections' => ['pkgcli-own'], '--output' => $file]))->toBe(0);
		$data = json_decode((string)file_get_contents($file), true);
		unlink($file);

		expect(array_column($data['schemas'], 'id'))->toBe(['pkgcli-own']);
		expect(array_column($data['collections']['custom'], 'id'))->toBe(['pkgcli-own']);
		expect(array_column($data['objects'], 'id'))->toBe(['one']);
		expect($data['templates'] ?? [])->toBe([]);

		$unknown = packageTester($this->app, 'jumpstart:export');
		expect($unknown->execute(['collections' => ['pkgcli-nowhere'], '--output' => $file]))->toBe(1);
		expect($unknown->getDisplay())->toContain('There is no collection "pkgcli-nowhere"');
		expect(is_file($file))->toBeFalse();
	});
});
