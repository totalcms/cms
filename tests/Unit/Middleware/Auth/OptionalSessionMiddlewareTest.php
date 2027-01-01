<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use TotalCMS\Domain\Auth\Access\Service\AccessManager;
use TotalCMS\Domain\Auth\Login\Service\PersistentLoginService;
use TotalCMS\Domain\Auth\Login\Service\SessionActivityTracker;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Middleware\Auth\OptionalSessionMiddleware;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Support\Config;

// A route anyone may call, signed in or not: a visitor passes as nobody, and
// a signed-in member passes as themselves once the request is shown to be
// theirs. Nobody is ever sent to the login page.

beforeEach(function (): void {
	$this->session = new PhpSession();
	if (!$this->session->isStarted()) {
		$this->session->start();
	}
	$this->session->delete('csrf_token');
	$this->csrfManager = new CSRFTokenManager($this->session);

	// What the handler was given, when it was reached.
	$this->seen = null;
});

afterEach(function (): void {
	$this->csrfManager->clearToken();
});

/**
 * @param bool $signedIn the session holds a user
 * @param bool $restores a persistent-login cookie signs one in
 */
function optionalSession(bool $signedIn, bool $restores = false, bool $authEnabled = true): OptionalSessionMiddleware
{
	$config          = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->auth    = ['enable' => $authEnabled, 'collection' => 'auth'];
	$config->session = ['gc_maxlifetime' => 1440];
	$config->domain  = 'example.com';
	$config->demo    = [];

	$restored = false;
	$access   = test()->createStub(AccessManager::class);
	$access->method('sessionHasUser')->willReturnCallback(static function () use ($signedIn, &$restored): bool {
		return $signedIn || $restored;
	});

	$persistent = test()->createStub(PersistentLoginService::class);
	$persistent->method('restoreFromPersistentToken')->willReturnCallback(static function () use ($restores, &$restored): bool {
		$restored = $restores;

		return $restores;
	});

	return new OptionalSessionMiddleware(
		$config,
		$access,
		$persistent,
		csrfValidatorFor(test()->csrfManager, 'example.com'),
		new SessionActivityTracker(test()->session, $config, test()->createStub(PersistentLoginService::class)),
		new JsonRenderer(),
		new ResponseFactory(),
	);
}

function optionalSessionRun(OptionalSessionMiddleware $middleware, ServerRequestInterface $request): ResponseInterface
{
	$handler = new class () implements RequestHandlerInterface {
		public ?ServerRequestInterface $request = null;

		public function handle(ServerRequestInterface $request): ResponseInterface
		{
			$this->request = $request;

			return new Response();
		}
	};

	$response     = $middleware->process($request, $handler);
	test()->seen = $handler->request;

	return $response;
}

function commentPost(): ServerRequestInterface
{
	return (new ServerRequestFactory())->createServerRequest('POST', 'https://example.com/api/comments/blog-comments/blog/hello');
}

it('lets a visitor through as nobody', function (): void {
	$response = optionalSessionRun(optionalSession(signedIn: false), commentPost());

	expect($response->getStatusCode())->toBe(200)
		->and($this->seen)->not->toBeNull()
		->and($this->seen->getAttribute('authMethod'))->toBeNull();
});

it('does not ask a visitor for a CSRF token', function (): void {
	$response = optionalSessionRun(optionalSession(signedIn: false), commentPost()->withHeader('Origin', 'https://example.com'));

	expect($response->getStatusCode())->toBe(200)
		->and($this->seen->getAttribute('authMethod'))->toBeNull();
});

it('refuses a visitor whose browser says a page of another site sent the request', function (): void {
	$response = optionalSessionRun(optionalSession(signedIn: false), commentPost()->withHeader('Origin', 'https://elsewhere.example'));

	expect($response->getStatusCode())->toBe(403)
		->and($this->seen)->toBeNull();
});

it('refuses a signed-in request that carries no proof it came from this site', function (): void {
	$this->csrfManager->generateToken();

	$response = optionalSessionRun(optionalSession(signedIn: true), commentPost());

	expect($response->getStatusCode())->toBe(403)
		->and((string)$response->getBody())->toContain('CSRF validation failed')
		->and($this->seen)->toBeNull();
});

it('refuses a signed-in request sent from another site', function (): void {
	$token = $this->csrfManager->generateToken();

	$response = optionalSessionRun(optionalSession(signedIn: true), commentPost()->withHeader('Origin', 'https://elsewhere.example')->withHeader('X-CSRF-Token', $token));

	expect($response->getStatusCode())->toBe(403)
		->and($this->seen)->toBeNull();
});

it('lets a signed-in member through with the token, as a session', function (): void {
	$token = $this->csrfManager->generateToken();

	$response = optionalSessionRun(optionalSession(signedIn: true), commentPost()->withHeader('X-CSRF-Token', $token));

	expect($response->getStatusCode())->toBe(200)
		->and($this->seen->getAttribute('authMethod'))->toBe('session');
});

it('lets a signed-in member through from the same origin', function (): void {
	$response = optionalSessionRun(optionalSession(signedIn: true), commentPost()->withHeader('Origin', 'https://example.com'));

	expect($response->getStatusCode())->toBe(200)
		->and($this->seen->getAttribute('authMethod'))->toBe('session');
});

it('treats a member a persistent login restores as signed in', function (): void {
	$this->csrfManager->generateToken();
	$middleware = optionalSession(signedIn: false, restores: true);

	expect(optionalSessionRun($middleware, commentPost())->getStatusCode())->toBe(403)
		->and(optionalSessionRun($middleware, commentPost()->withHeader('Origin', 'https://example.com'))->getStatusCode())->toBe(200)
		->and($this->seen->getAttribute('authMethod'))->toBe('session');
});

it('ignores an API key and a bearer token: comments are from people', function (): void {
	$request = commentPost()
		->withHeader('X-API-Key', 'tcms_anything')
		->withHeader('Authorization', 'Bearer anything')
		->withAttribute('oauth_access_token_id', 'tok_1');

	$response = optionalSessionRun(optionalSession(signedIn: false), $request);

	expect($response->getStatusCode())->toBe(200)
		->and($this->seen->getAttribute('authMethod'))->toBeNull();
});

it('passes everyone as nobody when the site has no sign-in', function (): void {
	$response = optionalSessionRun(optionalSession(signedIn: true, authEnabled: false), commentPost());

	expect($response->getStatusCode())->toBe(200)
		->and($this->seen->getAttribute('authMethod'))->toBeNull();
});

it('never redirects', function (): void {
	foreach ([optionalSession(false), optionalSession(true)] as $middleware) {
		expect(optionalSessionRun($middleware, commentPost())->getHeaderLine('Location'))->toBe('');
	}
});
