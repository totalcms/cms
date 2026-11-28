<?php

declare(strict_types=1);

namespace Tests\Unit\Action\Setup;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use TotalCMS\Action\Setup\EnvironmentCheckAction;
use TotalCMS\Domain\Setup\Service\SetupStateManager;
use TotalCMS\Infrastructure\Diagnostics\ServerChecker;
use TotalCMS\Renderer\TwigRenderer;

final class EnvironmentCheckActionTest extends TestCase
{
	private MockObject $twigRenderer;
	private Stub $serverChecker;
	private MockObject $setupState;
	private EnvironmentCheckAction $action;

	protected function setUp(): void
	{
		$this->twigRenderer  = $this->createMock(TwigRenderer::class);
		$this->serverChecker = $this->createStub(ServerChecker::class);
		$this->setupState    = $this->createMock(SetupStateManager::class);

		$this->action = new EnvironmentCheckAction(
			$this->twigRenderer,
			$this->serverChecker,
			$this->setupState,
		);
	}

	public function testCompletesStepWhenAllRequiredPass(): void
	{
		$this->serverChecker->method('checkRequiredSoftware')->willReturn([
			'PHP >= 8.2' => true,
			'JSON'       => true,
		]);
		$this->serverChecker->method('checkOptionalSoftware')->willReturn(['APCu' => false]);
		$this->serverChecker->method('getOptionalSoftwareDetails')->willReturn([]);

		$this->setupState->expects($this->once())
			->method('completeStep')
			->with('environment');

		$expected = $this->createStub(ResponseInterface::class);
		$this->twigRenderer->expects($this->once())
			->method('template')
			->with(
				$this->anything(),
				'setup/environment.twig',
				$this->callback(function (array $data): bool {
					expect($data['allRequiredPassed'])->toBeTrue();
					expect($data['required'])->toHaveCount(2);

					return true;
				})
			)
			->willReturn($expected);

		$result = ($this->action)($this->createRequest(), $this->createStub(ResponseInterface::class));
		$this->assertSame($expected, $result);
	}

	public function testDoesNotCompleteStepWhenRequiredFails(): void
	{
		$this->serverChecker->method('checkRequiredSoftware')->willReturn([
			'PHP >= 8.2' => true,
			'imagick'    => false,
		]);
		$this->serverChecker->method('checkOptionalSoftware')->willReturn([]);
		$this->serverChecker->method('getOptionalSoftwareDetails')->willReturn([]);

		$this->setupState->expects($this->never())->method('completeStep');

		$expected = $this->createStub(ResponseInterface::class);
		$this->twigRenderer->expects($this->once())
			->method('template')
			->with(
				$this->anything(),
				'setup/environment.twig',
				$this->callback(function (array $data): bool {
					expect($data['allRequiredPassed'])->toBeFalse();

					return true;
				})
			)
			->willReturn($expected);

		($this->action)($this->createRequest(), $this->createStub(ResponseInterface::class));
	}

	private function createRequest(): ServerRequestInterface
	{
		$uri = $this->createStub(UriInterface::class);
		$uri->method('getPath')->willReturn('/setup/environment');

		$request = $this->createStub(ServerRequestInterface::class);
		$request->method('getUri')->willReturn($uri);

		return $request;
	}
}
