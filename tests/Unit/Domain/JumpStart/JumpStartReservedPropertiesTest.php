<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Property\Service\PropertyMetaResolver;

/**
 * A starter's entry for a reserved collection can carry `properties`: the
 * per-property settings of that collection, beside `url`, `sortBy` and the
 * rest. They are merged into what the collection already has, per property
 * and per setting, so a kit that sets one thing on one field does not undo
 * what the site set on another.
 */
beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	recursiveDelete(cmsDataDir());
	$this->setUpApp(bootstrap());

	$container      = $this->app->getContainer();
	$this->importer = $container->get(JumpStartImporter::class);
	$this->saver    = $container->get(CollectionSaver::class);
	$this->settings = fn (string $property): array => $container->get(PropertyMetaResolver::class)->resolveSettings('blog', $property);
	$this->stored   = function () use ($container): array {
		$fetcher = $container->get(CollectionFetcher::class);
		$fetcher->clearCache('blog');

		return $fetcher->fetchCollection('blog')?->toArray() ?? [];
	};

	/** Import an entry for the blog collection, as a starter's jumpstart.json has it. */
	$this->import = fn (string|array $entry, bool $sync = false) => $this->importer->importFromDefinition(
		['collections' => ['reserved' => [$entry]]],
		$sync,
	);
});

/** What a site has set on its blog before a kit arrives. */
const BLOG_OWN_PROPERTIES = [
	'gallery' => ['field' => 'gallery', 'settings' => ['maxFiles' => 12]],
	'image'   => ['field' => 'image', 'settings' => ['aspect' => '16:9', 'rules' => ['size' => ['max' => 2000], 'types' => ['jpg', 'png']]]],
];

test('a fresh import sets the settings of a property', function (): void {
	$result = ($this->import)(['id' => 'blog', 'properties' => ['image' => ['settings' => ['aspect' => '4:3']]]]);

	expect($result->success)->toBeTrue()
		->and(($this->settings)('image')['aspect'])->toBe('4:3')
		->and(($this->stored)()['properties'])->toBe(['image' => ['field' => 'image', 'settings' => ['aspect' => '4:3']]]);
});

test('on a collection that exists it keeps the other properties and the other settings', function (): void {
	($this->import)('blog');
	$this->saver->patchCollection('blog', ['properties' => BLOG_OWN_PROPERTIES]);

	$result = ($this->import)(['id' => 'blog', 'properties' => [
		'image' => ['label' => 'Cover', 'settings' => ['aspect' => '4:3', 'rules' => ['size' => ['min' => 400]]]],
	]]);

	$properties = ($this->stored)()['properties'];

	expect($result->success)->toBeTrue()
		->and($properties['gallery'])->toBe(BLOG_OWN_PROPERTIES['gallery'])
		->and($properties['image'])->toEqual([
			'field'    => 'image',
			'label'    => 'Cover',
			'settings' => ['aspect' => '4:3', 'rules' => ['size' => ['max' => 2000, 'min' => 400], 'types' => ['jpg', 'png']]],
		]);
});

test('a list in the settings is replaced, not merged item by item', function (): void {
	($this->import)('blog');
	$this->saver->patchCollection('blog', ['properties' => BLOG_OWN_PROPERTIES]);

	($this->import)(['id' => 'blog', 'properties' => ['image' => ['settings' => ['rules' => ['types' => ['webp']]]]]]);

	expect(($this->stored)()['properties']['image']['settings']['rules']['types'])->toBe(['webp']);
});

test('an entry that is only the id changes no property', function (): void {
	($this->import)('blog');
	$this->saver->patchCollection('blog', ['properties' => BLOG_OWN_PROPERTIES]);

	($this->import)('blog');

	expect(($this->stored)()['properties'])->toBe(BLOG_OWN_PROPERTIES);
});

test('an entry that sets other things leaves the properties as they are', function (): void {
	($this->import)('blog');
	$this->saver->patchCollection('blog', ['properties' => BLOG_OWN_PROPERTIES]);

	($this->import)(['id' => 'blog', 'url' => '/news/{id}']);

	$stored = ($this->stored)();

	expect($stored['properties'])->toBe(BLOG_OWN_PROPERTIES)
		->and($stored['url'])->toBe('/news/{id}');
});

test('an entry applies its url and its properties together', function (): void {
	$result = ($this->import)(['id' => 'blog', 'url' => '/blog/{id}', 'properties' => ['image' => ['settings' => ['aspect' => '4:3']]]]);

	$stored = ($this->stored)();

	expect($result->success)->toBeTrue()
		->and($stored['url'])->toBe('/blog/{id}')
		->and($stored['properties']['image']['settings'])->toBe(['aspect' => '4:3']);
});

test('a property the schema does not have is reported and the others are applied', function (): void {
	$result = ($this->import)(['id' => 'blog', 'url' => '/blog/{id}', 'properties' => [
		'nosuch' => ['settings' => ['a' => 1]],
		'image'  => ['settings' => ['aspect' => '4:3']],
	]]);

	$stored = ($this->stored)();

	expect($result->success)->toBeFalse()
		->and(implode("\n", $result->data['errors'] ?? []))->toContain('Collection blog: property nosuch is not in the blog schema')
		->and(array_keys($stored['properties']))->toBe(['image'])
		->and($stored['url'])->toBe('/blog/{id}');
});

test('properties that are not a list of properties are reported and nothing is lost', function (): void {
	($this->import)('blog');
	$this->saver->patchCollection('blog', ['properties' => BLOG_OWN_PROPERTIES]);

	$result = ($this->import)(['id' => 'blog', 'properties' => 'image']);

	expect($result->success)->toBeFalse()
		->and(implode("\n", $result->data['errors'] ?? []))->toContain('Collection blog: properties must be an object')
		->and(($this->stored)()['properties'])->toBe(BLOG_OWN_PROPERTIES);
});

test('a sync import still mirrors the properties of the source', function (): void {
	($this->import)('blog');
	$this->saver->patchCollection('blog', ['properties' => BLOG_OWN_PROPERTIES]);

	($this->import)(['id' => 'blog', 'properties' => ['image' => ['field' => 'image', 'settings' => ['aspect' => '4:3']]]], true);

	expect(($this->stored)()['properties'])->toBe(['image' => ['field' => 'image', 'settings' => ['aspect' => '4:3']]]);
});
