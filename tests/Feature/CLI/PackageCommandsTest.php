<?php

declare(strict_types=1);

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\CLI\Command\BuilderInitCommand;
use TotalCMS\CLI\Command\PackageInstallCommand;
use TotalCMS\CLI\Command\PackageListCommand;
use TotalCMS\CLI\Command\PackageShareCommand;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Service\PackageDownloader;
use TotalCMS\Domain\Package\Service\PackageHosts;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpResponse;
use TotalCMS\Support\RemoteFileDownloader;
use TotalCMS\TotalCMS;

// `tcms package:install`, `package:list` and `package:share` against a real container.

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

	$console = new Application();
	$console->addCommand(new PackageInstallCommand($totalcms));
	$console->addCommand(new PackageListCommand($totalcms));
	$console->addCommand(new PackageShareCommand($totalcms));

	return new CommandTester($console->find($name));
}

describe('tcms package:install', function (): void {
	it('shows what a package would add and installs nothing on a dry run', function (): void {
		$zip    = jumpStartPackage(['schemas' => [packageSchema('pkgcli-dry')]], ['id' => 'acme/dry', 'name' => 'Dry Kit']);
		$tester = packageTester($this->app, 'package:install');

		$exit = $tester->execute(['source' => $zip, '--dry-run' => true]);

		expect($exit)->toBe(0);
		expect($tester->getDisplay())->toContain('Dry Kit (acme/dry)')->toContain('add      schema pkgcli-dry')->toContain('nothing was installed');
		expect($this->schemas->schemaExists('pkgcli-dry'))->toBeFalse();
	});

	it('installs a package file when the operator says yes', function (): void {
		$zip    = jumpStartPackage(['schemas' => [packageSchema('pkgcli-yes')]], ['name' => 'Yes Kit']);
		$tester = packageTester($this->app, 'package:install');
		$tester->setInputs(['y']);

		$exit = $tester->execute(['source' => $zip]);

		expect($exit)->toBe(0);
		expect($tester->getDisplay())->toContain('Installed Yes Kit.');
		expect($this->schemas->schemaExists('pkgcli-yes'))->toBeTrue();
	});

	it('installs nothing when the operator says no', function (): void {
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

	it('downloads a package from an address, checks its hash, and lists it afterwards', function (): void {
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

		$list = packageTester($this->app, 'package:list');
		$list->execute([]);
		expect($list->getDisplay())->toContain('URL Kit (acme/url-kit)')->toContain('3.1.0')->toContain('packages.example.com');
	});

	it('stores a theme, and builder:init then offers it by its id', function (): void {
		$zip    = themePackage(['id' => 'acme/cli-theme', 'name' => 'Cli Theme']);
		$tester = packageTester($this->app, 'package:install');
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
		$tester = packageTester($this->app, 'package:install');

		$exit = $tester->execute(['source' => themePackage(['id' => 'acme/cli-refused']), '--force' => true]);

		expect($exit)->toBe(1);
		expect($tester->getDisplay())->toContain('pass --trust');
		expect(is_dir(rtrim(cmsDataDir(), '/') . '/themes/acme/cli-refused'))->toBeFalse();
	});

	it('says so when the file is not a package', function (): void {
		$tester = packageTester($this->app, 'package:install');

		expect($tester->execute(['source' => '/no/such/package.zip']))->toBe(1);
		expect($tester->getDisplay())->toContain('File not found');
	});
});

describe('tcms package:share', function (): void {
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
		$tester = packageTester($this->app, 'package:share');

		$exit = $tester->execute(['collections' => ['pkgcli-share'], '--name' => 'Shared Kit', '--id' => 'acme/shared-kit', '--content' => true, '--output' => $this->out]);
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
		$tester = packageTester($this->app, 'package:share');
		$file   = $this->out . '/kit.zip';
		file_put_contents($file, 'mine');

		expect($tester->execute(['collections' => ['pkgcli-share'], '--name' => 'Kit', '--output' => $file]))->toBe(1);
		expect($tester->getDisplay())->toContain('is already there');
		expect(file_get_contents($file))->toBe('mine');

		expect($tester->execute(['collections' => ['pkgcli-share'], '--name' => 'Kit', '--output' => $file, '--force' => true]))->toBe(0);
		expect(file_get_contents($file))->toStartWith('PK');
	});

	it('says what is wrong with a share it cannot make', function (): void {
		$tester = packageTester($this->app, 'package:share');

		expect($tester->execute(['collections' => ['pkgcli-share']]))->toBe(1);
		expect($tester->getDisplay())->toContain('Give the package a name with --name.');

		expect($tester->execute(['collections' => ['pkgcli-nowhere'], '--name' => 'Kit', '--output' => $this->out]))->toBe(1);
		expect($tester->getDisplay())->toContain('There is no collection "pkgcli-nowhere" on this site.');
		expect(glob($this->out . '/*'))->toBe([]);
	});

	it('lists the collections and says which can be shared', function (): void {
		$tester = packageTester($this->app, 'package:share');

		expect($tester->execute(['--list' => true, '--json' => true]))->toBe(0);
		$rows = array_column(json_decode($tester->getDisplay(), true), null, 'id');

		expect($rows['pkgcli-share'])->toMatchArray(['schema' => 'pkgcli-share', 'objects' => 1, 'reason' => '']);
	});
});
