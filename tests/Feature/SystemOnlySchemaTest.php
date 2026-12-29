<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaSaver;

use function TotalCMS\Slim\Pest\delete;
use function TotalCMS\Slim\Pest\patchJson;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\putJson;

/*
 * A schema that says `"systemOnly": true`, on a real site: the site's own
 * code writes its collection, and the object API refuses a super admin.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();

	$this->c->get(SchemaSaver::class)->saveSchema([
		'id'         => 'ledger-entry',
		'type'       => 'object',
		'systemOnly' => true,
		'properties' => ['title' => ['type' => 'string', 'field' => 'text']],
	]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'ledger', 'name' => 'Ledger', 'schema' => 'ledger-entry']);
	$this->c->get(ActorContext::class)->runAs(Actor::system(), fn () => $this->c->get(ObjectSaver::class)->saveObject('ledger', ['id' => 'line-1', 'title' => 'Opening balance']));

	signInAs($this->app, 'admin-user-test-com');
});

test('the site itself wrote the record', function (): void {
	expect($this->c->get(ObjectFetcher::class)->fetchObject('ledger', 'line-1')->toArray()['title'])->toBe('Opening balance');
});

test('a super admin cannot create, change or delete a record through the object API', function (): void {
	expect(postJson('/api/collections/ledger', ['id' => 'forged', 'title' => 'x'])->getStatusCode())->toBe(403)
		->and(patchJson('/api/collections/ledger/line-1', ['title' => 'Changed'])->getStatusCode())->toBe(403)
		->and(putJson('/api/collections/ledger/line-1', ['id' => 'line-1', 'title' => 'Changed'])->getStatusCode())->toBe(403)
		->and(delete('/api/collections/ledger/line-1')->getStatusCode())->toBe(403);

	$fetcher = $this->c->get(ObjectFetcher::class);
	expect($fetcher->existsObject('ledger', 'forged'))->toBeFalse()
		->and($fetcher->fetchObject('ledger', 'line-1')->toArray()['title'])->toBe('Opening balance');
});

test('the flag is still in the schema file after it is saved', function (): void {
	expect($this->c->get(SchemaFetcher::class)->fetchRawSchema('ledger-entry')->systemOnly)->toBeTrue();
});

test('saving the schema again without the flag keeps it, and the collection stays closed', function (): void {
	$this->c->get(SchemaSaver::class)->saveSchema([
		'id'         => 'ledger-entry',
		'type'       => 'object',
		'properties' => ['title' => ['type' => 'string', 'field' => 'text', 'help' => 'Edited in the admin']],
	]);

	expect($this->c->get(SchemaFetcher::class)->fetchRawSchema('ledger-entry')->systemOnly)->toBeTrue()
		->and(postJson('/api/collections/ledger', ['id' => 'forged', 'title' => 'x'])->getStatusCode())->toBe(403);
});

test('only an explicit false takes the flag off', function (): void {
	$this->c->get(SchemaSaver::class)->saveSchema([
		'id'         => 'ledger-entry',
		'type'       => 'object',
		'systemOnly' => false,
		'properties' => ['title' => ['type' => 'string', 'field' => 'text']],
	]);

	expect($this->c->get(SchemaFetcher::class)->fetchRawSchema('ledger-entry')->systemOnly)->toBeFalse();
});

test('a collection on a schema without the flag is written as before', function (): void {
	$this->c->get(SchemaSaver::class)->saveSchema(['id' => 'note', 'type' => 'object', 'properties' => ['title' => ['type' => 'string', 'field' => 'text']]]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'notes', 'name' => 'Notes', 'schema' => 'note']);

	expect(postJson('/api/collections/notes', ['id' => 'n1', 'title' => 'Hello'])->getStatusCode())->toBeIn([200, 201]);
});
