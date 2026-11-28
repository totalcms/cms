<?php

declare(strict_types=1);

use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;
use TotalCMS\Domain\Storage\Sqlite\TableLayoutFactory;

/*
 * A layout is a collection's table as its schema describes it: one column per
 * property, which of them a listing returns, and which get a SQL index.
 */

/**
 * @param list<string>                    $index
 * @param array<string,array<string,mixed>> $extra more properties, or replacements
 */
function layoutSchema(array $index = ['id', 'title', 'draft', 'tags', 'password'], array $extra = []): SchemaData
{
	$ref = SchemaData::PROPERTY_TYPE_TO_REF;

	$schema             = new SchemaData();
	$schema->id         = 'things';
	$schema->index      = $index;
	$schema->properties = array_merge([
		'id'       => ['$ref' => $ref['slug'], 'field' => 'id'],
		'title'    => ['type' => 'string', 'field' => 'text'],
		'draft'    => ['type' => 'boolean', 'field' => 'toggle'],
		'price'    => ['type' => 'number', 'field' => 'number'],
		'tags'     => ['$ref' => $ref['list'], 'field' => 'list'],
		'image'    => ['$ref' => $ref['image'], 'field' => 'image'],
		'password' => ['$ref' => $ref['password'], 'field' => 'password'],
	], $extra);

	return $schema;
}

beforeEach(function (): void {
	$container     = bootstrap()->getContainer();
	$this->factory = $container->get(TableLayoutFactory::class);
	$this->schemas = $container->get(SchemaFetcher::class);
	$this->layout  = $this->factory->forSchema(layoutSchema());
});

it('has a column for every property and none for id', function (): void {
	expect(array_keys($this->layout->columns))->toBe(['title', 'draft', 'price', 'tags', 'image', 'password']);
	expect($this->layout->kind('draft'))->toBe(ColumnKind::Bool);
	expect($this->layout->kind('price'))->toBe(ColumnKind::Real);
	expect($this->layout->kind('tags'))->toBe(ColumnKind::Json);
	expect($this->layout->kind('id'))->toBe(ColumnKind::Text);
});

it('knows its columns, id among them', function (): void {
	expect($this->layout->has('id'))->toBeTrue();
	expect($this->layout->has('title'))->toBeTrue();
	expect($this->layout->has('nope'))->toBeFalse();
});

it('refuses the kind of a column it does not have', function (): void {
	$this->layout->kind('nope');
})->throws(InvalidArgumentException::class);

it('lists the index properties, id first, and never a password', function (): void {
	expect($this->layout->listed)->toBe(['id', 'title', 'draft', 'tags']);
	expect($this->layout->secret)->toBe(['password']);
});

it('indexes the listed columns that are not JSON', function (): void {
	expect($this->layout->indexed)->toBe(['title', 'draft']);
});

it('lists every property but the password, and indexes none, when the schema has no index list', function (): void {
	$layout = $this->factory->forSchema(layoutSchema(index: []));

	expect($layout->listed)->toBe(['id', 'title', 'draft', 'price', 'tags', 'image']);
	expect($layout->indexed)->toBe([])->and($layout->secret)->toBe(['password']);
});

it('lists only the id when the index list is only id', function (): void {
	expect($this->factory->forSchema(layoutSchema(index: ['id']))->listed)->toBe(['id']);
});

it('ignores a listed name that is not a property', function (): void {
	$layout = $this->factory->forSchema(layoutSchema(index: ['id', 'gone', 'title']));

	expect($layout->listed)->toBe(['id', 'title'])->and($layout->indexed)->toBe(['title']);
});

it('turns an object into a row and back', function (): void {
	$object = ['id' => 'a', 'title' => '007', 'draft' => false, 'price' => 2.0, 'tags' => [], 'image' => ['alt' => 'x'], 'password' => null];

	expect($this->layout->toObject($this->layout->toRow($object)))->toBe($object);
});

it('writes null for a property the object does not have, and drops a key the schema does not have', function (): void {
	expect($this->layout->toRow(['id' => 'a', 'title' => 'T', 'stray' => 1]))
		->toBe(['id' => 'a', 'title' => 'T', 'draft' => null, 'price' => null, 'tags' => null, 'image' => null, 'password' => null]);
});

it('decodes whichever columns a row has', function (): void {
	expect($this->layout->toObject(['id' => 'a', 'draft' => 1, 'tags' => '["x"]']))->toBe(['id' => 'a', 'draft' => true, 'tags' => ['x']]);
});

it('gives the second of two properties that differ only by case a column of its own', function (): void {
	// SQLite column names ignore case. A new schema like this is refused when
	// it is saved; one an older version let through must keep working.
	$layout = $this->factory->forSchema(layoutSchema(extra: ['Title' => ['type' => 'string', 'field' => 'text']]));

	expect($layout->column('title'))->toBe('title');
	expect($layout->column('Title'))->toBe('Title~2')->and($layout->property('Title~2'))->toBe('Title');
	expect($layout->has('Title'))->toBeTrue()->and($layout->kind('Title'))->toBe(ColumnKind::Text);

	$object = ['id' => 'a', 'title' => 'lower', 'draft' => null, 'price' => null, 'tags' => null, 'image' => null, 'password' => null, 'Title' => 'Upper'];
	expect($layout->toObject($layout->toRow($object)))->toBe($object);
});

it('gives a property that differs from id only by case a column of its own', function (): void {
	$layout = $this->factory->forSchema(layoutSchema(extra: ['ID' => ['type' => 'string', 'field' => 'text']]));

	expect($layout->column('ID'))->toBe('ID~2')->and($layout->column('id'))->toBe('id');
});

it('never gives two properties the same column, whatever they are called', function (): void {
	$layout = $this->factory->forSchema(layoutSchema(extra: [
		'Title'   => ['type' => 'string', 'field' => 'text'],
		'TITLE'   => ['type' => 'string', 'field' => 'text'],
		'title~2' => ['type' => 'string', 'field' => 'text'],
	]));

	$columns = array_map(fn (string $property): string => strtolower($layout->column($property)), array_keys($layout->columns));
	expect($columns)->toBe(array_values(array_unique($columns)));
});

it('has another hash when a property is given a column of its own', function (): void {
	$plain = $this->factory->forSchema(layoutSchema());
	$clash = $this->factory->forSchema(layoutSchema(extra: ['Title' => ['type' => 'string', 'field' => 'text']]));

	expect($clash->hash())->not->toBe($plain->hash());
});

it('builds a layout for every reserved schema', function (string $schema): void {
	expect($this->factory->forSchema($this->schemas->fetchSchema($schema)))->toBeInstanceOf(TableLayout::class);
})->with(array_values(array_diff(SchemaData::RESERVED_SCHEMAS, ['mcp-tool'])));

// mcp-tool describes the items of a collection's MCP tools deck. Its `params`
// and `filters` are `"type": "object"` with a json field, a type no property
// class holds, so no object of it can be built and no collection can use it.
// The layout fails the way building the object does, naming the property.
it('refuses a schema whose property has a type no object could hold, as saving an object does', function (): void {
	$this->factory->forSchema($this->schemas->fetchSchema('mcp-tool'));
})->throws(UnexpectedValueException::class, 'Unknown property type "object" for property "params"');

it('changes its hash when a column, its kind or the index list changes', function (): void {
	$hash = $this->layout->hash();

	expect($this->factory->forSchema(layoutSchema())->hash())->toBe($hash);
	expect($this->factory->forSchema(layoutSchema(extra: ['subtitle' => ['type' => 'string', 'field' => 'text']]))->hash())->not->toBe($hash);
	expect($this->factory->forSchema(layoutSchema(extra: ['title' => ['$ref' => SchemaData::PROPERTY_TYPE_TO_REF['list'], 'field' => 'list']]))->hash())->not->toBe($hash);
	expect($this->factory->forSchema(layoutSchema(index: ['id', 'title']))->hash())->not->toBe($hash);
});

it('takes the kind of a card and a deck without reading their own schemas', function (): void {
	$layout = $this->factory->forSchema(layoutSchema(extra: [
		'seo'   => ['type' => 'object', 'field' => 'card', 'schemaref' => 'https://www.totalcms.co/schemas/custom/no-such-schema.json'],
		'items' => ['type' => 'array', 'field' => 'deck', 'schemaref' => 'https://www.totalcms.co/schemas/custom/no-such-schema.json'],
	]));

	expect($layout->kind('seo'))->toBe(ColumnKind::Json)->and($layout->kind('items'))->toBe(ColumnKind::Json);
});

it('reads many rows at once exactly as it reads them one by one', function (): void {
	$layout = $this->factory->forSchema(layoutSchema());
	$rows   = [
		['id' => 'a', 'title' => 'One', 'draft' => 1, 'price' => 2, 'tags' => '["x","y"]', 'image' => '{"name":"a.jpg"}', 'unknown' => 'dropped'],
		['id' => 'b', 'title' => null, 'draft' => 0, 'price' => 2.5, 'tags' => null, 'image' => 'not json', 'unknown' => null],
		// What a column that changed kind can hold until its table is rebuilt.
		['id' => 'c', 'title' => 7, 'draft' => '1', 'price' => '3', 'tags' => '[]', 'image' => null, 'unknown' => 1],
	];

	expect($layout->toObjects($rows))->toBe(array_map($layout->toObject(...), $rows));
	expect($layout->toObjects([]))->toBe([]);
});

it('knows which columns hold dates, without that changing the table', function (): void {
	$ref    = SchemaData::PROPERTY_TYPE_TO_REF;
	$layout = $this->factory->forSchema(layoutSchema(extra: ['date' => ['$ref' => $ref['date'], 'field' => 'date']]));

	expect($layout->dates)->toBe(['date']);
	expect($layout->isDate('date'))->toBeTrue()->and($layout->isDate('title'))->toBeFalse()->and($layout->isDate('nope'))->toBeFalse();

	$plain = new TableLayout($layout->columns, $layout->listed, $layout->indexed, $layout->secret, $layout->empty, $layout->renamed);
	expect($plain->hash())->toBe($layout->hash());
});
