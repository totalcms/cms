<?php

declare(strict_types=1);

namespace Tests\Unit\Action\Setup;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Action\Setup\ErrorMonitoringSetupSubmitAction;
use TotalCMS\Domain\Settings\Services\SettingsSaver;
use TotalCMS\Domain\Setup\Service\SetupStateManager;
use TotalCMS\Renderer\RedirectRenderer;

#[AllowMockObjectsWithoutExpectations]
final class ErrorMonitoringSetupSubmitActionTest extends TestCase
{
	private MockObject $settingsSaver;
	private MockObject $setupState;
	private MockObject $redirectRenderer;
	private ErrorMonitoringSetupSubmitAction $action;

	protected function setUp(): void
	{
		$this->settingsSaver    = $this->createMock(SettingsSaver::class);
		$this->setupState       = $this->createMock(SetupStateManager::class);
		$this->redirectRenderer = $this->createMock(RedirectRenderer::class);

		$this->action = new ErrorMonitoringSetupSubmitAction(
			$this->settingsSaver,
			$this->setupState,
			$this->redirectRenderer,
		);
	}

	public function testCheckedBoxSavesSentryEnabledAndAdvances(): void
	{
		$this->settingsSaver->expects($this->once())
			->method('saveSection')
			->with('general', ['sentry' => true]);

		$this->setupState->expects($this->once())
			->method('completeStep')
			->with('error-monitoring');

		$expected = $this->createStub(ResponseInterface::class);
		$this->redirectRenderer->expects($this->once())
			->method('redirectFor')
			->with($this->anything(), 'setup-server-config')
			->willReturn($expected);

		$result = ($this->action)(
			$this->createRequest(['sentry' => 'on']),
			$this->createStub(ResponseInterface::class),
		);

		$this->assertSame($expected, $result);
	}

	public function testMissingCheckboxSavesSentryDisabled(): void
	{
		$this->settingsSaver->expects($this->once())
			->method('saveSection')
			->with('general', ['sentry' => false]);

		$this->setupState->expects($this->once())
			->method('completeStep')
			->with('error-monitoring');

		$this->redirectRenderer->method('redirectFor')
			->willReturn($this->createStub(ResponseInterface::class));

		($this->action)($this->createRequest([]), $this->createStub(ResponseInterface::class));
	}

	/**
	 * @param array<string,mixed> $body
	 */
	private function createRequest(array $body): ServerRequestInterface
	{
		$request = $this->createStub(ServerRequestInterface::class);
		$request->method('getParsedBody')->willReturn($body);

		return $request;
	}
}
