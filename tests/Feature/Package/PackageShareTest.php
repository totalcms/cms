<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionRemover;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Data\ShareRequest;
use TotalCMS\Domain\Package\PackageException;
use TotalCMS\Domain\Package\Service\PackageInstaller;
use TotalCMS\Domain\Package\Service\PackageSharer;
use TotalCMS\Domain\Schema\Service\SchemaRemover;
use TotalCMS\Support\Config;

// Sharing is the other end of a package install: collections somebody built,
// packed into the zip the install takes. Schemas follow the collections,
// content goes only when asked for, and nothing that says who may reach the
// site, or that is a secret, leaves it.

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
	$this->sharer    = $container->get(PackageSharer::class);
	$this->objects   = $container->get(ObjectFetcher::class);
	$this->photo     = (string)file_get_contents(__DIR__ . '/../../test-data/test-image.jpg');
	$this->made      = [];
});

afterEach(function (): void {
	foreach ($this->made as $zip) {
		@unlink($zip);
	}
	cleanPackageFixtures();
});

/**
 * Put a menu on the site the way somebody would have built it: a schema with
 * media fields, a secret and a card, a collection with access settings, and
 * one drink with its pictures.
 */
function buildShareMenu(PackageInstaller $installer, string $photo, string $id): void
{
	$schema               = packageMediaSchema($id);
	$schema['properties'] += [
		'apikey' => ['type' => 'string', 'field' => 'secret', 'label' => 'API key'],
		'badge'  => ['$ref' => 'https://www.totalcms.co/schemas/properties/card.json', 'field' => 'card', 'schemaref' => "https://www.totalcms.co/schemas/{$id}-badge.json"],
	];
	$schema['inheritFrom'] = ["{$id}-base"];

	$badge               = packageSchema("{$id}-badge");
	$badge['properties'] = [
		'label' => ['type' => 'string', 'field' => 'text', 'label' => 'Label'],
		'token' => ['type' => 'string', 'field' => 'secret', 'label' => 'Token'],
		'icon'  => ['$ref' => 'https://www.totalcms.co/schemas/properties/image.json', 'field' => 'image', 'label' => 'Icon'],
	];
	$base                        = packageSchema("{$id}-base");
	$base['properties']['origin'] = ['type' => 'string', 'field' => 'text', 'label' => 'Origin'];

	$zip = jumpStartPackage([
		'schemas'     => [$base, $badge, $schema],
		'collections' => ['custom' => [packageCollection($id, $id) + ['url' => "/{$id}/{id}", 'groups' => ['staff'], 'publicOperations' => ['read', 'create']]]],
		'objects'     => [[
			'collection' => $id,
			'id'         => 'latte',
			'data'       => ['id' => 'latte', 'title' => 'Latte', 'origin' => 'Italy', 'apikey' => 'top-secret', 'badge' => ['label' => 'Gold', 'token' => 'card-secret']],
		]],
		'files' => [
			['collection' => $id, 'id' => 'latte', 'property' => 'image', 'file' => 'files/latte.jpg', 'meta' => ['alt' => 'A latte', 'credit' => ['author' => 'Nadin']]],
			['collection' => $id, 'id' => 'latte', 'property' => 'gallery', 'file' => 'files/one.jpg'],
			['collection' => $id, 'id' => 'latte', 'property' => 'gallery', 'file' => 'files/two.jpg', 'meta' => ['alt' => 'Second']],
			['collection' => $id, 'id' => 'latte', 'property' => 'depot', 'file' => 'files/allergens.txt', 'folder' => 'guides'],
			['collection' => $id, 'id' => 'latte', 'property' => 'badge', 'file' => 'files/icon.jpg', 'child' => 'icon'],
		],
	], ['name' => 'Menu'], [
		'files/latte.jpg'     => $photo,
		'files/one.jpg'       => $photo,
		'files/two.jpg'       => $photo,
		'files/allergens.txt' => 'Milk',
		'files/icon.jpg'      => $photo,
	]);

	// The collection arrives open to public writing, which is the installer's to allow.
	$result = $installer->install($zip, '', true);
	if (!$result->succeeded()) {
		throw new RuntimeException('The fixture did not install: ' . json_encode($result->import->data['errors'] ?? []));
	}
}

/** @return array{manifest: array<string,mixed>, jumpstart: array<string,mixed>, names: list<string>} */
function readShare(string $zipPath): array
{
	$zip = new ZipArchive();
	$zip->open($zipPath);
	$names = [];
	for ($i = 0; $i < $zip->numFiles; $i++) {
		$names[] = (string)$zip->getNameIndex($i);
	}
	sort($names);
	$read = [
		'manifest'  => json_decode((string)$zip->getFromName('manifest.json'), true),
		'jumpstart' => json_decode((string)$zip->getFromName('jumpstart.json'), true),
		'names'     => $names,
	];
	$zip->close();

	return $read;
}

it('shares the collection and the schemas behind it, and no content unless asked', function (): void {
	buildShareMenu($this->installer, $this->photo, 'share-plain');

	$result       = $this->sharer->share(new ShareRequest('Coffee Shop', ['share-plain'], description: 'A menu.', id: 'Acme/Coffee-Shop'));
	$this->made[] = $result->path;
	$share        = readShare($result->path);

	expect($result->filename)->toBe('coffee-shop-1.0.0.zip');
	expect($share['names'])->toBe(['jumpstart.json', 'manifest.json']);
	expect($share['manifest'])->toMatchArray(['format' => 1, 'kind' => 'jumpstart', 'id' => 'acme/coffee-shop', 'name' => 'Coffee Shop', 'version' => '1.0.0', 'description' => 'A menu.']);

	// The parent and the card's schema come first: each is there when the next needs it.
	expect($result->schemas)->toBe(['share-plain-base', 'share-plain-badge', 'share-plain']);
	expect(array_column($share['jumpstart']['schemas'], 'id'))->toBe(['share-plain-base', 'share-plain-badge', 'share-plain']);
	expect($share['jumpstart']['schemas'][2]['inheritFrom'])->toBe(['share-plain-base']);
	expect($share['jumpstart']['objects'])->toBe([]);
	expect($share['jumpstart'])->not->toHaveKey('files');
	expect($result->objects)->toBe(0);
});

it('keeps who may reach the collection at home', function (): void {
	buildShareMenu($this->installer, $this->photo, 'share-access');

	$result       = $this->sharer->share(new ShareRequest('Access', ['share-access']));
	$this->made[] = $result->path;
	$collection   = readShare($result->path)['jumpstart']['collections']['custom'][0];

	expect($collection)->toMatchArray(['id' => 'share-access', 'schema' => 'share-access', 'url' => '/share-access/{id}', 'labelSingular' => 'Item']);
	// Reading stays, because that is how the content shows on a site. Writing does not.
	expect($collection['publicOperations'])->toBe(['read']);
	foreach (['groups', 'format', 'count', 'totalObjects', 'lastUpdated', 'ownerProperty', 'accessCollection', 'publicRegistration', 'registrationGroups', 'mcp'] as $key) {
		expect($collection)->not->toHaveKey($key);
	}
});

it('shares content with its images, and the package installs on a site without it', function (): void {
	buildShareMenu($this->installer, $this->photo, 'share-full');

	$result       = $this->sharer->share(new ShareRequest('Full Menu', ['share-full'], content: true, version: '2.1.0'));
	$this->made[] = $result->path;
	$share        = readShare($result->path);
	$latte        = $share['jumpstart']['objects'][0];

	expect($result->filename)->toBe('full-menu-2.1.0.zip');
	expect([$result->objects, $result->files])->toBe([1, 5]);
	expect($result->bytes)->toBe(4 * strlen($this->photo) + 4);

	// The alt text an image took from its own caption travels like any other.
	// No secret leaves, at the top or inside the card, and no file reference either.
	expect($latte)->toMatchArray(['collection' => 'share-full', 'id' => 'latte']);
	expect($latte['data'])->toMatchArray(['title' => 'Latte', 'origin' => 'Italy']);
	expect($latte['data']['badge'])->toBe(['label' => 'Gold']);
	foreach (['id', 'apikey', 'image', 'gallery', 'file', 'depot'] as $key) {
		expect($latte['data'])->not->toHaveKey($key);
	}
	expect((string)json_encode($share['jumpstart']))->not->toContain('top-secret')->not->toContain('card-secret');

	expect($share['jumpstart']['files'])->toBe([
		['collection' => 'share-full', 'id' => 'latte', 'property' => 'image', 'file' => 'files/share-full/latte/image/latte.jpg', 'meta' => ['alt' => 'A latte', 'credit' => ['author' => 'Nadin']]],
		['collection' => 'share-full', 'id' => 'latte', 'property' => 'gallery', 'file' => 'files/share-full/latte/gallery/one.jpg', 'meta' => ['alt' => 'Screenshot']],
		['collection' => 'share-full', 'id' => 'latte', 'property' => 'gallery', 'file' => 'files/share-full/latte/gallery/two.jpg', 'meta' => ['alt' => 'Second']],
		['collection' => 'share-full', 'id' => 'latte', 'property' => 'depot', 'file' => 'files/share-full/latte/depot/guides/allergens.txt', 'folder' => 'guides'],
		['collection' => 'share-full', 'id' => 'latte', 'property' => 'badge', 'file' => 'files/share-full/latte/badge/icon/icon.jpg', 'child' => 'icon', 'meta' => ['alt' => 'Screenshot']],
	]);
	expect($share['names'])->toContain('files/share-full/latte/badge/icon/icon.jpg');

	// Take it off the site, objects and files too (deleting a collection
	// keeps its data folder), then install what was shared.
	$container = $this->app->getContainer();
	$container->get(CollectionRemover::class)->deleteCollection('share-full');
	recursiveDelete($container->get(Config::class)->datadir . '/share-full');
	$this->objects->clearCollectionCache('share-full');
	foreach (['share-full', 'share-full-badge', 'share-full-base'] as $schema) {
		$container->get(SchemaRemover::class)->deleteSchema($schema);
	}

	$preview = $this->installer->preview($result->path);
	expect($preview->needsTrust())->toBeFalse();
	expect($preview->trust)->toBe([]);

	$installed = $this->installer->install($result->path);
	$back      = $this->objects->fetchObject('share-full', 'latte')->toArray();

	expect($installed->succeeded())->toBeTrue();
	expect($installed->import->data['summary']['files_attached'])->toBe(5);
	expect($back)->toMatchArray(['title' => 'Latte', 'origin' => 'Italy']);
	expect($back['image'])->toMatchArray(['name' => 'latte.jpg', 'alt' => 'A latte']);
	expect(array_column($back['gallery'], 'name'))->toBe(['one.jpg', 'two.jpg']);
	expect($back['badge']['label'])->toBe('Gold');
	expect($back['badge']['icon']['name'])->toBe('icon.jpg');
	expect(is_file($container->get(Config::class)->datadir . '/share-full/latte/depot/guides/allergens.txt'))->toBeTrue();
});

it('shares content without its images when asked', function (): void {
	buildShareMenu($this->installer, $this->photo, 'share-bare');

	$result       = $this->sharer->share(new ShareRequest('Bare', ['share-bare'], content: true, files: false));
	$this->made[] = $result->path;
	$share        = readShare($result->path);

	expect([$result->objects, $result->files, $result->bytes])->toBe([1, 0, 0]);
	expect($share['names'])->toBe(['jumpstart.json', 'manifest.json']);
	expect($share['jumpstart'])->not->toHaveKey('files');
	expect($share['jumpstart']['objects'][0]['data'])->not->toHaveKey('image');
});

it('says which collections can be shared, and why the others cannot', function (): void {
	buildShareMenu($this->installer, $this->photo, 'share-list');
	$this->app->getContainer()->get(TotalCMS\Domain\Collection\Service\CollectionFetcher::class)->fetchOrCreateReserved('auth');

	$candidates = array_column($this->sharer->candidates(), null, 'id');

	expect($candidates['share-list'])->toMatchArray(['name' => 'Share-list', 'schema' => 'share-list', 'objects' => 1, 'reason' => '']);
	expect($candidates['auth']['reason'])->toBe('It holds user accounts.');
});

it('refuses what must not leave the site', function (string $collection, string $message): void {
	$container = $this->app->getContainer();
	$container->get(TotalCMS\Domain\Collection\Service\CollectionFetcher::class)->fetchOrCreateReserved($collection);

	expect(fn () => $this->sharer->share(new ShareRequest('Nope', [$collection], content: true)))
		->toThrow(PackageException::class, $message);
})->with([
	'users'       => ['auth', 'The collection "auth" cannot be shared. It holds user accounts.'],
	'automations' => ['automations', 'It is part of how this site runs, not content.'],
	'mail'        => ['mailer', 'It is part of how this site runs, not content.'],
]);

it('refuses pages, which need the templates a theme brings', function (): void {
	$zip = jumpStartPackage(['collections' => ['custom' => [packageCollection('share-pages', 'builder-page')]]], ['name' => 'Pages']);
	expect($this->installer->install($zip)->succeeded())->toBeTrue();

	expect(fn () => $this->sharer->share(new ShareRequest('Nope', ['share-pages'])))
		->toThrow(PackageException::class, 'The collection "share-pages" cannot be shared. Pages need their templates, and templates are code. Pages travel in a theme.');
});

it('refuses a share it cannot make sense of', function (array $arguments, string $message): void {
	buildShareMenu($this->installer, $this->photo, 'share-ask');

	expect(fn () => $this->sharer->share(new ShareRequest(...$arguments)))->toThrow(PackageException::class, $message);
})->with([
	'no name'            => [['name' => ' ', 'collections' => ['share-ask']], 'Give the share a name.'],
	'no collection'      => [['name' => 'Kit', 'collections' => [' ']], 'Choose at least one collection to share.'],
	'unknown collection' => [['name' => 'Kit', 'collections' => ['share-ask', 'share-nowhere']], 'There is no collection "share-nowhere" on this site.'],
	'a malformed id'     => [['name' => 'Kit', 'collections' => ['share-ask'], 'id' => 'coffee shop'], 'The package id must look like vendor/name'],
]);
