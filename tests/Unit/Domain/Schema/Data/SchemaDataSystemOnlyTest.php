<?php

declare(strict_types=1);

use TotalCMS\Domain\Schema\Service\SchemaFactory;

// A schema can say that only the site itself writes its collections:
// `"systemOnly": true` at the top of the schema file. The flag has to survive
// a round trip, because saving a schema in the admin rewrites the file: a
// flag dropped there would open the collection without anyone deciding to.

it('reads systemOnly from a schema file', function (): void {
	$schema = (new SchemaFactory())->generateSchema(['id' => 'ledger', 'type' => 'object', 'systemOnly' => true, 'properties' => []]);

	expect($schema->systemOnly)->toBeTrue();
});

it('is not systemOnly unless the file says so', function (): void {
	$schema = (new SchemaFactory())->generateSchema(['id' => 'notes', 'type' => 'object', 'properties' => []]);

	expect($schema->systemOnly)->toBeFalse()
		->and($schema->toArray())->not->toHaveKey('systemOnly');
});

it('writes systemOnly back out, so saving the schema keeps it', function (): void {
	$factory = new SchemaFactory();
	$first   = $factory->generateSchema(['id' => 'ledger', 'type' => 'object', 'systemOnly' => true, 'properties' => []]);
	$second  = $factory->generateSchemaFromJson($first->toJson());

	expect($first->toArray()['systemOnly'] ?? null)->toBeTrue()
		->and($second->systemOnly)->toBeTrue();
});
