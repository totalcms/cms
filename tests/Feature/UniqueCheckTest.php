<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Slim\Exception\HttpForbiddenException;
use TotalCMS\Action\Property\PropertyUniqueCheckAction;
use TotalCMS\Domain\Admin\TotalFormFactory;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Auth\Actor\Service\ActorResolver;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\UniqueValueChecker;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Middleware\Security\UniqueCheckRateLimitMiddleware;
use TotalCMS\Support\Config;

use function TotalCMS\Slim\Pest\get;

/*
 * "Is this value taken": GET /api/collections/{collection}/unique/{property}.
 *
 * `handle` is unique. `nick` is unique and opts in to anyone asking
 * (`publicUniqueCheck`). `code` is unique and stored in lowercase. The
 * answer tells the caller whether a value exists, so a stranger, and a
 * member who may not read the collection, are answered for `nick` alone.
 */

const UNIQUE_CHECK = '/api/collections/people/unique/';

/** The answer's `taken`, or null when the request was not answered. */
function uniqueAnswer(string $property, string $value, string $except = ''): ?bool
{
	$response = get(UNIQUE_CHECK . $property . '?' . http_build_query(['value' => $value] + ($except === '' ? [] : ['except' => $except])));
	if ($response->getStatusCode() !== 200) {
		return null;
	}

	return json_decode((string)$response->getBody(), true)['taken'] ?? null;
}

function uniqueStatus(string $property, string $value = 'joe'): int
{
	return get(UNIQUE_CHECK . $property . '?' . http_build_query(['value' => $value]))->getStatusCode();
}

/** Nobody signed in, with authentication on. */
function uniqueAnonymous(mixed $app): void
{
	$session = $app->getContainer()->get(PhpSession::class);
	if ($session->isStarted()) {
		$session->clear();
	}
	uniqueActorFromSession($app);
}

/** A form built outside a request asks the actor context who is looking. */
function uniqueActorFromSession(mixed $app): void
{
	$app->getContainer()->get(ActorContext::class)->set($app->getContainer()->get(ActorResolver::class)->fromSession());
}

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();

	$text = ['type' => 'string', 'field' => 'text'];
	$this->c->get(SchemaSaver::class)->saveSchema(['id' => 'person', 'type' => 'object', 'properties' => [
		'id'     => ['$ref' => 'https://www.totalcms.co/schemas/properties/slug.json', 'field' => 'id'],
		'name'   => $text,
		'handle' => $text + ['unique' => true],
		'nick'   => $text + ['unique' => true, 'settings' => [UniqueValueChecker::PUBLIC_SETTING => true]],
		'code'   => $text + ['unique' => true, 'settings' => ['textTransform' => 'lowercase']],
		'email'  => ['$ref' => 'https://www.totalcms.co/schemas/properties/email.json', 'field' => 'email', 'unique' => true],
		'pin'    => ['$ref' => 'https://www.totalcms.co/schemas/properties/password.json', 'field' => 'password', 'unique' => true],
	], 'required' => ['id', 'name'], 'index' => ['id', 'name']]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'people', 'name' => 'People', 'schema' => 'person']);

	$save = fn (array $person) => $this->c->get(ObjectSaver::class)->saveObject('people', $person);
	$save(['id' => 'p1', 'name' => 'Joe', 'handle' => 'joe', 'nick' => 'joey', 'code' => 'abc', 'email' => 'joe@example.test']);
	$save(['id' => 'p2', 'name' => 'Ann', 'handle' => 'ann', 'nick' => 'annie']);

	// The public limit is off unless a test is about it: its count lives for
	// a minute, longer than a test.
	$config                               = $this->c->get(Config::class);
	$limits                               = $config->rateLimits;
	$limits[UniqueCheckRateLimitMiddleware::NAME] = ['max' => 0];
	$config->rateLimits                   = $limits;

	signInAs($this->app, 'admin-user-test-com', 'auth');
});

it('says whether another object holds the value', function (): void {
	expect(uniqueAnswer('handle', 'joe'))->toBeTrue()
		->and(uniqueAnswer('handle', 'bob'))->toBeFalse()
		->and(uniqueAnswer('email', 'joe@example.test'))->toBeTrue()
		->and(uniqueAnswer('email', 'ann@example.test'))->toBeFalse();
});

it('compares as the save does: exactly, and by case', function (): void {
	expect(uniqueAnswer('handle', 'Joe'))->toBeFalse()
		->and(uniqueAnswer('handle', 'jo'))->toBeFalse();

	// What it calls free can be saved, and what it calls taken cannot.
	$save = fn (string $id, string $handle) => $this->c->get(ObjectSaver::class)->saveObject('people', ['id' => $id, 'name' => 'New', 'handle' => $handle]);
	$save('p3', 'Joe');
	expect(fn () => $save('p4', 'joe'))->toThrow(Exception::class);
});

it('leaves out the object being edited', function (): void {
	expect(uniqueAnswer('handle', 'joe', 'p1'))->toBeFalse()
		->and(uniqueAnswer('handle', 'joe', 'p2'))->toBeTrue();
});

it('calls an empty value free: any number of objects may leave it empty', function (): void {
	expect(uniqueAnswer('handle', ''))->toBeFalse()
		->and(get(UNIQUE_CHECK . 'handle')->getStatusCode())->toBe(200);
});

it('asks about the value a save would store', function (): void {
	// `code` is stored in lowercase, so ABC is the abc p1 holds.
	expect(uniqueAnswer('code', 'ABC'))->toBeTrue()
		->and(uniqueAnswer('code', 'ABD'))->toBeFalse();
});

it('calls a value the property would refuse free, and leaves the reason to the save', function (): void {
	expect(uniqueAnswer('email', 'not an email'))->toBeFalse();
});

it('answers only for a unique property that has something to compare', function (): void {
	expect(uniqueStatus('name'))->toBe(404)
		->and(uniqueStatus('id'))->toBe(404)
		->and(uniqueStatus('pin'))->toBe(404)
		->and(uniqueStatus('nothing'))->toBe(404);
});

it('does not answer a stranger, except for a property that opts in', function (): void {
	uniqueAnonymous($this->app);

	expect(uniqueAnswer('handle', 'joe'))->toBeNull()
		->and(uniqueStatus('handle'))->toBeIn([302, 401, 403])
		->and(uniqueStatus('email', 'joe@example.test'))->toBeIn([302, 401, 403])
		->and(uniqueAnswer('nick', 'joey'))->toBeTrue()
		->and(uniqueAnswer('nick', 'bob'))->toBeFalse()
		->and(uniqueAnswer('nick', 'joey', 'p1'))->toBeFalse();
});

it('opens nothing else of the collection to a stranger', function (): void {
	uniqueAnonymous($this->app);

	expect(get('/api/collections/people/p1')->getStatusCode())->toBeIn([302, 401, 403])
		->and(get('/api/collections/people/query')->getStatusCode())->toBeIn([302, 401, 403]);
});

it('answers a member who may read the collection, and not one who may not', function (): void {
	// `viewer` reads every collection; `blogger` only the blog.
	signInAs($this->app, 'viewer-user-test-com', 'auth');
	expect(uniqueAnswer('handle', 'joe'))->toBeTrue();

	signInAs($this->app, 'blogger-user-test-com', 'auth');
	expect(uniqueStatus('handle'))->toBe(403)
		->and(uniqueAnswer('nick', 'joey'))->toBeTrue();
});

it('does not answer a member who sees only their own objects', function (): void {
	$this->c->get(CollectionSaver::class)->patchCollection('people', ['ownerProperty' => 'name']);

	signInAs($this->app, 'editor-user-test-com', 'auth');

	expect(uniqueStatus('handle'))->toBe(403)
		->and(uniqueAnswer('nick', 'joey'))->toBeTrue();
});

// The rule is the checker's, and the action asks it itself: it holds with
// nothing in front of the action, as it would for another way to ask.
it('is refused by the action itself for a caller the rule does not answer', function (): void {
	uniqueAnonymous($this->app);
	$action = $this->c->get(PropertyUniqueCheckAction::class);
	$ask    = fn (string $property) => $action(
		(new Psr17Factory())->createServerRequest('GET', UNIQUE_CHECK . $property)->withQueryParams(['value' => 'joe']),
		new Response(),
		['collection' => 'people', 'property' => $property],
	);

	expect(fn () => $ask('handle'))->toThrow(HttpForbiddenException::class)
		->and($ask('nick')->getStatusCode())->toBe(200);

	signInAs($this->app, 'viewer-user-test-com', 'auth');
	uniqueActorFromSession($this->app);
	expect($ask('handle')->getStatusCode())->toBe(200);
});

it('answers on a site with sign-in switched off, where nobody is anybody', function (): void {
	$config                 = $this->c->get(Config::class);
	$config->auth           = ['enable' => false] + $config->auth;
	uniqueAnonymous($this->app);

	expect($config->authEnabled())->toBeFalse()
		->and(uniqueAnswer('handle', 'joe'))->toBeTrue()
		->and(uniqueAnswer('handle', 'nobody'))->toBeFalse();
});

it('limits how often a stranger may ask', function (): void {
	$config                               = $this->c->get(Config::class);
	$limits                               = $config->rateLimits;
	$limits[UniqueCheckRateLimitMiddleware::NAME] = ['max' => 2, 'window' => 60];
	$config->rateLimits                   = $limits;
	uniqueAnonymous($this->app);

	expect(uniqueStatus('nick'))->toBe(200)
		->and(uniqueStatus('nick'))->toBe(200)
		->and(uniqueStatus('nick'))->toBe(429);

	// A member the property's grant answers is a visitor too.
	signInAs($this->app, 'blogger-user-test-com', 'auth');
	expect(uniqueStatus('nick'))->toBe(429);

	// Somebody who may read the collection is not counted.
	signInAs($this->app, 'admin-user-test-com', 'auth');
	expect(uniqueStatus('nick'))->toBe(200)
		->and(uniqueStatus('nick'))->toBe(200)
		->and(uniqueStatus('nick'))->toBe(200);
});

it('switches the form check on only for a viewer who would be answered', function (): void {
	$field = function (string $property): string {
		$html = $this->c->get(TotalFormFactory::class)->builder('people')->autoBuild();

		return preg_match('/<div[^>]*--grid-area: ' . $property . ';[^>]*>/', $html, $found) === 1 ? html_entity_decode($found[0]) : '';
	};

	// An admin reads the collection: every unique property with a column.
	uniqueActorFromSession($this->app);
	expect($field('handle'))->toContain('"uniqueCheck":true')
		->and($field('email'))->toContain('"uniqueCheck":true')
		->and($field('nick'))->toContain('"uniqueCheck":true')
		->and($field('name'))->not->toBe('')->not->toContain('uniqueCheck')
		->and($field('pin'))->not->toContain('uniqueCheck')
		->and($field('id'))->not->toContain('uniqueCheck');

	// A form can switch it off for a field.
	$form = $this->c->get(TotalFormFactory::class)->builder('people');
	$form->addField('handle', ['settings' => ['uniqueCheck' => false]]);
	expect(html_entity_decode($form->build()))->toContain('"uniqueCheck":false')->not->toContain('"uniqueCheck":true');

	// A stranger: only the property that opts in.
	uniqueAnonymous($this->app);
	expect($field('nick'))->toContain('"uniqueCheck":true')
		->and($field('handle'))->not->toBe('')->not->toContain('uniqueCheck')
		->and($field('email'))->not->toContain('uniqueCheck');
});
