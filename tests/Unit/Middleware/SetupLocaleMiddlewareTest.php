<?php

declare(strict_types=1);

namespace Tests\Unit\Middleware;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Middleware\SetupLocaleMiddleware;

final class SetupLocaleMiddlewareTest extends TestCase
{
	private MockObject $session;
	private MockObject $translationService;
	private Stub $handler;
	private SetupLocaleMiddleware $middleware;

	protected function setUp(): void
	{
		$this->session            = $this->createMock(SessionInterface::class);
		$this->translationService = $this->createMock(TranslationService::class);
		$this->handler            = $this->createStub(RequestHandlerInterface::class);

		$this->middleware = new SetupLocaleMiddleware($this->session, $this->translationService);
	}

	public function testPassesThroughWithoutLocale(): void
	{
		$this->session->expects($this->atLeastOnce())->method('get')->with('setup_locale')->willReturn(null);
		$this->translationService->expects($this->never())->method('setLocale');

		$request  = $this->createStub(ServerRequestInterface::class);
		$expected = $this->createStub(ResponseInterface::class);
		$this->handler->method('handle')->willReturn($expected);

		$result = $this->middleware->process($request, $this->handler);
		$this->assertSame($expected, $result);
	}

	public function testSetsLocaleWhenNonEnglish(): void
	{
		$this->session->expects($this->atLeastOnce())->method('get')->with('setup_locale')->willReturn('de_DE');
		$this->translationService->expects($this->once())->method('setLocale')->with('de_DE');

		$request  = $this->createStub(ServerRequestInterface::class);
		$expected = $this->createStub(ResponseInterface::class);
		$this->handler->method('handle')->willReturn($expected);

		$result = $this->middleware->process($request, $this->handler);
		$this->assertSame($expected, $result);
	}

	public function testSkipsLocaleSetForEnUS(): void
	{
		$this->session->expects($this->atLeastOnce())->method('get')->with('setup_locale')->willReturn('en_US');
		$this->translationService->expects($this->never())->method('setLocale');

		$request  = $this->createStub(ServerRequestInterface::class);
		$expected = $this->createStub(ResponseInterface::class);
		$this->handler->method('handle')->willReturn($expected);

		$result = $this->middleware->process($request, $this->handler);
		$this->assertSame($expected, $result);
	}

	public function testSkipsEmptyLocale(): void
	{
		$this->session->expects($this->atLeastOnce())->method('get')->with('setup_locale')->willReturn('');
		$this->translationService->expects($this->never())->method('setLocale');

		$request  = $this->createStub(ServerRequestInterface::class);
		$expected = $this->createStub(ResponseInterface::class);
		$this->handler->method('handle')->willReturn($expected);

		$result = $this->middleware->process($request, $this->handler);
		$this->assertSame($expected, $result);
	}
}
