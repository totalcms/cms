<?php

declare(strict_types=1);

use TotalCMS\Domain\JumpStart\Data\ExportFile;
use TotalCMS\Domain\JumpStart\Service\Export\ObjectContent;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

// What one object looks like in a share: no passwords or secrets at any
// depth, no file references, and a list of the files that can travel.

/** @param array<string,array<string,mixed>> $properties */
function shareSchema(array $properties): SchemaData
{
	$schema             = (new ReflectionClass(SchemaData::class))->newInstanceWithoutConstructor();
	$schema->properties = $properties;

	return $schema;
}

/** @param array<string,SchemaData> $children schemas a card or deck may point at, by id */
function shareContent(array $children = []): ObjectContent
{
	$schemas = test()->createStub(SchemaFetcher::class);
	$schemas->method('fetchSchema')->willReturnCallback(
		static fn (string $id): SchemaData => $children[$id] ?? throw new RuntimeException('no schema ' . $id),
	);

	return new ObjectContent($schemas);
}

const SHARE_REF = 'https://www.totalcms.co/schemas/';

it('takes out passwords and secrets, and the object\'s own id', function (): void {
	$schema = shareSchema([
		'id'     => ['field' => 'id'],
		'title'  => ['field' => 'text'],
		'pin'    => ['field' => 'password'],
		'apikey' => ['type' => 'string', 'field' => 'secret'],
	]);

	$shared = shareContent()->of('drinks', 'latte', $schema, ['id' => 'latte', 'title' => 'Latte', 'pin' => '$2y$hash', 'apikey' => 'sk_live', 'extra' => 'kept']);

	expect($shared['data'])->toBe(['title' => 'Latte', 'extra' => 'kept']);
	expect($shared['files'])->toBe([]);
});

it('lists a depot\'s files with the folder each is in', function (): void {
	$schema = shareSchema(['docs' => ['field' => 'depot']]);
	$depot  = ['files' => [
		['name' => 'menu.pdf', 'mime' => 'application/pdf', 'comments' => 'Spring', 'download' => 'menu.pdf'],
		['name' => 'guides', 'mime' => 'folder', 'files' => [
			['name' => 'allergens.txt', 'mime' => 'text/plain', 'tags' => ['safety'], 'download' => 'Allergens.txt'],
			['name' => '2026', 'mime' => 'folder', 'files' => [['name' => 'prices.csv', 'mime' => 'text/csv']]],
		]],
	]];

	$shared = shareContent()->of('drinks', 'latte', $schema, ['docs' => $depot]);
	$files  = array_map(static fn (ExportFile $file): array => $file->toEntry() + ['source' => $file->source], $shared['files']);

	expect($shared['data'])->toBe([]);
	expect($files)->toBe([
		['collection' => 'drinks', 'id' => 'latte', 'property' => 'docs', 'file' => 'files/drinks/latte/docs/menu.pdf', 'meta' => ['comments' => 'Spring'], 'source' => 'drinks/latte/docs/menu.pdf'],
		['collection' => 'drinks', 'id' => 'latte', 'property' => 'docs', 'file' => 'files/drinks/latte/docs/guides/allergens.txt', 'folder' => 'guides', 'meta' => ['download' => 'Allergens.txt', 'tags' => ['safety']], 'source' => 'drinks/latte/docs/guides/allergens.txt'],
		['collection' => 'drinks', 'id' => 'latte', 'property' => 'docs', 'file' => 'files/drinks/latte/docs/guides/2026/prices.csv', 'folder' => 'guides/2026', 'source' => 'drinks/latte/docs/guides/2026/prices.csv'],
	]);
});

it('leaves out a file with a password on it, and every file of a depot that has one', function (): void {
	$schema = shareSchema(['file' => ['field' => 'file'], 'open' => ['field' => 'file'], 'vault' => ['field' => 'depot']]);

	$shared = shareContent()->of('drinks', 'latte', $schema, [
		'file'  => ['name' => 'recipe.pdf', 'password' => '$2y$hash', 'protected' => true],
		// `protected` alone is the default: downloads follow the collection's access rules.
		'open'  => ['name' => 'menu.pdf', 'password' => '', 'protected' => true],
		'vault' => ['password' => '$2y$hash', 'files' => [['name' => 'a.txt', 'mime' => 'text/plain'], ['name' => 'b.txt', 'mime' => 'text/plain']]],
	]);

	expect($shared['protected'])->toBe(3);
	expect(array_map(static fn (ExportFile $file): string => $file->path(), $shared['files']))->toBe(['files/drinks/latte/open/menu.pdf']);
	expect($shared['data'])->toBe([]);
});

it('cleans inside cards and deck items, and names the image in each', function (): void {
	$badge  = shareSchema(['label' => ['field' => 'text'], 'token' => ['field' => 'secret'], 'icon' => ['field' => 'image'], 'shots' => ['field' => 'gallery']]);
	$schema = shareSchema([
		'badge'  => ['field' => 'card', 'schemaref' => SHARE_REF . 'badge.json'],
		'slides' => ['field' => 'deck', 'deckref' => SHARE_REF . 'badge.json'],
		'loose'  => ['field' => 'card', 'schemaref' => SHARE_REF . 'gone.json'],
	]);

	$shared = shareContent(['badge' => $badge])->of('drinks', 'latte', $schema, [
		'badge'  => ['label' => 'Gold', 'token' => 't1', 'icon' => ['name' => 'gold.png', 'alt' => 'Gold', 'focalpoint' => ['x' => 50, 'y' => 50]], 'shots' => [['name' => 's.png']]],
		'slides' => [
			'one' => ['label' => 'One', 'token' => 't2', 'icon' => ['name' => 'one.png', 'focalpoint' => ['x' => 10, 'y' => 90]]],
			'two' => ['label' => 'Two', 'icon' => ['name' => '']],
		],
		'loose' => ['anything' => 'stays'],
	]);

	expect($shared['data'])->toBe([
		'badge'  => ['label' => 'Gold'],
		'slides' => ['one' => ['label' => 'One'], 'two' => ['label' => 'Two']],
		// No schema says what is in it, so there is nothing to take out.
		'loose'  => ['anything' => 'stays'],
	]);
	// A gallery inside a card cannot be put back, so it is left behind.
	expect(array_map(static fn (ExportFile $file): array => $file->toEntry(), $shared['files']))->toBe([
		['collection' => 'drinks', 'id' => 'latte', 'property' => 'badge', 'file' => 'files/drinks/latte/badge/icon/gold.png', 'child' => 'icon', 'meta' => ['alt' => 'Gold']],
		['collection' => 'drinks', 'id' => 'latte', 'property' => 'slides', 'file' => 'files/drinks/latte/slides/one/icon/one.png', 'child' => 'one/icon', 'meta' => ['focalpoint' => ['x' => 10, 'y' => 90]]],
	]);
});

it('leaves out what belongs to this site alone', function (): void {
	$schema = shareSchema(['title' => ['field' => 'text']]);

	$shared = shareContent()->of('dataviews', 'sales', $schema, ['id' => 'sales', 'title' => 'Sales', 'lastBuilt' => '2026-01-01', 'status' => 'ok']);

	expect($shared['data'])->toHaveKey('title');
	expect(array_intersect(array_keys($shared['data']), TotalCMS\Domain\Sync\Data\SyncableCollections::siteLocalFields('dataviews')))->toBe([]);
});
