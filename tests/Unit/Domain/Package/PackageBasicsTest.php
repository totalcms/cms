<?php

declare(strict_types=1);

use TotalCMS\Domain\Extension\Service\Install\ExtensionInstaller;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Data\PackageManifest;
use TotalCMS\Domain\Package\Install\Repository\InstalledPackages;
use TotalCMS\Domain\Package\Install\Service\PackageDownloader;
use TotalCMS\Domain\Package\Install\Service\PackageHosts;
use TotalCMS\Domain\Package\Install\Service\PackageReader;
use TotalCMS\Domain\Package\Theme\Service\ThemeArchive;
use TotalCMS\Domain\Security\Upload\FileUploadValidator;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpResponse;
use TotalCMS\Support\RemoteFileDownloader;

// The parts of a package install that need no site: the manifest, the list of
// hosts the admin may download from, the download-and-check, and working out
// what a file is.

/** @param list<string> $allowHosts */
function packageConfig(array $allowHosts = []): Config
{
	$config           = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->tmpdir   = tcmsTestTempDir('tcms-package');
	$config->packages = ['allowHosts' => $allowHosts];
	mkdir($config->tmpdir, 0755, true);

	return $config;
}

/** A downloader whose every request answers with $body. */
function packageDownloader(string $body, int $status = 200, ?Config $config = null): PackageDownloader
{
	$config ??= packageConfig();

	return new PackageDownloader(
		new RemoteFileDownloader($config, stubPublicHttp(createMockHttpClient(new HttpResponse($status, $body)))),
		new PackageHosts($config),
	);
}

function packageCode(Closure $fn): string
{
	try {
		$fn();
	} catch (PackageException $e) {
		return $e->codeName;
	}

	return '';
}

afterEach(function (): void {
	cleanPackageFixtures();
});

describe('PackageManifest', function (): void {
	it('reads a manifest and fills what it leaves out from the JumpStart', function (): void {
		$manifest = PackageManifest::fromArray(
			PackageKind::JumpStart,
			['format' => 1, 'id' => 'Acme/Coffee-Shop', 'requires' => ['commerce', 7]],
			['name' => 'Coffee Shop', 'version' => '1.2.0', 'description' => 'Menu and hours.'],
		);

		expect($manifest->id)->toBe('acme/coffee-shop');
		expect($manifest->name)->toBe('Coffee Shop');
		expect($manifest->version)->toBe('1.2.0');
		expect($manifest->requires)->toBe(['commerce']);
		expect($manifest->unknownRequirements())->toBe([]);
	});

	it('refuses a package made for a newer package layout', function (): void {
		$code = packageCode(static fn () => PackageManifest::fromArray(PackageKind::JumpStart, ['format' => PackageManifest::FORMAT + 1]));

		expect($code)->toBe(PackageException::UNSUPPORTED_FORMAT);
	});

	it('refuses an id that is not vendor/name, and a kind its contents do not match', function (): void {
		expect(packageCode(static fn () => PackageManifest::fromArray(PackageKind::JumpStart, ['id' => '../etc'])))->toBe(PackageException::INVALID_PACKAGE);
		expect(packageCode(static fn () => PackageManifest::fromArray(PackageKind::JumpStart, ['kind' => 'extension'])))->toBe(PackageException::INVALID_PACKAGE);
	});

	it('names a requirement this version does not know', function (): void {
		$manifest = PackageManifest::fromArray(PackageKind::JumpStart, ['requires' => ['commerce', 'bookings']]);

		expect($manifest->unknownRequirements())->toBe(['bookings']);
	});
});

describe('PackageHosts', function (): void {
	it('allows totalcms.co and its subdomains over https, and nothing that only looks like them', function (): void {
		$hosts = new PackageHosts(packageConfig());

		expect($hosts->allows('https://totalcms.co/store/a.zip'))->toBeTrue();
		expect($hosts->allows('https://downloads.TotalCMS.co/a.zip'))->toBeTrue();
		expect($hosts->allows('http://totalcms.co/a.zip'))->toBeFalse();
		expect($hosts->allows('https://eviltotalcms.co/a.zip'))->toBeFalse();
		expect($hosts->allows('https://totalcms.co.evil.example/a.zip'))->toBeFalse();
		expect($hosts->allows('https://evil.example/totalcms.co/a.zip'))->toBeFalse();
		expect($hosts->allows('not a url'))->toBeFalse();
	});

	it('allows a host the operator added', function (): void {
		$hosts = new PackageHosts(packageConfig([' Packages.Example.com ']));

		expect($hosts->allows('https://packages.example.com/a.zip'))->toBeTrue();
		expect($hosts->allows('https://other.example.com/a.zip'))->toBeFalse();
	});
});

describe('PackageDownloader', function (): void {
	it('returns the file when its SHA-256 matches', function (): void {
		$path = packageDownloader('package bytes')->fetch('https://example.com/a.zip', strtoupper(hash('sha256', 'package bytes')));

		expect(file_get_contents($path))->toBe('package bytes');
	});

	it('deletes the download and refuses when the SHA-256 does not match', function (): void {
		$config = packageConfig();
		$code   = packageCode(static fn () => packageDownloader('other bytes', 200, $config)->fetch('https://example.com/a.zip', hash('sha256', 'package bytes')));

		expect($code)->toBe(PackageException::HASH_MISMATCH);
		expect(glob($config->tmpdir . '/*'))->toBe([]);
	});

	it('asks for a SHA-256 before it downloads anything', function (): void {
		expect(packageCode(static fn () => packageDownloader('x')->fetch('https://example.com/a.zip', '')))->toBe(PackageException::SHA256_REQUIRED);
		expect(packageCode(static fn () => packageDownloader('x')->fetch('https://example.com/a.zip', 'abc123')))->toBe(PackageException::SHA256_REQUIRED);
	});

	it('holds the admin to the allowed hosts, and not the command line', function (): void {
		$hash = hash('sha256', 'x');

		expect(packageCode(static fn () => packageDownloader('x')->fetch('https://example.com/a.zip', $hash, true)))->toBe(PackageException::HOST_NOT_ALLOWED);
		expect(packageDownloader('x')->fetch('https://totalcms.co/a.zip', $hash, true))->toBeFile();
		expect(packageDownloader('x')->fetch('https://example.com/a.zip', $hash))->toBeFile();
	});

	it('reports a failed download as one', function (): void {
		$code = packageCode(static fn () => packageDownloader('', 404)->fetch('https://example.com/a.zip', hash('sha256', 'x')));

		expect($code)->toBe(PackageException::DOWNLOAD_FAILED);
	});
});

describe('PackageReader', function (): void {
	beforeEach(function (): void {
		// No extension zip is read in these tests but one; that one stubs plan().
		// The site has installed no package, unless a test says which.
		$this->installed = [];
		$installed       = $this->createStub(InstalledPackages::class);
		$installed->method('get')->willReturnCallback(fn (string $id): ?array => $this->installed[$id] ?? null);
		$this->reader = new PackageReader(
			(new ReflectionClass(ExtensionInstaller::class))->newInstanceWithoutConstructor(),
			new ThemeArchive(new FileUploadValidator()),
			$installed,
		);
	});

	it('reads a JumpStart zip with its manifest', function (): void {
		$zip = buildTestZip([
			'manifest.json'  => json_encode(['format' => 1, 'id' => 'acme/coffee-shop', 'name' => 'Coffee Shop', 'version' => '2.0.0']),
			'jumpstart.json' => json_encode(['name' => 'Coffee', 'version' => '1.0.0', 'objects' => []]),
			'.DS_Store'      => 'x',
		], 'tcms-package');

		$contents = $this->reader->read($zip);

		expect($contents->kind())->toBe(PackageKind::JumpStart);
		expect($contents->manifest->id)->toBe('acme/coffee-shop');
		expect($contents->manifest->version)->toBe('2.0.0');
		expect($contents->definition)->toHaveKey('objects');
	});

	it('reads a JumpStart zip that wraps everything in one folder, with no manifest', function (): void {
		$zip = buildTestZip(['coffee/jumpstart.json' => json_encode(['name' => 'Coffee', 'version' => '1.0.0'])], 'tcms-package');

		$contents = $this->reader->read($zip);

		expect($contents->manifest->name)->toBe('Coffee');
		expect($contents->manifest->id)->toBe('');
	});

	it('reads a JumpStart file that is not zipped', function (): void {
		$dir = tcmsTestTempDir('tcms-package');
		mkdir($dir, 0755, true);
		file_put_contents($dir . '/kit.json', json_encode(['name' => 'Kit', 'schemas' => []]));

		$contents = $this->reader->read($dir . '/kit.json');

		expect($contents->kind())->toBe(PackageKind::JumpStart);
		expect($contents->manifest->name)->toBe('Kit');
	});

	it('refuses a file that is neither, and a zip with nothing to install', function (): void {
		$dir = tcmsTestTempDir('tcms-package');
		mkdir($dir, 0755, true);
		file_put_contents($dir . '/photo.jpg', random_bytes(64));
		$zip = buildTestZip(['readme.txt' => 'hello'], 'tcms-package');

		expect(packageCode(fn () => $this->reader->read($dir . '/photo.jpg')))->toBe(PackageException::INVALID_PACKAGE);
		expect(packageCode(fn () => $this->reader->read($zip)))->toBe(PackageException::INVALID_PACKAGE);
	});

	it('refuses a manifest written for a newer package layout', function (): void {
		$zip = buildTestZip([
			'manifest.json'  => json_encode(['format' => 99]),
			'jumpstart.json' => json_encode(['name' => 'Coffee']),
		], 'tcms-package');

		expect(packageCode(fn () => $this->reader->read($zip)))->toBe(PackageException::UNSUPPORTED_FORMAT);
	});

	it('reads a zip with templates beside its manifest as a theme, and counts what it holds', function (): void {
		$contents = $this->reader->read(themePackage([], [
			'macros/buttons.twig'  => '{% macro b() %}{% endmacro %}',
			'assets/css/site.css'  => 'body{}',
			'assets/run.php'       => '<?php',
			'pages/notes.txt'      => 'not a template',
			'files/hero.jpg'       => 'jpg',
			'jumpstart.json'       => json_encode(['objects' => []]),
		]));

		expect($contents->kind())->toBe(PackageKind::Theme);
		expect($contents->manifest->id)->toBe('acme/aurora');
		expect($contents->definition)->toBe(['objects' => []]);
		expect($contents->files?->size('files/hero.jpg'))->toBe(3);
		expect($contents->theme)->toMatchObject(['prefix' => '', 'templates' => 3, 'assets' => 1, 'assetBytes' => 6, 'leftOut' => 2, 'installed' => false, 'existingVersion' => null]);
		expect($contents->theme->templateFiles)->toEqualCanonicalizing(['layouts/default.twig', 'pages/home.twig', 'macros/buttons.twig']);
		expect($contents->theme->assetFiles)->toBe(['css/site.css' => 6]);
	});

	it('says which version of the theme the site installed before', function (): void {
		$this->installed = ['acme/aurora' => ['kind' => 'theme', 'id' => 'acme/aurora', 'version' => '0.9.0']];

		$theme = $this->reader->read(themePackage([], [], 'aurora/'))->theme;

		expect($theme)->toMatchObject(['prefix' => 'aurora/', 'installed' => true, 'existingVersion' => '0.9.0']);
		expect($theme->templateFiles)->toEqualCanonicalizing(['layouts/default.twig', 'pages/home.twig']);
	});

	it('reads templates without a layouts or pages folder as a JumpStart, not a theme', function (): void {
		$zip = buildTestZip([
			'manifest.json'     => json_encode(['format' => 1, 'name' => 'Kit']),
			'jumpstart.json'    => json_encode(['objects' => []]),
			'partials/nav.twig' => '<nav></nav>',
		], 'tcms-package');

		expect($this->reader->read($zip)->kind())->toBe(PackageKind::JumpStart);
	});

	it('refuses a theme that is too large to be a theme', function (): void {
		$entries = [];
		for ($i = 0; $i <= ThemeArchive::MAX_ENTRIES; $i++) {
			$entries["assets/img/{$i}.svg"] = '';
		}

		expect(packageCode(fn () => $this->reader->read(themePackage([], $entries))))->toBe(PackageException::INVALID_PACKAGE);
	});
});
