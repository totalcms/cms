<?php

declare(strict_types=1);

use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Service\ApiKeyCreator;
use TotalCMS\Domain\ApiKey\Service\ApiKeyPermissionChecker;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Support\Config;

use function TotalCMS\Slim\Pest\delete;
use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\patchJson;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\putJson;

/*
 * "All Collections" on an API key means the site's content. A collection of
 * users (the default auth collection, and any other on the auth schema) says
 * who signs in and who runs the site, so a key reaches one only when its
 * paths name that collection, or when it is the operator's own key (every
 * path, every method). The rule sits in the key's path check, so a key that
 * names a collection reaches it as it reaches any other.
 */

const EVERY_METHOD = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c       = $this->app->getContainer();
	$this->objects = $this->c->get(ObjectFetcher::class);
	$this->actors  = $this->c->get(ActorContext::class);
	$asSystem      = fn (callable $do): mixed => $this->actors->runAs(Actor::system(), $do);

	// The suite runs with sign-in switched off, and every access rule then
	// stands down: a test of one switches it on first.
	$config       = $this->c->get(Config::class);
	$config->auth = ['enable' => true] + $config->auth;

	// A second collection of users, for the site's members, and one of content.
	$asSystem(fn () => $this->c->get(CollectionSaver::class)->saveCollection(['id' => 'members', 'name' => 'Members', 'schema' => 'auth']));
	$asSystem(fn () => $this->c->get(ObjectSaver::class)->saveObject('members', ['id' => 'pat', 'name' => 'Pat', 'email' => 'pat@example.test', 'password' => quickPasswordHash(), 'active' => true, 'groups' => ['gold']]));
	$asSystem(fn () => $this->c->get(CollectionSaver::class)->saveCollection(['id' => 'posts', 'name' => 'Posts', 'schema' => 'blog']));
	$asSystem(fn () => $this->c->get(ObjectSaver::class)->saveObject('posts', ['id' => 'hello', 'title' => 'Hello']));

	$this->make   = fn (array $paths, array $methods = EVERY_METHOD): ApiKeyData => $this->c->get(ApiKeyCreator::class)->createApiKey('test', ['methods' => $methods, 'paths' => $paths]);
	$this->key    = fn (array $paths, array $methods = EVERY_METHOD): array => ['X-API-Key' => ($this->make)($paths, $methods)->key];
	$this->user   = static fn (string $id, array $groups = []): array => ['id' => $id, 'name' => 'Mallory', 'email' => $id . '@example.test', 'password' => 'A-long-enough-passw0rd!', 'active' => true, 'groups' => $groups];
	$this->stored = fn (string $collection, string $id): array => $this->objects->fetchObjectFresh($collection, $id)->toArray();
});

describe('a key given All Collections', function (): void {
	beforeEach(function (): void {
		$this->limited = ($this->key)(['/collections']);
	});

	it('does not read the users of the site, one or all, nor the collection they are in', function (string $collection, string $id): void {
		expect(get("/api/collections/{$collection}/{$id}", $this->limited)->getStatusCode())->toBe(403)
			->and(get("/api/collections/{$collection}/query", $this->limited)->getStatusCode())->toBe(403)
			->and(get("/api/collections/{$collection}", $this->limited)->getStatusCode())->toBe(403);
	})->with([['auth', 'admin'], ['members', 'pat'], ['MEMBERS', 'pat']]);

	it('makes no user', function (string $collection): void {
		expect(postJson("/api/collections/{$collection}", ($this->user)('mallory', ['admin']), $this->limited)->getStatusCode())->toBe(403)
			->and(postJson("/api/collections/{$collection}", ($this->user)('mallory'), $this->limited)->getStatusCode())->toBe(403)
			->and($this->objects->existsObject($collection, 'mallory'))->toBeFalse();
	})->with(['auth', 'members']);

	it('does not change one, by replacing the record or one field of it', function (string $collection, string $id): void {
		$before = ($this->stored)($collection, $id);

		expect(putJson("/api/collections/{$collection}/{$id}", ['email' => 'mallory@example.test', 'password' => 'A-long-enough-passw0rd!'] + $before, $this->limited)->getStatusCode())->toBe(403)
			->and(patchJson("/api/collections/{$collection}/{$id}", ['email' => 'mallory@example.test'], $this->limited)->getStatusCode())->toBe(403)
			->and(patchJson("/api/collections/{$collection}/{$id}/email", ['email' => 'mallory@example.test'], $this->limited)->getStatusCode())->toBe(403)
			->and(($this->stored)($collection, $id))->toBe($before);
	})->with([['auth', 'admin'], ['members', 'pat']]);

	it('does not delete or copy one', function (string $collection, string $id): void {
		expect(delete("/api/collections/{$collection}/{$id}", [], $this->limited)->getStatusCode())->toBe(403)
			->and(postJson("/api/collections/{$collection}/{$id}/clone", [], $this->limited)->getStatusCode())->toBe(403)
			->and($this->objects->existsObject($collection, $id))->toBeTrue();
	})->with([['auth', 'admin'], ['members', 'pat']]);

	it('reads and writes content as before', function (): void {
		$response = postJson('/api/collections/posts', ['id' => 'from-a-key', 'title' => 'From a key'], $this->limited);

		expect($response->getStatusCode())->toBeIn([200, 201])
			->and($this->objects->existsObject('posts', 'from-a-key'))->toBeTrue()
			->and(get('/api/collections/posts/hello', $this->limited)->getStatusCode())->toBe(200)
			->and(patchJson('/api/collections/posts/hello', ['title' => 'Hello again'], $this->limited)->getStatusCode())->toBe(200);
	});
});

describe('a key with every path and fewer than every method', function (): void {
	beforeEach(function (): void {
		$this->limited = ($this->key)(['*'], ['GET', 'POST', 'PUT', 'PATCH']);
	});

	it('is not the operator\'s own, and reaches no user', function (): void {
		expect(postJson('/api/collections/auth', ($this->user)('mallory', ['admin']), $this->limited)->getStatusCode())->toBe(403)
			->and(patchJson('/api/collections/members/pat', ['name' => 'Patricia'], $this->limited)->getStatusCode())->toBe(403)
			->and(get('/api/collections/members/pat', $this->limited)->getStatusCode())->toBe(403)
			->and($this->objects->existsObject('auth', 'mallory'))->toBeFalse()
			->and(($this->stored)('members', 'pat')['name'])->toBe('Pat');
	});

	it('does not reach one through a route that carries the collection somewhere else', function (): void {
		// The uploads API takes keys, and its collection is not under /collections.
		expect(get('/api/upload/members/pat/image', $this->limited)->getStatusCode())->toBe(403)
			->and(get('/api/upload/auth/admin/image', $this->limited)->getStatusCode())->toBe(403)
			->and(get('/api/upload/posts/hello/image', $this->limited)->getStatusCode())->not->toBeIn([401, 403]);
	});
});

describe('a key that names a collection of users', function (): void {
	it('is trusted with it, and writes a user as it sends one', function (): void {
		$key = ($this->key)(['/collections', '/collections/members']);

		expect(get('/api/collections/members/pat', $key)->getStatusCode())->toBe(200)
			->and(postJson('/api/collections/members', ($this->user)('mallory', ['gold', 'admin']), $key)->getStatusCode())->toBeIn([200, 201])
			->and(($this->stored)('members', 'mallory')['groups'])->toBe(['gold', 'admin'])
			->and(patchJson('/api/collections/members/pat', ['name' => 'Patricia', 'groups' => ['silver']], $key)->getStatusCode())->toBe(200)
			->and(($this->stored)('members', 'pat'))->toMatchArray(['name' => 'Patricia', 'groups' => ['silver']])
			->and(delete('/api/collections/members/pat', [], $key)->getStatusCode())->toBe(200);
	});

	it('still reaches no other one', function (): void {
		$key = ($this->key)(['/collections', '/collections/members']);

		expect(get('/api/collections/auth/admin', $key)->getStatusCode())->toBe(403)
			->and(postJson('/api/collections/auth', ($this->user)('mallory', ['admin']), $key)->getStatusCode())->toBe(403)
			->and($this->objects->existsObject('auth', 'mallory'))->toBeFalse();
	});

	it('needs no other path to reach it', function (): void {
		$key = ($this->key)(['/collections/members']);

		expect(get('/api/collections/members/pat', $key)->getStatusCode())->toBe(200)
			->and(patchJson('/api/collections/members/pat', ['name' => 'Patricia'], $key)->getStatusCode())->toBe(200)
			->and(get('/api/collections/posts/hello', $key)->getStatusCode())->toBe(403);
	});

	it('makes an admin when the collection it names holds them: the operator chose that', function (): void {
		$key = ($this->key)(['/collections/auth']);

		expect(postJson('/api/collections/auth', ($this->user)('second', ['admin']), $key)->getStatusCode())->toBeIn([200, 201])
			->and(($this->stored)('auth', 'second')['groups'])->toBe(['admin']);
	});

	it('is still held to its methods', function (): void {
		$key = ($this->key)(['/collections/members'], ['GET']);

		expect(get('/api/collections/members/pat', $key)->getStatusCode())->toBe(200)
			->and(patchJson('/api/collections/members/pat', ['name' => 'Patricia'], $key)->getStatusCode())->toBe(403);
	});
});

describe('the operator\'s own key', function (): void {
	beforeEach(function (): void {
		$this->own = ($this->key)(['*']);
	});

	it('reads users and makes an admin, as before', function (): void {
		$response = postJson('/api/collections/auth', ($this->user)('second', ['admin']), $this->own);

		expect($response->getStatusCode())->toBeIn([200, 201])
			->and(($this->stored)('auth', 'second')['groups'])->toBe(['admin'])
			->and(get('/api/collections/auth/admin', $this->own)->getStatusCode())->toBe(200)
			->and(get('/api/upload/members/pat/image', $this->own)->getStatusCode())->not->toBeIn([401, 403]);
	});

	it('hands out the admin group in another collection of users, as before', function (): void {
		expect(patchJson('/api/collections/members/pat', ['groups' => ['gold', 'admin']], $this->own)->getStatusCode())->toBe(200)
			->and(($this->stored)('members', 'pat')['groups'])->toBe(['gold', 'admin']);
	});
});

/*
 * A webhook asks the same path check before it sends a collection's objects
 * to the key that registered it.
 */
describe('a webhook registered with a key', function (): void {
	it('carries the users of a collection only to a key that reaches it', function (): void {
		$allows = fn (ApiKeyData $key, string $collection): bool => $this->c->get(ApiKeyPermissionChecker::class)->allows($key, 'GET', 'collections/' . $collection);

		expect($allows(($this->make)(['/collections']), 'members'))->toBeFalse()
			->and($allows(($this->make)(['/collections']), 'auth'))->toBeFalse()
			->and($allows(($this->make)(['/collections']), 'posts'))->toBeTrue()
			->and($allows(($this->make)(['/collections', '/collections/members']), 'members'))->toBeTrue()
			->and($allows(($this->make)(['*']), 'auth'))->toBeTrue();
	});
});
