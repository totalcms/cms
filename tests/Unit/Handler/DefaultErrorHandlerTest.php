<?php

declare(strict_types=1);

use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\PathTraversalDetected;
use Psr\Http\Message\ResponseFactoryInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ServerRequestFactory;
use TotalCMS\Domain\Auth\Access\Exception\AccessDeniedException;
use TotalCMS\Domain\Cache\Service\OPcacheService;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Handler\DefaultErrorHandler;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Renderer\RawRenderer;

/**
 * The OPcache refresh in the default error handler exists so a fixed file
 * takes effect soon after a fault. An HTTP exception is not a fault in the
 * code — a routing 404 from a bot probing /wp-login.php must not flush the
 * compiled bytecode for the whole site on every hit.
 */
beforeEach(function (): void {
	$this->setUpApp(bootstrap());
	$this->opcache = $this->createMock(OPcacheService::class);
	$this->opcache->method('isAvailable')->willReturn(true);

	$container     = $this->app->getContainer();
	$this->handler = new DefaultErrorHandler(
		$container->get(JsonRenderer::class),
		$container->get(ResponseFactoryInterface::class),
		$container->get(LoggerFactory::class),
		$this->opcache,
		$container->get(RawRenderer::class),
	);
	$this->request = (new ServerRequestFactory())->createServerRequest('GET', '/wp-login.php');
});

test('a routing 404 leaves OPcache alone', function (): void {
	$this->opcache->expects($this->never())->method('clear');
	$this->opcache->expects($this->never())->method('refreshFile');

	$response = ($this->handler)($this->request, new HttpNotFoundException($this->request), false, false);

	expect($response->getStatusCode())->toBe(404);
});

test('a real fault refreshes the files it came from, never the whole cache', function (): void {
	// The cache is shared by every site on the server, so a site stuck on a
	// fault must not empty it on every failing request.
	$this->opcache->expects($this->never())->method('clear');

	$refreshed = [];
	$this->opcache->method('refreshFile')->willReturnCallback(function (string $file) use (&$refreshed): bool {
		$refreshed[] = $file;

		return true;
	});

	$cause = new ErrorException('the cause', 0, E_ERROR, '/site/extensions/acme/Broken.php', 3);
	$fault = new ErrorException('a fault in the code', 0, E_ERROR, '/site/src/Caller.php', 9, $cause);

	$response = ($this->handler)($this->request, $fault, false, false);

	expect($response->getStatusCode())->toBe(500)
		->and($refreshed)->toBe(['/site/src/Caller.php', '/site/extensions/acme/Broken.php']);
});

test('a write the storage layer refused is a 403, not a fault', function (): void {
	$this->opcache->expects($this->never())->method('clear');

	$response = ($this->handler)($this->request, new AccessDeniedException('You may not update object "a" in "b".'), false, false);

	expect($response->getStatusCode())->toBe(403);
});

test('a path Flysystem refuses is a 400 and leaves OPcache alone', function (Throwable $exception): void {
	// Control characters or `..` in a download/stream path: the request's
	// fault, which answered 500 and recompiled the site (Schemathesis, 2026-10-30).
	$this->opcache->expects($this->never())->method('clear');

	$response = ($this->handler)($this->request, $exception, false, false);

	expect($response->getStatusCode())->toBe(400);
})->with([
	'control characters' => fn () => CorruptedPathDetected::forPath("a\x0cb.json"),
	'dot-dot'            => fn () => PathTraversalDetected::forPath('../etc/passwd'),
]);

test('a validation error is a 400 and leaves OPcache alone', function (): void {
	$this->opcache->expects($this->never())->method('clear');

	$response = ($this->handler)($this->request, new InvalidArgumentException('Invalid collection: ..'), false, false);

	expect($response->getStatusCode())->toBe(400);
});
