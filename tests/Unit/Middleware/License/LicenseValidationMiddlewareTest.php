<?php

declare(strict_types=1);

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Slim\Interfaces\RouteInterface;
use Slim\Interfaces\RouteParserInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Routing\RouteContext;
use Slim\Routing\RoutingResults;
use Tests\Fakes\StubLicenseValidator;
use TotalCMS\Domain\License\Data\LicenseData;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Setup\Service\SetupStateManager;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Middleware\License\LicenseValidationMiddleware;
use TotalCMS\Renderer\RedirectRenderer;
use TotalCMS\Support\Config;

function makeLicenseMiddleware(LicenseValidator $licenseValidator, bool $setupComplete): LicenseValidationMiddleware
{
	$setupState = test()->createStub(SetupStateManager::class);
	$setupState->method('isSetupComplete')->willReturn($setupComplete);

	$loggerFactory = test()->createStub(LoggerFactory::class);
	$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

	return new LicenseValidationMiddleware(
		$licenseValidator,
		(new ReflectionClass(Config::class))->newInstanceWithoutConstructor(),
		new ResponseFactory(),
		(new ReflectionClass(RedirectRenderer::class))->newInstanceWithoutConstructor(),
		new PhpSession([]),
		$setupState,
		$loggerFactory,
	);
}

test('skips license validation entirely while setup is incomplete', function (): void {
	// The license check must never run during the setup wizard — a stale
	// "trial expired" cache from a previous install would otherwise block a
	// fresh, freshly-licensed setup on a POST step.
	$licenseValidator = test()->createMock(LicenseValidator::class);
	$licenseValidator->expects(test()->never())->method('validateLicense');

	$middleware = makeLicenseMiddleware($licenseValidator, setupComplete: false);

	$request  = test()->createStub(ServerRequestInterface::class);
	$expected = (new ResponseFactory())->createResponse(200);

	$handler = test()->createMock(RequestHandlerInterface::class);
	$handler->expects(test()->once())->method('handle')->with($request)->willReturn($expected);

	$response = $middleware->process($request, $handler);

	expect($response->getStatusCode())->toBe(200);
});

/** A POST that Slim has already routed to the route named $routeName. */
function routedLicensePost(string $routeName, string $path): ServerRequestInterface
{
	$route = test()->createStub(RouteInterface::class);
	$route->method('getName')->willReturn($routeName);

	return (new ServerRequestFactory())->createServerRequest('POST', 'https://example.com' . $path)
		->withAttribute(RouteContext::ROUTE, $route)
		->withAttribute(RouteContext::ROUTE_PARSER, test()->createStub(RouteParserInterface::class))
		->withAttribute(RouteContext::ROUTING_RESULTS, test()->createStub(RoutingResults::class));
}

/** A domain whose trial has run out: every write is refused. */
function expiredTrialValidator(): StubLicenseValidator
{
	$validator          = StubLicenseValidator::with('trial');
	$validator->license = LicenseData::fromApiResponse(['valid' => false, 'trial' => true, 'edition' => 'trial', 'domain' => 'example.com']);

	return $validator;
}

// The License screen is where a site with no valid license gets one. Its
// trial form posts to two API routes, and a refused write there would leave
// the operator with a form that can never be sent.
test('lets the License screen\'s trial routes through with an expired trial', function (string $routeName, string $path): void {
	$middleware = makeLicenseMiddleware(expiredTrialValidator(), setupComplete: true);
	$request    = routedLicensePost($routeName, $path);

	$handler = test()->createMock(RequestHandlerInterface::class);
	$handler->expects(test()->once())->method('handle')->with($request)->willReturn((new ResponseFactory())->createResponse(200));

	expect($middleware->process($request, $handler)->getStatusCode())->toBe(200);
})->with([
	['api-license-trial-register', '/api/license/trial/register'],
	['api-license-trial-verify', '/api/license/trial/verify'],
]);

test('still refuses every other write with an expired trial', function (string $routeName, string $path): void {
	$middleware = makeLicenseMiddleware(expiredTrialValidator(), setupComplete: true);

	$handler = test()->createMock(RequestHandlerInterface::class);
	$handler->expects(test()->never())->method('handle');

	$response = $middleware->process(routedLicensePost($routeName, $path), $handler);

	expect($response->getStatusCode())->toBe(401)
		->and((string)$response->getBody())->toContain('Trial has expired');
})->with([
	'an object save'            => ['object-save', '/api/collections/blog'],
	'a route with a like name'  => ['api-license-trial-registered', '/api/license/trial/registered'],
	'the extension installer'   => ['api-extension-install', '/api/extensions/install'],
]);
