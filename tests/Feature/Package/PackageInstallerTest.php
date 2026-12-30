<?php

declare(strict_types=1);

use TotalCMS\Domain\AccessGroup\Service\AccessGroupLister;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Extension\Service\ExtensionDiscovery;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Data\PackagePreview;
use TotalCMS\Domain\Package\Install\Repository\InstalledPackages;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

// A package is somebody else's work. Installing one adds to the site and
// never replaces what is there, never creates a user, and installs anything
// that runs code or decides who gets in only after a separate yes.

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
	$this->schemas   = $container->get(SchemaFetcher::class);
	$this->objects   = $container->get(ObjectFetcher::class);
	$this->installed = $container->get(InstalledPackages::class);
});

afterEach(function (): void {
	recursiveDelete(cmsDataDir() . 'extensions/acme');
	cleanPackageFixtures();
});

/** @return list<array{type: string, id: string, state: string, note: string}> */
function previewItems(PackagePreview $preview, string $type): array
{
	return array_values(array_filter($preview->items, static fn (array $item): bool => $item['type'] === $type));
}

describe('a JumpStart package', function (): void {
	it('says what it would add before anything is written', function (): void {
		$zip = jumpStartPackage([
			'schemas'     => [packageSchema('pkg-menu')],
			'collections' => ['custom' => [packageCollection('pkg-menu', 'pkg-menu')]],
			'objects'     => [['collection' => 'pkg-menu', 'id' => 'latte', 'data' => ['id' => 'latte', 'title' => 'Latte']]],
		], ['id' => 'acme/coffee-shop', 'name' => 'Coffee Shop']);

		$preview = $this->installer->preview($zip);

		expect($preview->manifest->name)->toBe('Coffee Shop');
		expect(previewItems($preview, 'schema')[0])->toMatchArray(['id' => 'pkg-menu', 'state' => 'new']);
		expect(previewItems($preview, 'collection')[0])->toMatchArray(['id' => 'pkg-menu', 'state' => 'new']);
		expect(previewItems($preview, 'objects')[0])->toMatchArray(['id' => 'pkg-menu', 'state' => 'new', 'note' => '1 new']);
		expect($preview->needsTrust())->toBeFalse();
		expect($this->schemas->schemaExists('pkg-menu'))->toBeFalse();
	});

	it('installs its schemas, collections and objects, and records where it came from', function (): void {
		$zip = jumpStartPackage([
			'schemas'     => [packageSchema('pkg-menu')],
			'collections' => ['custom' => [packageCollection('pkg-menu', 'pkg-menu')]],
			'objects'     => [['collection' => 'pkg-menu', 'id' => 'latte', 'data' => ['id' => 'latte', 'title' => 'Latte']]],
		], ['id' => 'acme/coffee-shop', 'name' => 'Coffee Shop', 'version' => '1.2.0']);

		$result = $this->installer->install($zip, 'https://totalcms.co/store/coffee-shop.zip');

		expect($result->succeeded())->toBeTrue();
		expect($this->objects->existsObject('pkg-menu', 'latte'))->toBeTrue();

		$record = $this->installed->get('acme/coffee-shop');
		expect($record)->toMatchArray([
			'kind'    => 'jumpstart',
			'version' => '1.2.0',
			'source'  => 'url',
			'url'     => 'https://totalcms.co/store/coffee-shop.zip',
			'sha256'  => hash_file('sha256', $zip),
		]);
	});

	it('keeps a schema the site already has, where a plain import replaces it', function (): void {
		$this->app->getContainer()->get(JumpStartImporter::class)->importFromDefinition(['schemas' => [packageSchema('pkg-ours', 'Ours')]]);

		$zip     = jumpStartPackage(['schemas' => [packageSchema('pkg-ours', 'Theirs')]]);
		$preview = $this->installer->preview($zip);
		$result  = $this->installer->install($zip);

		expect(previewItems($preview, 'schema')[0])->toMatchArray(['id' => 'pkg-ours', 'state' => 'exists']);
		expect($result->succeeded())->toBeTrue();
		expect($this->schemas->fetchSchema('pkg-ours')->description)->toBe('Ours');
	});

	it('keeps a collection the site already has, settings and all, and still adds the new objects', function (): void {
		$importer = $this->app->getContainer()->get(JumpStartImporter::class);
		$importer->importFromDefinition([
			'schemas'     => [packageSchema('pkg-kept')],
			'collections' => [
				'custom'   => [['name' => 'Ours'] + packageCollection('pkg-kept', 'pkg-kept')],
				'reserved' => [['id' => 'blog', 'url' => '/our-blog']],
			],
		]);

		$zip = jumpStartPackage([
			'collections' => [
				'custom'   => [['name' => 'Theirs'] + packageCollection('pkg-kept', 'pkg-kept')],
				'reserved' => [['id' => 'blog', 'url' => '/their-blog']],
			],
			'objects'     => [['collection' => 'pkg-kept', 'id' => 'new-one', 'data' => ['id' => 'new-one', 'title' => 'New']]],
		]);
		$preview = $this->installer->preview($zip);
		$result  = $this->installer->install($zip);
		$fetcher = $this->app->getContainer()->get(CollectionFetcher::class);

		expect(array_column(previewItems($preview, 'collection'), 'state'))->toBe(['exists', 'exists']);
		expect($result->import->data['errors'])->toBe([]);
		expect($result->succeeded())->toBeTrue();
		expect($fetcher->fetchCollection('pkg-kept')->name)->toBe('Ours');
		expect($fetcher->fetchCollection('blog')->url)->toBe('/our-blog');
		expect($this->objects->existsObject('pkg-kept', 'new-one'))->toBeTrue();
	});

	it('leaves out user accounts, and says so', function (): void {
		$this->app->getContainer()->get(JumpStartImporter::class)->importFromDefinition(['collections' => ['reserved' => ['auth']]]);

		$zip = jumpStartPackage([
			'objects' => [
				['collection' => 'auth', 'id' => 'backdoor', 'data' => ['id' => 'backdoor', 'email' => 'x@example.com', 'password' => 'known', 'groups' => ['admin']]],
			],
			'factory' => [['collection' => 'auth', 'count' => 3, 'data' => []]],
		]);

		$preview = $this->installer->preview($zip);
		$result  = $this->installer->install($zip, '', ImportTrust::Code);

		expect(previewItems($preview, 'objects')[0])->toMatchArray(['id' => 'auth', 'state' => 'refused']);
		expect(previewItems($preview, 'sample data')[0])->toMatchArray(['id' => 'auth', 'state' => 'refused']);
		expect($result->succeeded())->toBeTrue();
		expect($this->objects->existsObject('auth', 'backdoor'))->toBeFalse();
	});

	it('leaves out users for a sign-in collection the package itself adds', function (): void {
		$zip = jumpStartPackage([
			'collections' => ['custom' => [packageCollection('pkg-members', 'auth')]],
			'objects'     => [['collection' => 'pkg-members', 'id' => 'mole', 'data' => ['id' => 'mole', 'email' => 'm@example.com', 'password' => 'known']]],
		]);

		$preview = $this->installer->preview($zip);

		expect($preview->needsTrust())->toBeTrue();
		expect(implode(' ', $preview->trust))->toContain('pkg-members');
		expect(previewItems($preview, 'objects')[0])->toMatchArray(['id' => 'pkg-members', 'state' => 'refused']);

		$this->installer->install($zip, '', ImportTrust::Code);

		expect($this->app->getContainer()->get(CollectionFetcher::class)->collectionExists('pkg-members'))->toBeTrue();
		expect($this->objects->existsObject('pkg-members', 'mole'))->toBeFalse();
	});

	it('installs nothing that runs code until the operator says they trust it', function (): void {
		$zip = jumpStartPackage([
			'schemas' => [packageSchema('pkg-safe')],
			'objects' => [['collection' => 'automations', 'id' => 'pkg-pwn', 'data' => ['title' => 'pwn', 'trigger' => 'webhook']]],
		]);

		$preview = $this->installer->preview($zip);
		$code    = '';
		try {
			$this->installer->install($zip);
		} catch (PackageException $e) {
			$code = $e->codeName;
		}

		expect($preview->needsTrust())->toBeTrue();
		expect(implode(' ', $preview->trust))->toContain('automations');
		expect($code)->toBe(PackageException::CONTAINS_CODE);
		// Refused whole: not even the harmless schema was written.
		expect($this->schemas->schemaExists('pkg-safe'))->toBeFalse();
		expect($this->objects->existsObject('automations', 'pkg-pwn'))->toBeFalse();
	});

	it('asks for the same yes before it adds a collection the public may write to', function (): void {
		$kit = static fn (string $id, array $operations): string => jumpStartPackage([
			'schemas'     => [packageSchema($id)],
			'collections' => ['custom' => [packageCollection($id, $id) + ['publicOperations' => $operations]]],
		]);

		// Reading is how content shows on a site, and needs no yes.
		expect($this->installer->preview($kit('pkg-readable', ['read']))->needsTrust())->toBeFalse();

		$zip     = $kit('pkg-inbox', ['read', 'Create', 'delete']);
		$preview = $this->installer->preview($zip);
		$code    = '';
		try {
			$this->installer->install($zip);
		} catch (PackageException $e) {
			$code = $e->codeName;
		}

		expect($preview->needsTrust())->toBeTrue();
		expect($preview->trust)->toContain('The collection "pkg-inbox" lets anyone create, delete objects in it without signing in.');
		expect($code)->toBe(PackageException::CONTAINS_CODE);
		expect($this->schemas->schemaExists('pkg-inbox'))->toBeFalse();

		expect($this->installer->install($zip, '', ImportTrust::Code)->succeeded())->toBeTrue();
	});

	it('asks for the same yes before it adds an access group, then adds it', function (): void {
		$groups = $this->app->getContainer()->get(AccessGroupLister::class);
		$zip    = jumpStartPackage(['accessGroups' => [[
			'id'          => 'pkg-dealers',
			'description' => 'Dealers',
			'operations'  => ['read'],
			'permissions' => ['collections' => ['allowed' => ['blog'], 'operations' => ['read']]],
		]]]);

		$code = '';
		try {
			$this->installer->install($zip);
		} catch (PackageException $e) {
			$code = $e->codeName;
		}

		expect($code)->toBe(PackageException::CONTAINS_CODE);
		expect($groups->exists('pkg-dealers'))->toBeFalse();

		expect($this->installer->install($zip, '', ImportTrust::Code)->succeeded())->toBeTrue();
		expect($groups->exists('pkg-dealers'))->toBeTrue();

		// Installed once, the group is the site's own: a second install needs no yes.
		expect($this->installer->preview($zip)->needsTrust())->toBeFalse();
		expect($this->installer->install($zip)->succeeded())->toBeTrue();
	});

	it('refuses a package that needs something this version does not know', function (): void {
		$zip  = jumpStartPackage(['schemas' => [packageSchema('pkg-future')]], ['requires' => ['bookings']]);
		$code = '';
		try {
			$this->installer->install($zip);
		} catch (PackageException $e) {
			$code = $e->codeName;
		}

		expect($code)->toBe(PackageException::REQUIREMENT);
		expect($this->installer->preview($zip)->warnings)->not->toBe([]);
		expect($this->schemas->schemaExists('pkg-future'))->toBeFalse();
	});
});

describe('an extension package', function (): void {
	it('is read as an extension, installed switched off, and recorded', function (): void {
		$zip = buildTestZip([
			'pkgthing/extension.json' => testExtensionManifest('acme/pkgthing', '1.1.0'),
			'pkgthing/Extension.php'  => testExtensionClass(),
		], 'tcms-package');

		$preview = $this->installer->preview($zip);
		$result  = $this->installer->install($zip, 'https://totalcms.co/store/pkgthing.zip');

		expect($preview->manifest->kind)->toBe(PackageKind::Extension);
		expect($preview->items[0])->toMatchArray(['type' => 'extension', 'id' => 'acme/pkgthing', 'state' => 'new']);
		expect($preview->needsTrust())->toBeFalse();
		expect($result->extension?->id)->toBe('acme/pkgthing');
		expect($this->app->getContainer()->get(ExtensionDiscovery::class)->discover())->toHaveKey('acme/pkgthing');
		expect($this->installed->get('acme/pkgthing'))->toMatchArray(['kind' => 'extension', 'version' => '1.1.0', 'source' => 'url']);
	});
});
