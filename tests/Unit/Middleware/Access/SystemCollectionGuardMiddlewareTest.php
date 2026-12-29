<?php

declare(strict_types=1);

namespace Tests\Unit\Middleware\Access;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TotalCMS\Domain\Auth\Access\Service\AccessManager;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Support\Config;

// TestableSystemCollectionGuardMiddleware (the test double) lives in its own file
// in this namespace and autoloads via PSR-4 — see the note in that class for why.

describe('SystemCollectionGuardMiddleware', function (): void {
	beforeEach(function (): void {
		$this->access          = $this->createStub(AccessManager::class);
		$this->jsonRenderer    = $this->createStub(JsonRenderer::class);
		$this->responseFactory = $this->createStub(ResponseFactoryInterface::class);

		$this->config       = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$this->config->auth = ['enable' => true];

		$this->handler     = $this->createStub(RequestHandlerInterface::class);
		$this->passthrough = $this->createStub(ResponseInterface::class);
		$this->handler->method('handle')->willReturn($this->passthrough);

		$this->forbidden = $this->createStub(ResponseInterface::class);
		$this->forbidden->method('withStatus')->willReturnSelf();
		$this->responseFactory->method('createResponse')->willReturn($this->forbidden);
		$this->jsonRenderer->method('json')->willReturn($this->forbidden);

		$this->request = function (string $method): ServerRequestInterface {
			$request = $this->createStub(ServerRequestInterface::class);
			$request->method('getMethod')->willReturn($method);

			return $request;
		};

		$this->make = function (string $collection, bool $superAdmin, string $userId = 'u1'): TestableSystemCollectionGuardMiddleware {
			// A super-admin needs a real session; anything else — anonymous, API key, plain user — is not one.
			$this->access->method('sessionIsSuperAdmin')->willReturn($superAdmin && $userId !== '');

			return new TestableSystemCollectionGuardMiddleware(
				$this->access,
				$this->jsonRenderer,
				$this->responseFactory,
				$this->config,
				$collection,
			);
		};
	});

	it('blocks a non-super-admin writing a system collection', function (): void {
		$middleware = ($this->make)('automations', superAdmin: false);
		$result     = $middleware->process(($this->request)('POST'), $this->handler);
		expect($result)->toBe($this->forbidden);
	});

	it('allows a super-admin writing a system collection', function (): void {
		$middleware = ($this->make)('automations', superAdmin: true);
		$result     = $middleware->process(($this->request)('POST'), $this->handler);
		expect($result)->toBe($this->passthrough);
	});

	it('allows writes to non-system collections', function (): void {
		$middleware = ($this->make)('blog', superAdmin: false);
		$result     = $middleware->process(($this->request)('PUT'), $this->handler);
		expect($result)->toBe($this->passthrough);
	});

	it('does not gate reads of system collections', function (): void {
		$middleware = ($this->make)('automations', superAdmin: false);
		$result     = $middleware->process(($this->request)('GET'), $this->handler);
		expect($result)->toBe($this->passthrough);
	});

	it('blocks an api-key write (no super-admin session) to a system collection', function (): void {
		$middleware = ($this->make)('automations', superAdmin: false, userId: '');
		$result     = $middleware->process(($this->request)('POST'), $this->handler);
		expect($result)->toBe($this->forbidden);
	});

	it('passes through when auth is disabled', function (): void {
		$this->config->auth = ['enable' => false];
		$middleware         = ($this->make)('automations', superAdmin: false);
		$result             = $middleware->process(($this->request)('POST'), $this->handler);
		expect($result)->toBe($this->passthrough);
	});
});
