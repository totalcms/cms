<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Engagement\Service\EngagementCollections;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\DeckCompatibilityChecker;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaLinter;
use TotalCMS\Domain\Schema\Service\SchemaValidator;

/*
 * schema:lint on a `rating` or `comments` field. A field that names a
 * collection that is not there, or a scale that is not a number, saves
 * cleanly and then every review route answers 403: the linter is where the
 * author finds out why.
 */

/**
 * A linter over one schema, `product`, with these properties beside `id`,
 * on a site with the collections `product-reviews` (reviews),
 * `shop-reviews` (a schema inheriting reviews), `product-comments`
 * (comments) and `products` (product).
 *
 * @param array<string,mixed> $properties
 * @param list<string>        $index
 *
 * @return array{errors: list<string>, warnings: list<string>}
 */
function lintEngagement(array $properties, array $index = []): array
{
	$schema              = new SchemaData();
	$schema->id          = 'product';
	$schema->description = 'Things members rate';
	$schema->properties  = ['id' => ['field' => 'id', 'label' => 'ID', 'help' => 'Slug', '$ref' => 'https://www.totalcms.co/schemas/properties/slug.json']] + $properties;
	$schema->required    = ['id'];
	$schema->index       = $index;

	$inherits = ['shop-review' => ['reviews']];

	$schemas = test()->createStub(SchemaFetcher::class);
	$schemas->method('fetchRawSchema')->willReturn($schema);
	$schemas->method('fetchSchema')->willReturn($schema);
	$schemas->method('schemaExists')->willReturn(true);
	$schemas->method('isOrInherits')->willReturnCallback(
		static fn (string $id, string $target): bool => $id === $target || in_array($target, $inherits[$id] ?? [], true)
	);

	$bySchema = ['product-reviews' => 'reviews', 'shop-reviews' => 'shop-review', 'product-comments' => 'comments', 'products' => 'product'];

	$collections = test()->createStub(CollectionFetcher::class);
	$collections->method('fetchCollection')->willReturnCallback(static function (string $id) use ($bySchema): ?CollectionData {
		if (!isset($bySchema[$id])) {
			return null;
		}
		$collection         = (new \ReflectionClass(CollectionData::class))->newInstanceWithoutConstructor();
		$collection->id     = $id;
		$collection->schema = $bySchema[$id];

		return $collection;
	});

	$validator = test()->createStub(SchemaValidator::class);
	$validator->method('validateSchema')->willReturn(true);

	return new SchemaLinter(
		$schemas,
		$validator,
		new DeckCompatibilityChecker(),
		new EngagementCollections($schemas, $collections, test()->createStub(CollectionLister::class)),
	)->lint('product');
}

/**
 * @param array<string,mixed> $settings
 *
 * @return array<string,mixed>
 */
function ratingProperty(array $settings = ['max' => 5, 'reviews' => 'product-reviews']): array
{
	return ['$ref' => 'https://www.totalcms.co/schemas/properties/rating.json', 'field' => 'rating', 'label' => 'Rating', 'help' => 'Kept from the reviews', 'serverOnly' => true, 'settings' => $settings];
}

/**
 * @param array<string,mixed> $settings
 *
 * @return array<string,mixed>
 */
function commentsProperty(array $settings = ['collection' => 'product-comments']): array
{
	return ['$ref' => 'https://www.totalcms.co/schemas/properties/comments.json', 'field' => 'comments', 'label' => 'Comments', 'help' => 'Kept from the comments', 'serverOnly' => true, 'settings' => $settings];
}

it('passes a rating and a comments field that are set up', function (): void {
	expect(lintEngagement(['rating' => ratingProperty(), 'comments' => commentsProperty()]))->toBe(['errors' => [], 'warnings' => []]);
});

it('passes a reviews collection whose schema inherits reviews', function (): void {
	expect(lintEngagement(['rating' => ratingProperty(['max' => 5, 'reviews' => 'shop-reviews'])])['errors'])->toBe([]);
});

it('refuses a max that is not a whole number of 1 or more', function (mixed $max): void {
	$errors = lintEngagement(['rating' => ratingProperty(['max' => $max, 'reviews' => 'product-reviews'])])['errors'];

	expect($errors)->toHaveCount(1)
		->and($errors[0])->toContain("Property 'rating'", 'max', 'whole number');
})->with([0, -5, '5', 2.5, true, null]);

it('refuses a reviews collection that does not exist', function (): void {
	$errors = lintEngagement(['rating' => ratingProperty(['max' => 5, 'reviews' => 'gone-reviews'])])['errors'];

	expect($errors)->toBe(["Property 'rating' names the collection 'gone-reviews', which does not exist."]);
});

it('refuses a reviews collection of another kind', function (string $collection): void {
	$errors = lintEngagement(['rating' => ratingProperty(['max' => 5, 'reviews' => $collection])])['errors'];

	expect($errors)->toBe(["Property 'rating' names the collection '{$collection}', whose schema is not 'reviews' and does not inherit it."]);
})->with(['products', 'product-comments']);

it('refuses a comments collection of another kind', function (): void {
	$errors = lintEngagement(['comments' => commentsProperty(['collection' => 'product-reviews'])])['errors'];

	expect($errors)->toBe(["Property 'comments' names the collection 'product-reviews', whose schema is not 'comments' and does not inherit it."]);
});

it('refuses two rating fields kept from one reviews collection', function (): void {
	$errors = lintEngagement(['rating' => ratingProperty(), 'score' => ratingProperty()])['errors'];

	expect($errors)->toBe(["Properties 'rating' and 'score' are both kept from the collection 'product-reviews'. One collection can feed one rating property of a schema."]);
});

it('refuses two comments fields kept from one comments collection', function (): void {
	$errors = lintEngagement(['comments' => commentsProperty(), 'notes' => commentsProperty()])['errors'];

	expect($errors)->toBe(["Properties 'comments' and 'notes' are both kept from the collection 'product-comments'. One collection can feed one comments property of a schema."]);
});

// Like and reviews are the rating field under two other names.
it('asks a like field for no max: its scale is one', function (): void {
	$result = lintEngagement(['likes' => ['field' => 'like'] + ratingProperty(['reviews' => 'product-reviews'])], ['id', 'likes']);

	expect($result)->toBe(['errors' => [], 'warnings' => []]);
});

it('asks a reviews field for a max, as it does a rating', function (): void {
	$warnings = lintEngagement(['reviews' => ['field' => 'reviews'] + ratingProperty(['reviews' => 'product-reviews'])], ['id', 'reviews'])['warnings'];

	expect($warnings)->toBe(["Property 'reviews' sets no max. Every collection that uses this schema has to set it, or the field stays off there."]);
});

it('checks the collection a like or a reviews field names', function (string $field): void {
	$errors = lintEngagement(['p' => ['field' => $field] + ratingProperty(['max' => 5, 'reviews' => 'product-comments'])])['errors'];

	expect($errors)->toBe(["Property 'p' names the collection 'product-comments', whose schema is not 'reviews' and does not inherit it."]);
})->with(['like', 'reviews']);

it('refuses a like and a rating kept from one reviews collection', function (): void {
	$errors = lintEngagement(['rating' => ratingProperty(), 'likes' => ['field' => 'like'] + ratingProperty()])['errors'];

	expect($errors)->toBe(["Properties 'rating' and 'likes' are both kept from the collection 'product-reviews'. One collection can feed one like property of a schema."]);
});

it('passes two rating fields kept from two collections', function (): void {
	expect(lintEngagement(['rating' => ratingProperty(), 'score' => ratingProperty(['max' => 10, 'reviews' => 'shop-reviews'])])['errors'])->toBe([]);
});

it('refuses a closedProperty that is not a property', function (): void {
	$errors = lintEngagement(['comments' => commentsProperty(['collection' => 'product-comments', 'closedProperty' => 'locked'])])['errors'];

	expect($errors)->toBe(["Property 'comments' has closedProperty 'locked', which is not a property of this schema."]);
});

it('refuses a closedProperty that is not a boolean', function (): void {
	$errors = lintEngagement([
		'comments' => commentsProperty(['collection' => 'product-comments', 'closedProperty' => 'locked']),
		'locked'   => ['type' => 'string', 'field' => 'text', 'label' => 'Locked', 'help' => 'Why'],
	])['errors'];

	expect($errors)->toBe(["Property 'comments' has closedProperty 'locked', which is not a boolean property."]);
});

it('passes a closedProperty that is a boolean, and an empty one', function (): void {
	expect(lintEngagement([
		'comments' => commentsProperty(['collection' => 'product-comments', 'closedProperty' => 'locked']),
		'locked'   => ['type' => 'boolean', 'field' => 'toggle', 'label' => 'Locked', 'help' => 'No new comments'],
	])['errors'])->toBe([])
		->and(lintEngagement(['comments' => commentsProperty(['collection' => 'product-comments', 'closedProperty' => ''])])['errors'])->toBe([]);
});

it('warns when the schema leaves max to each collection', function (): void {
	$result = lintEngagement(['rating' => ratingProperty(['reviews' => 'product-reviews'])]);

	expect($result['errors'])->toBe([])
		->and($result['warnings'])->toBe(["Property 'rating' sets no max. Every collection that uses this schema has to set it, or the field stays off there."]);
});

it('warns when the schema leaves the collection to each collection', function (): void {
	expect(lintEngagement(['rating' => ratingProperty(['max' => 5])])['warnings'])
		->toBe(["Property 'rating' names no reviews collection. Every collection that uses this schema has to set it, or the field stays off there."])
		->and(lintEngagement(['comments' => commentsProperty([])])['warnings'])
		->toBe(["Property 'comments' names no comments collection. Every collection that uses this schema has to set it, or the field stays off there."]);
});

it('warns when the field is left out of a named index', function (): void {
	$result = lintEngagement(['rating' => ratingProperty()], ['id']);

	expect($result['errors'])->toBe([])
		->and($result['warnings'])->toBe(["Property 'rating' is not in the index, so a query cannot sort or filter by it."]);
});

it('does not warn about the index when the field is in it', function (): void {
	expect(lintEngagement(['rating' => ratingProperty()], ['id', 'rating'])['warnings'])->toBe([]);
});

it('says nothing about properties of other kinds', function (): void {
	$result = lintEngagement(['title' => ['type' => 'string', 'field' => 'text', 'label' => 'Title', 'help' => 'Name', 'settings' => ['max' => 'x', 'reviews' => 'gone', 'closedProperty' => 'gone']]]);

	expect($result)->toBe(['errors' => [], 'warnings' => []]);
});
