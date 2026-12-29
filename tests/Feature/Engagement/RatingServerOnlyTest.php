<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Object\Service\ObjectUpdater;

use function TotalCMS\Slim\Pest\getJson;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\putJson;

/**
 * The aggregate on a rated or commented object is written by the site alone.
 * An admin's product form that was open while a review arrived posts the old
 * numbers back; they must not replace the new ones.
 */
beforeEach(function (): void {
	$build = bootKeptSite('rating-server-only');
	signInAs($this->app, 'admin-user-test-com', 'auth');
	if (!$build) {
		return;
	}

	postJson('/api/collections', ['id' => 'product-reviews', 'schema' => 'reviews'])->assertOk();
	postJson('/api/collections', ['id' => 'product-comments', 'schema' => 'comments'])->assertOk();
	postJson('/api/schemas', [
		'id'          => 'product',
		'description' => 'Things members rate',
		'properties'  => [
			'id'       => ['$ref' => 'https://www.totalcms.co/schemas/properties/slug.json', 'label' => 'ID', 'help' => 'Slug', 'field' => 'id'],
			'title'    => ['type' => 'string', 'label' => 'Title', 'help' => 'Name', 'field' => 'text'],
			'rating'   => ['$ref' => 'https://www.totalcms.co/schemas/properties/rating.json', 'label' => 'Rating', 'help' => 'From the reviews', 'field' => 'rating', 'settings' => ['max' => 5, 'reviews' => 'product-reviews']],
			'comments' => ['$ref' => 'https://www.totalcms.co/schemas/properties/comments.json', 'label' => 'Comments', 'help' => 'From the comments', 'field' => 'comments', 'settings' => ['collection' => 'product-comments']],
		],
		'required' => ['id'],
		'index'    => ['id', 'title', 'rating', 'comments'],
	])->assertOk();
	postJson('/api/collections', ['id' => 'products', 'schema' => 'product'])->assertOk();
	postJson('/api/collections/products', ['id' => 'p1', 'title' => 'Pro Pack'])->assertOk();

	keepSite('rating-server-only');
});

/** @return array<string,mixed> */
function storedProduct(string $id): array
{
	return (array)json_decode((string)file_get_contents(cmsDataDir() . "products/{$id}.json"), true);
}

/** Write the aggregates the way the site does: as the system. */
function siteWritesAggregates(string $id, array $rating, array $comments): void
{
	$c = test()->keptApp->getContainer();
	$c->get(ActorContext::class)->runAs(Actor::system(), fn () => $c->get(ObjectUpdater::class)
		->updateObject('products', $id, ['rating' => $rating, 'comments' => $comments] + storedProduct($id)));
}

test('a rating or comments property is server-only without the author saying so', function (): void {
	$schema = responseJson(getJson('/api/schemas/product')->assertOk())['data'];

	expect($schema['properties']['rating']['serverOnly'] ?? null)->toBeTrue()
		->and($schema['properties']['comments']['serverOnly'] ?? null)->toBeTrue()
		->and($schema['properties']['title'])->not->toHaveKey('serverOnly');
});

test('the site writes the aggregates', function (): void {
	siteWritesAggregates('p1', ['max' => 5, 'total' => 3, 'sum' => 12, 'average' => 4.0, 'counts' => [0, 0, 1, 1, 1]], ['total' => 2, 'latest' => '2026-09-05T14:02:11+00:00']);

	// The file writes a whole average as 4, not 4.0: compare by value.
	expect(storedProduct('p1')['rating'])->toEqual(['max' => 5, 'total' => 3, 'sum' => 12, 'average' => 4.0, 'counts' => [0, 0, 1, 1, 1]])
		->and(storedProduct('p1')['comments'])->toBe(['total' => 2, 'latest' => '2026-09-05T14:02:11+00:00']);
});

test('an admin saving the product does not write the aggregates', function (): void {
	siteWritesAggregates('p1', ['max' => 5, 'total' => 3, 'sum' => 12, 'average' => 4.0, 'counts' => [0, 0, 1, 1, 1]], ['total' => 2, 'latest' => '2026-09-05T14:02:11+00:00']);

	// The form was rendered before any review: it posts the old, empty numbers.
	putJson('/api/collections/products/p1', [
		'id'       => 'p1',
		'title'    => 'Pro Pack 2',
		'rating'   => ['max' => 5, 'total' => 0, 'sum' => 0, 'average' => 0, 'counts' => [0, 0, 0, 0, 0]],
		'comments' => ['total' => 0, 'latest' => ''],
	])->assertOk();

	$stored = storedProduct('p1');
	expect($stored['title'])->toBe('Pro Pack 2')
		->and($stored['rating']['total'])->toBe(3)
		->and($stored['rating']['average'])->toEqual(4.0)
		->and($stored['comments']['total'])->toBe(2);
});

test('an admin cannot give a new object an aggregate', function (): void {
	postJson('/api/collections/products', ['id' => 'p2', 'title' => 'Fake', 'rating' => ['max' => 5, 'total' => 900, 'sum' => 4500, 'average' => 5]])->assertOk();

	expect(storedProduct('p2')['rating'] ?? [])->toBe([]);
});

test('a copy of a rated object starts without its reviews and comments', function (): void {
	siteWritesAggregates('p1', ['max' => 5, 'total' => 3, 'sum' => 12, 'average' => 4.0, 'counts' => [0, 0, 1, 1, 1]], ['total' => 2, 'latest' => '2026-09-05T14:02:11+00:00']);

	postJson('/api/collections/products/p1/clone', ['id' => 'p1-copy'])->assertOk();

	$copy = storedProduct('p1-copy');
	expect($copy['title'])->toBe(storedProduct('p1')['title'])
		->and($copy['rating'] ?? [])->toBe([])
		->and($copy['comments'] ?? [])->toBe([])
		->and(storedProduct('p1')['rating']['total'])->toBe(3);
});
