<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\TotalFormFactory;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Mcp\Content\Service\McpSchemaResolver;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Twig\Adapter\SchemaTwigAdapter;

use function TotalCMS\Slim\Pest\postJson;

/*
 * What a schema change does to a collection's table. A new property and a
 * changed index list cost almost nothing; only a property whose kind changed
 * rebuilds the table. And the index list is optional now: with none, a
 * listing returns every property.
 */

/**
 * @param array<string,mixed> $properties more properties, or replacements
 * @param list<string>|null   $index      null leaves the key out
 */
function tableSchema(array $properties = [], ?array $index = ['id', 'name']): array
{
	$schema = [
		'id'         => 'tablething',
		'type'       => 'object',
		'properties' => array_merge([
			'id'    => ['type' => 'string', 'field' => 'id'],
			'name'  => ['type' => 'string', 'field' => 'text'],
			'email' => ['type' => 'string', 'field' => 'text'],
			'tags'  => ['type' => 'string', 'field' => 'text'],
		], $properties),
	];
	if ($index !== null) {
		$schema['index'] = $index;
	}

	return $schema;
}

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$this->container = $this->app->getContainer();
	$this->schemas   = $this->container->get(SchemaSaver::class);
	$this->index     = $this->container->get(IndexRepository::class);
	$this->reader    = $this->container->get(IndexReader::class);

	$this->schemas->saveSchema(tableSchema());
	$this->container->get(CollectionSaver::class)->saveCollection(['id' => 'tablethings', 'name' => 'Table Things', 'schema' => 'tablething']);
	$this->container->get(ObjectSaver::class)->saveObject('tablethings', ['id' => 'a', 'name' => 'A', 'email' => 'a@example.com', 'tags' => 'one']);
	$this->reader->fetchIndex('tablethings');
	$this->builtAt = $this->index->database('tablethings')->builtAt();
});

it('adds a column for a new property without rebuilding', function (): void {
	$this->schemas->saveSchema(tableSchema(['subtitle' => ['type' => 'string', 'field' => 'text'], 'featured' => ['type' => 'boolean', 'field' => 'toggle']]));

	expect($this->index->database('tablethings')->builtAt())->toBe($this->builtAt);
	expect($this->index->isBuilt('tablethings'))->toBeTrue();
	expect($this->container->get(ObjectFetcher::class)->fetchObject('tablethings', 'a')->toArray())->toHaveKey('subtitle');

	// The row has what reading the object gives: an empty value, not nothing.
	$row = $this->index->database('tablethings')->get('a');
	expect($row['subtitle'])->toBe('')->and($row['featured'])->toBeFalse();
});

it('creates a SQL index when a property joins the index list, and the listing then returns it', function (): void {
	$this->schemas->saveSchema(tableSchema(index: ['id', 'name', 'email']));

	expect($this->reader->fetchIndex('tablethings')->objects->all())->toBe([['id' => 'a', 'name' => 'A', 'email' => 'a@example.com']]);
	expect($this->index->database('tablethings')->builtAt())->toBe($this->builtAt);

	$pdo     = new PDO('sqlite:' . indexPath('tablethings'));
	$indexes = array_column($pdo->query('PRAGMA index_list(objects)')->fetchAll(PDO::FETCH_ASSOC), 'name');
	expect($indexes)->toContain('idx_email');
});

it('rebuilds when a property changes from text to a list', function (): void {
	sleep(1); // builtAt is in whole seconds
	$this->schemas->saveSchema(tableSchema(['tags' => ['$ref' => 'https://www.totalcms.co/schemas/properties/list.json', 'field' => 'list']]));

	expect($this->index->isBuilt('tablethings'))->toBeTrue();
	expect($this->index->database('tablethings')->builtAt())->toBeGreaterThan($this->builtAt);
	expect($this->index->database('tablethings')->get('a')['tags'])->toBe(['one']);
});

it('keeps listing objects after a property is removed from the schema', function (): void {
	$schema = tableSchema();
	unset($schema['properties']['email']);
	$this->schemas->saveSchema($schema);

	expect($this->reader->fetchIndex('tablethings')->objects->all())->toBe([['id' => 'a', 'name' => 'A']]);
	expect($this->index->database('tablethings')->get('a'))->toBe(['id' => 'a', 'name' => 'A', 'tags' => 'one']);
});

it('saves a schema with no index list, and its listing then holds every property but the password', function (): void {
	postJson('/api/schemas', array_merge(tableSchema(
		['password' => ['$ref' => 'https://www.totalcms.co/schemas/properties/password.json', 'field' => 'password']],
		null,
	), ['id' => 'nolist']))->assertOk();
	postJson('/api/collections', ['id' => 'nolists', 'schema' => 'nolist', 'name' => 'No Lists'])->assertOk();
	postJson('/api/collections/nolists', ['id' => 'a', 'name' => 'A', 'email' => 'a@example.com', 'tags' => 't', 'password' => 'secret-pass', 'password_confirm' => 'secret-pass'])->assertOk();

	expect($this->container->get(SchemaFetcher::class)->fetchSchema('nolist')->index)->toBe([]);
	expect($this->reader->fetchIndex('nolists')->objects->all())->toBe([['id' => 'a', 'name' => 'A', 'email' => 'a@example.com', 'tags' => 't']]);
});

it('keeps an empty index list empty when a schema is saved again', function (): void {
	$this->schemas->saveSchema(tableSchema(index: []));
	$this->schemas->saveSchema(tableSchema(index: []));

	expect($this->container->get(SchemaFetcher::class)->fetchSchema('tablething')->index)->toBe([]);
	expect(array_keys($this->reader->fetchIndex('tablethings')->objects->first()))->toBe(['id', 'name', 'email', 'tags']);
});

it('keeps an id-only listing for a schema whose index list is only id', function (): void {
	$this->schemas->saveSchema(tableSchema(index: ['id']));

	expect($this->container->get(SchemaFetcher::class)->fetchSchema('tablething')->index)->toBe(['id']);
	expect($this->reader->fetchIndex('tablethings')->objects->all())->toBe([['id' => 'a']]);
});

it('still puts id in an index list that names other properties', function (): void {
	$this->schemas->saveSchema(tableSchema(index: ['name']));

	expect($this->container->get(SchemaFetcher::class)->fetchSchema('tablething')->index)->toContain('id')->toContain('name');
});

it('starts a new schema in the admin with an empty index list', function (): void {
	$html = $this->container->get(TotalFormFactory::class)->schema();

	expect($html)->toContain('Listing Properties');
	expect($html)->toContain('Leave it empty to return every property');
	expect($html)->not->toContain('Indexed Properties');
});

it('refuses a schema with two properties that differ only by case', function (): void {
	$response = postJson('/api/schemas', array_merge(tableSchema(['Name' => ['type' => 'string', 'field' => 'text']]), ['id' => 'caseclash']));

	$response->assertStatus(400);
	expect((string)$response->getBody())->toContain("Properties 'name' and 'Name' differ only by case. Rename one of them.");
	expect(is_file(schemaPath('caseclash')))->toBeFalse();
});

it('refuses a property that differs from an inherited one only by case', function (): void {
	$this->schemas->saveSchema(['id' => 'casechild', 'type' => 'object', 'inheritFrom' => ['tablething'], 'properties' => ['EMAIL' => ['type' => 'string', 'field' => 'text']]]);
})->throws(UnexpectedValueException::class, 'differ only by case');

describe('a schema with no index list, where code asks whether a property is listed', function (): void {
	beforeEach(function (): void {
		$this->schemas->saveSchema(tableSchema(
			['owner' => ['type' => 'string', 'field' => 'text'], 'password' => ['$ref' => 'https://www.totalcms.co/schemas/properties/password.json', 'field' => 'password']],
			[],
		));
		$this->schema = $this->container->get(SchemaFetcher::class)->fetchSchema('tablething');
	});

	it('lists every property but the password', function (): void {
		expect($this->schema->listed())->toBe(['id', 'name', 'email', 'tags', 'owner']);
		expect($this->schema->lists('email'))->toBeTrue();
		expect($this->schema->lists('password'))->toBeFalse();
		expect($this->schema->lists('nope'))->toBeFalse();
	});

	it('lists what the list names, and the id, when there is a list', function (): void {
		$this->schemas->saveSchema(tableSchema(index: ['name']));
		$schema = $this->container->get(SchemaFetcher::class)->fetchSchema('tablething');

		expect($schema->listed())->toEqualCanonicalizing(['id', 'name']);
		expect($schema->lists('email'))->toBeFalse()->and($schema->lists('id'))->toBeTrue();
	});

	it('tells an AI agent that every property can be queried', function (): void {
		$collection = $this->container->get(CollectionFetcher::class)->fetchCollection('tablethings');
		$described  = $this->container->get(McpSchemaResolver::class)->describeProperties($collection);

		expect(array_column($described, 'indexed', 'name'))->toMatchArray(['name' => true, 'email' => true, 'tags' => true]);
	});

	it('accepts an owner property without asking for it to be added to a list', function (): void {
		$saved = $this->container->get(CollectionSaver::class)->updateCollection('tablethings', ['id' => 'tablethings', 'name' => 'Table Things', 'schema' => 'tablething', 'ownerProperty' => 'owner']);

		expect($saved->ownerProperty)->toBe('owner');
	});

	it('gives templates the listed properties, for a table built from the schema', function (): void {
		$schema = $this->container->get(SchemaTwigAdapter::class)->get('tablething');

		expect($schema['index'])->toBe([]);
		expect($schema['listed'])->toBe(['id', 'name', 'email', 'tags', 'owner']);
	});
});
