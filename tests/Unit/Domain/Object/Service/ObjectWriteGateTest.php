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
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\OAuth\Service\OAuthActivityLogger;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectWriteGate;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

/**
 * A `showcase` collection owned through `owner`, with `featured` protected
 * and `draft` forced to true, holding site-1 (owned by alex).
 */
beforeEach(function (): void {
	$schema             = new SchemaData();
	$schema->id         = 'showcase';
	$schema->properties = [
		'title'    => [],
		'owner'    => [],
		'featured' => ['protected' => true],
		'draft'    => ['protected' => ['value' => true]],
		'total'    => ['serverOnly' => true],
	];
	$schemaFetcher = $this->createStub(SchemaFetcher::class);
	$schemaFetcher->method('fetchSchemaForCollection')->willReturn($schema);

	$stored = ['id' => 'site-1', 'title' => 'Old', 'owner' => 'alex', 'featured' => true, 'draft' => false, 'total' => 10];
	$object = $this->createStub(ObjectData::class);
	$object->method('toArray')->willReturn($stored);
	$objectFetcher = $this->createStub(ObjectFetcher::class);
	$objectFetcher->method('existsObject')->willReturnCallback(static fn (string $c, string $id): bool => $id === 'site-1');
	$objectFetcher->method('fetchObject')->willReturn($object);

	$owners = $this->createStub(OwnerPropertyResolver::class);
	$owners->method('resolve')->willReturn('owner');
	$owners->method('isOutsider')->willReturn(false);

	$config       = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->auth = ['enable' => true, 'collection' => 'auth'];

	$this->actors = new ActorContext();
	$this->events = new EventDispatcher(new NullLogger(), $this->actors);
	$this->gate   = new ObjectWriteGate($this->actors, $this->events, new AccessGuard($schemaFetcher, $objectFetcher, $owners, $config, $this->createStub(LoggerFactory::class)), new AccessDenials($this->createStub(LoggerFactory::class), new OAuthActivityLogger(new NullLogger()), $this->events), idleEmailChangeHold(), noEngagementCollections());
});

test('a member creating is stamped as the owner, protected fields stripped, forced fields set', function (): void {
	$this->actors->set(new Actor(ActorKind::Member, 'sam', 'auth'));

	$out = $this->gate->beforeCreate('showcase', ['id' => 'site-2', 'title' => 'New', 'owner' => 'alex', 'featured' => true, 'draft' => false]);

	expect($out['owner'])->toBe('sam')
		->and($out)->not->toHaveKey('featured')
		->and($out['draft'])->toBeTrue();
});

test('an owner updating keeps their object, protected fields revert', function (): void {
	$this->actors->set(new Actor(ActorKind::Member, 'alex', 'auth'));

	$out = $this->gate->beforeUpdate('showcase', 'site-1', ['id' => 'site-1', 'title' => 'Edited', 'owner' => 'sam', 'featured' => false]);

	expect($out['title'])->toBe('Edited')
		->and($out['owner'])->toBe('alex')
		->and($out['featured'])->toBeTrue()
		->and($out['draft'])->toBeTrue();
});

test('another member may not update or delete the object', function (): void {
	$this->actors->set(new Actor(ActorKind::Member, 'sam', 'auth'));

	expect(fn () => $this->gate->beforeUpdate('showcase', 'site-1', ['title' => 'Hijacked']))->toThrow(AccessDeniedException::class);
	expect(fn () => $this->gate->beforeDelete('showcase', 'site-1'))->toThrow(AccessDeniedException::class);
});

test('anonymous may not update an owned object: the default actor fails closed', function (): void {
	expect(fn () => $this->gate->beforeUpdate('showcase', 'site-1', ['title' => 'x']))->toThrow(AccessDeniedException::class);
});

test('the system actor writes anything as sent', function (): void {
	$data = ['id' => 'site-1', 'title' => 'X', 'owner' => 'sam', 'featured' => false, 'draft' => false, 'total' => 99];

	$out = $this->actors->runAs(Actor::system(), fn (): array => $this->gate->beforeUpdate('showcase', 'site-1', $data));

	expect($out)->toBe($data);
	$this->actors->runAs(Actor::system(), fn () => $this->gate->beforeDelete('showcase', 'site-1'));
});

test('a refusal fires access.denied naming the actor before it throws', function (): void {
	$denials = [];
	$this->events->listen(CoreEvent::ACCESS_DENIED, function (array $payload) use (&$denials): void {
		$denials[] = $payload;
	});
	$this->actors->set(new Actor(ActorKind::Member, 'sam', 'auth'));

	expect(fn () => $this->gate->beforeDelete('showcase', 'site-1'))->toThrow(AccessDeniedException::class);

	expect($denials)->toHaveCount(1)
		->and($denials[0])->toMatchArray(['resource' => 'object', 'operation' => 'delete', 'reason' => 'owner', 'collection' => 'showcase', 'id' => 'site-1'])
		->and($denials[0]['actor'])->toMatchArray(['kind' => 'member', 'userId' => 'sam', 'authCollection' => 'auth']);
});

test('an API key writes only to the collections its paths name', function (): void {
	$key = Actor::apiKey('k1', ApiKeyGrants::authority(new ApiKeyData([
		'id'     => 'k1', 'name' => 'Blog', 'key' => 'tcms_k1', 'created' => '2026-01-01T00:00:00Z',
		'scopes' => ['methods' => ['POST'], 'paths' => ['/xmlrpc.php', '/collections/blog']],
	])));
	$this->actors->set($key);

	expect(fn () => $this->gate->beforeCreate('showcase', ['id' => 'new', 'title' => 'X']))->toThrow(AccessDeniedException::class, 'This API key may not create objects in "showcase"');
	expect(fn () => $this->gate->beforeUpdate('showcase', 'site-1', ['title' => 'X']))->toThrow(AccessDeniedException::class);
	expect(fn () => $this->gate->beforeDelete('showcase', 'site-1'))->toThrow(AccessDeniedException::class);
	expect($this->gate->beforeCreate('blog', ['id' => 'post', 'title' => 'X']))->toBe(['id' => 'post', 'title' => 'X']);
});

test('an API key without limits of its own writes anywhere: REST checks its paths itself', function (): void {
	$this->actors->set(Actor::apiKey('k1'));

	expect($this->gate->beforeCreate('showcase', ['id' => 'new', 'title' => 'X', 'owner' => 'sam']))->toBe(['id' => 'new', 'title' => 'X', 'owner' => 'sam']);
});

test('an admin import keeps the server-only values it brings', function (): void {
	// JumpStart, sync push and CSV imports carry computed values from another
	// site; dropping them would lose data. Only trusted actors get this, and
	// only while the collection is being imported.
	$this->actors->set(new Actor(ActorKind::Admin, 'ann', 'auth'));
	$this->events->suspendForImport('showcase');

	$created = $this->gate->beforeCreate('showcase', ['id' => 'site-2', 'title' => 'New', 'total' => 42]);
	$updated = $this->gate->beforeUpdate('showcase', 'site-1', ['id' => 'site-1', 'title' => 'Old', 'total' => 77]);

	expect($created['total'])->toBe(42)
		->and($updated['total'])->toBe(77);
});

test('an admin outside an import cannot set server-only values', function (): void {
	$this->actors->set(new Actor(ActorKind::Admin, 'ann', 'auth'));

	expect($this->gate->beforeUpdate('showcase', 'site-1', ['id' => 'site-1', 'total' => 77])['total'])->toBe(10);
});

test('a member import still cannot set server-only values', function (): void {
	$this->actors->set(new Actor(ActorKind::Member, 'alex', 'auth'));
	$this->events->suspendForImport('showcase');

	expect($this->gate->beforeUpdate('showcase', 'site-1', ['id' => 'site-1', 'total' => 77])['total'])->toBe(10);
});

test('an import elevates only the collection being imported', function (): void {
	$this->actors->set(new Actor(ActorKind::Admin, 'ann', 'auth'));
	$this->events->suspendForImport('other');

	expect($this->gate->beforeUpdate('showcase', 'site-1', ['id' => 'site-1', 'total' => 77])['total'])->toBe(10);
});
