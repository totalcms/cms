<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Schema\Service\SchemaLinter;

use function TotalCMS\Slim\Pest\getJson;
use function TotalCMS\Slim\Pest\postJson;

/**
 * The two reserved schemas that hold what people write about an object: one
 * review per member per object, and any number of comments.
 */
beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	signInAs($this->app, 'admin-user-test-com', 'auth');
});

/** @return array<string,mixed> */
function reservedSchemaFile(string $id): array
{
	return (array)json_decode((string)file_get_contents(reservedSchemaPath() . $id . '.json'), true);
}

test('an admin builds a reviews collection from the reviews schema', function (): void {
	postJson('/api/collections', ['id' => 'product-reviews', 'schema' => 'reviews'])->assertOk();

	$schema = responseJson(getJson('/api/collections/product-reviews/schema')->assertOk())['data'];

	expect($schema['index'])->toBe(['id', 'targetCollection', 'targetId', 'userCollection', 'userId', 'name', 'value', 'title', 'status', 'created', 'updated'])
		->and($schema['properties'])->toHaveKeys(['body', 'value', 'title', 'status']);
});

test('an admin builds a comments collection from the comments schema', function (): void {
	postJson('/api/collections', ['id' => 'blog-comments', 'schema' => 'comments'])->assertOk();

	$schema = responseJson(getJson('/api/collections/blog-comments/schema')->assertOk())['data'];

	expect($schema['index'])->toBe(['id', 'targetCollection', 'targetId', 'userCollection', 'userId', 'name', 'status', 'created', 'updated'])
		->and($schema['properties'])->toHaveKeys(['body', 'email', 'website'])
		->and($schema['properties'])->not->toHaveKey('value')
		->not->toHaveKey('title');
});

test('the fields that say who wrote what about which object are written by the site alone', function (string $schema, array $fields): void {
	$properties = reservedSchemaFile($schema)['properties'];

	foreach ($fields as $field) {
		expect($properties[$field]['serverOnly'] ?? false)->toBeTrue("{$schema}.{$field} must be serverOnly");
	}
	expect($properties['status']['serverOnly'] ?? false)->toBeFalse('a moderator approves by writing status');
})->with([
	'reviews'  => ['reviews', ['targetCollection', 'targetId', 'userCollection', 'userId', 'name']],
	'comments' => ['comments', ['targetCollection', 'targetId', 'userCollection', 'userId', 'name', 'email', 'website']],
]);

test('a commenter email never reaches MCP and is not indexed', function (): void {
	$schema = reservedSchemaFile('comments');

	expect($schema['properties']['email']['mcp']['expose'])->toBeFalse()
		->and($schema['index'])->not->toContain('email')
		->not->toContain('body');
});

test('a review is approved unless moderated; a comment waits for approval', function (): void {
	expect(reservedSchemaFile('reviews')['properties']['status']['default'])->toBe('approved')
		->and(reservedSchemaFile('comments')['properties']['status']['default'])->toBe('pending');
});

test('both schemas lint clean', function (string $schema): void {
	$report = $this->container->get(SchemaLinter::class)->lint($schema);

	expect($report['errors'])->toBe([]);
})->with(['reviews', 'comments']);

test('collections take their labels from the schema', function (): void {
	expect(CollectionData::getDefaultLabelsForSchema('reviews'))->toMatchArray(['labelPlural' => 'Reviews', 'labelSingular' => 'Review'])
		->and(CollectionData::getDefaultLabelsForSchema('comments'))->toMatchArray(['labelPlural' => 'Comments', 'labelSingular' => 'Comment']);
});
