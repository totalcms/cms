<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Service\ApiKeyGrants;
use TotalCMS\Domain\Auth\Access\Exception\AccessDeniedException;
use TotalCMS\Domain\Auth\Access\Service\AccessDenials;
use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Data\ActorKind;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Service\OwnerPropertyResolver;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\OAuth\Service\OAuthActivityLogger;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectWriteGate;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

// An extension keeps records that only its own code may write: a license, a
// ledger line. Its schema says `"systemOnly": true`, and from then on nobody
// writes that collection through the ordinary object routes, whatever their
// access group or API key allows. The extension itself writes as the system
// actor.

/** A write gate over a collection whose schema is, or is not, systemOnly. */
function systemOnlyGate(bool $systemOnly, ActorContext $actors): ObjectWriteGate
{
	$schema             = new SchemaData();
	$schema->id         = 'ledger-entry';
	$schema->systemOnly = $systemOnly;
	$schema->properties = ['title' => []];

	$schemaFetcher = test()->createStub(SchemaFetcher::class);
	$schemaFetcher->method('fetchSchemaForCollection')->willReturn($schema);

	$objectFetcher = test()->createStub(ObjectFetcher::class);
	$objectFetcher->method('existsObject')->willReturn(false);

	$owners = test()->createStub(OwnerPropertyResolver::class);
	$owners->method('resolve')->willReturn('');
	$owners->method('isOutsider')->willReturn(false);

	$config       = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->auth = ['enable' => true, 'collection' => 'auth'];

	$events = new EventDispatcher(new NullLogger(), $actors);

	return new ObjectWriteGate(
		$actors,
		$events,
		new AccessGuard($schemaFetcher, $objectFetcher, $owners, $config, test()->createStub(LoggerFactory::class)),
		new AccessDenials(test()->createStub(LoggerFactory::class), new OAuthActivityLogger(new NullLogger()), $events),
		idleEmailChangeHold(),
		noEngagementCollections(),
	);
}

function systemOnlyTestApiKey(): Actor
{
	return Actor::apiKey('k1', ApiKeyGrants::authority(new ApiKeyData([
		'id'     => 'k1', 'name' => 'Ledger writer', 'key' => 'tcms_k1', 'created' => '2026-01-01T00:00:00Z',
		'scopes' => ['methods' => ['POST', 'PUT', 'PATCH', 'DELETE'], 'paths' => ['/collections/ledger']],
	])));
}

dataset('everyone but the system', [
	'an admin'                                 => [static fn (): Actor => new Actor(ActorKind::Admin, 'ann', 'auth')],
	'a member'                                 => [static fn (): Actor => new Actor(ActorKind::Member, 'sam', 'auth')],
	'an API key that may write the collection' => [static fn (): Actor => systemOnlyTestApiKey()],
]);

it('refuses every write to a systemOnly collection', function (Closure $actor): void {
	$actors = new ActorContext();
	$actors->set($actor());
	$gate = systemOnlyGate(true, $actors);

	expect(static fn () => $gate->beforeCreate('ledger', ['id' => 'forged', 'title' => 'x']))->toThrow(AccessDeniedException::class, 'written by the site itself');
	expect(static fn () => $gate->beforeUpdate('ledger', 'line-1', ['id' => 'line-1', 'title' => 'x']))->toThrow(AccessDeniedException::class, 'written by the site itself');
	expect(static fn () => $gate->beforeDelete('ledger', 'line-1'))->toThrow(AccessDeniedException::class, 'written by the site itself');
})->with('everyone but the system');

it('lets the system actor write a systemOnly collection', function (): void {
	$actors = new ActorContext();
	$actors->set(new Actor(ActorKind::Admin, 'ann', 'auth'));
	$gate = systemOnlyGate(true, $actors);

	$written = $actors->runAs(Actor::system(), static fn (): array => $gate->beforeCreate('ledger', ['id' => 'line-1', 'title' => 'x']));

	expect($written['id'])->toBe('line-1');
});

it('leaves a collection alone when its schema does not ask', function (Closure $actor): void {
	$actors = new ActorContext();
	$actors->set($actor());

	expect(systemOnlyGate(false, $actors)->beforeCreate('ledger', ['id' => 'line-1', 'title' => 'x'])['id'])->toBe('line-1');
})->with([
	'an admin'   => [static fn (): Actor => new Actor(ActorKind::Admin, 'ann', 'auth')],
	'an API key' => [static fn (): Actor => systemOnlyTestApiKey()],
]);
