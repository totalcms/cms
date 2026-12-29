<?php

declare(strict_types=1);

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\CLI\Command\BuilderInitCommand;
use TotalCMS\CLI\Command\JumpStartExportCommand;
use TotalCMS\CLI\Command\JumpStartImportCommand;
use TotalCMS\CLI\Command\ThemeInstallCommand;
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
// `tcms jumpstart:import --add-only`, `theme:install` and `jumpstart:export --share`.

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
	$console->addCommand(new ThemeInstallCommand($totalcms));

	return new CommandTester($console->find($name));
}

describe('tcms jumpstart:import --add-only', function (): void {
	it('shows what a file would add and imports nothing on a dry run', function (): void {
		$zip    = jumpStartPackage(['schemas' => [packageSchema('pkgcli-dry')]], ['id' => 'acme/dry', 'name' => 'Dry Kit']);
		$tester = packageTester($this->app, 'jumpstart:import');

		$exit = $tester->execute(['file' => $zip, '--add-only' => true, '--dry-run' => true]);

		expect($exit)->toBe(0);
		expect($tester->getDisplay())->toContain('Dry Kit (acme/dry)')->toContain('add      schema pkgcli-dry')->toContain('nothing was changed');
		expect($this->schemas->schemaExists('pkgcli-dry'))->toBeFalse();
	});

	it('imports a file when the operator says yes', function (): void {
		$zip    = jumpStartPackage(['schemas' => [packageSchema('pkgcli-yes')]], ['name' => 'Yes Kit']);
		$tester = packageTester($this->app, 'jumpstart:import');
		$tester->setInputs(['y']);

		$exit = $tester->execute(['file' => $zip, '--add-only' => true]);

		expect($exit)->toBe(0);
		expect($tester->getDisplay())->toContain('Imported Yes Kit.');
		expect($this->schemas->schemaExists('pkgcli-yes'))->toBeTrue();
	});

	it('imports nothing when the operator says no', function (): void {
		$zip    = jumpStartPackage(['schemas' => [packageSchema('pkgcli-no')]]);
		$tester = packageTester($this->app, 'jumpstart:import');
		$tester->setInputs(['n']);

		$tester->execute(['file' => $zip, '--add-only' => true]);

		expect($tester->getDisplay())->toContain('Aborted.');
		expect($this->schemas->schemaExists('pkgcli-no'))->toBeFalse();
	});

	it('does not take --force as a yes to code', function (): void {
		$zip = jumpStartPackage([
			'schemas' => [packageSchema('pkgcli-code')],
			'objects' => [['collection' => 'automations', 'id' => 'pkgcli-pwn', 'data' => ['title' => 'pwn', 'trigger' => 'webhook']]],
		]);
		$tester = packageTester($this->app, 'jumpstart:import');

		$exit = $tester->execute(['file' => $zip, '--add-only' => true, '--force' => true]);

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

		$wrong = packageTester($this->app, 'jumpstart:import');
		$exit  = $wrong->execute(['file' => 'https://packages.example.com/url-kit.zip', '--add-only' => true, '--sha256' => str_repeat('0', 64), '--force' => true]);
		expect($exit)->toBe(1);
		expect($wrong->getDisplay())->toContain('SHA-256 does not match');
		expect($this->schemas->schemaExists('pkgcli-url'))->toBeFalse();

		$missing = packageTester($this->app, 'jumpstart:import');
		expect($missing->execute(['file' => 'https://packages.example.com/url-kit.zip', '--add-only' => true, '--force' => true]))->toBe(1);
		expect($missing->getDisplay())->toContain('needs its SHA-256');

		$tester = packageTester($this->app, 'jumpstart:import');
		$exit   = $tester->execute(['file' => 'https://packages.example.com/url-kit.zip', '--add-only' => true, '--sha256' => hash('sha256', $bytes), '--force' => true]);
		expect($exit)->toBe(0);
		expect($this->schemas->schemaExists('pkgcli-url'))->toBeTrue();
		expect(glob($config->tmpdir . '/package-*.zip'))->toBe([]);

		expect($container->get(InstalledPackages::class)->get('acme/url-kit'))->toMatchArray(['version' => '3.1.0', 'url' => 'https://packages.example.com/url-kit.zip']);
	});

	it('says so when the file is not a package', function (): void {
		$tester = packageTester($this->app, 'jumpstart:import');

		expect($tester->execute(['file' => '/no/such/package.zip', '--add-only' => true]))->toBe(1);
		expect($tester->getDisplay())->toContain('File not found');
	});
});

describe('tcms theme:install', function (): void {
	it('stores a theme, and builder:init then offers it by its id', function (): void {
		$zip    = themePackage(['id' => 'acme/cli-theme', 'name' => 'Cli Theme']);
		$tester = packageTester($this->app, 'theme:install');
		$tester->setInputs(['y']);

		$exit = $tester->execute(['source' => $zip]);

		expect($exit)->toBe(0);
		expect($tester->getDisplay())
			->toContain('Kind:    Theme')
			->toContain('templates and scripts are code')
			->toContain('Stored the theme acme/cli-theme')
			->toContain('tcms builder:init acme/cli-theme');

		$totalcms = test()->createStub(TotalCMS::class);
		$totalcms->method('container')->willReturn($this->app->getContainer());
		$console = new Application();
		$console->addCommand(new BuilderInitCommand($totalcms));
		$list = new CommandTester($console->find('builder:init'));
		$list->execute(['--list' => true]);

		expect($list->getDisplay())->toContain('Themes installed on this site:')->toContain('acme/cli-theme')->toContain('Cli Theme.');
		recursiveDelete(rtrim(cmsDataDir(), '/') . '/themes');
	});

	it('does not store a theme without the yes to code', function (): void {
		$tester = packageTester($this->app, 'theme:install');

		$exit = $tester->execute(['source' => themePackage(['id' => 'acme/cli-refused']), '--force' => true]);

		expect($exit)->toBe(1);
		expect($tester->getDisplay())->toContain('pass --trust');
		expect(is_dir(rtrim(cmsDataDir(), '/') . '/themes/acme/cli-refused'))->toBeFalse();
	});

	it('sends a theme or a JumpStart to the command that takes it', function (): void {
		$import = packageTester($this->app, 'jumpstart:import');
		expect($import->execute(['file' => themePackage(['id' => 'acme/cli-wrong']), '--add-only' => true, '--force' => true, '--trust' => true]))->toBe(1);
		expect($import->getDisplay())->toContain('This file is a theme. Install it with: tcms theme:install');

		$theme = packageTester($this->app, 'theme:install');
		expect($theme->execute(['source' => jumpStartPackage(['schemas' => [packageSchema('pkgcli-wrong')]]), '--force' => true]))->toBe(1);
		expect($theme->getDisplay())->toContain('This file is a JumpStart. Import it with: tcms jumpstart:import');

		expect(is_dir(rtrim(cmsDataDir(), '/') . '/themes/acme/cli-wrong'))->toBeFalse();
		expect($this->schemas->schemaExists('pkgcli-wrong'))->toBeFalse();
	});
});

describe('tcms jumpstart:export --share', function (): void {
	beforeEach(function (): void {
		$kit = jumpStartPackage([
			'schemas'     => [packageSchema('pkgcli-share')],
			'collections' => ['custom' => [packageCollection('pkgcli-share', 'pkgcli-share')]],
			'objects'     => [['collection' => 'pkgcli-share', 'id' => 'one', 'data' => ['id' => 'one', 'title' => 'One']]],
		], ['name' => 'Seed']);
		packageTester($this->app, 'jumpstart:import')->execute(['file' => $kit, '--add-only' => true, '--force' => true]);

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
			->toContain('tcms jumpstart:import shared-kit-1.0.0.zip --add-only');

		$dry = packageTester($this->app, 'jumpstart:import');
		$dry->execute(['file' => $file, '--add-only' => true, '--dry-run' => true]);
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
		packageTester($this->app, 'jumpstart:import')->execute(['file' => jumpStartPackage(['schemas' => [$first]]), '--add-only' => true, '--force' => true]);

		$changed                                = $first;
		$changed['properties']['extra']         = ['type' => 'string', 'field' => 'text', 'label' => 'Extra'];
		$zip                                    = jumpStartPackage(['schemas' => [$changed, packageSchema('pkgcli-plain-new')]]);

		$addOnly = packageTester($this->app, 'jumpstart:import');
		$addOnly->execute(['file' => $zip, '--add-only' => true, '--dry-run' => true]);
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
		$addOnly = packageTester($this->app, 'jumpstart:import');
		expect($addOnly->execute(['file' => $zip, '--add-only' => true, '--dry-run' => true]))->toBe(1);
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
		packageTester($this->app, 'jumpstart:import')->execute(['file' => $kit, '--add-only' => true, '--force' => true]);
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
