<?php

declare(strict_types=1);

namespace Tests\Unit\Action\Setup;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Action\Setup\LicenseVerifySubmitAction;
use TotalCMS\Domain\License\Exception\LicenseException;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Domain\Session\Contract\FlashInterface;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Renderer\RedirectRenderer;

#[AllowMockObjectsWithoutExpectations]
final class LicenseVerifySubmitActionTest extends TestCase
{
	private LicenseVerifySubmitAction $action;
	private MockObject $licenseValidator;
	private MockObject $session;
	private MockObject $redirectRenderer;
	private Stub $translator;
	private MockObject $flash;

	protected function setUp(): void
	{
		$this->licenseValidator = $this->createMock(LicenseValidator::class);
		$this->session          = $this->createMock(SessionInterface::class);
		$this->redirectRenderer = $this->createMock(RedirectRenderer::class);
		$this->translator       = $this->createStub(TranslationService::class);
		$this->flash            = $this->createMock(FlashInterface::class);

		$this->session->method('getFlash')->willReturn($this->flash);
		$this->translator->method('trans')->willReturnArgument(0);

		$redirectResponse = $this->createStub(ResponseInterface::class);
		$this->redirectRenderer->method('redirectFor')->willReturn($redirectResponse);

		$this->action = new LicenseVerifySubmitAction(
			$this->licenseValidator,
			$this->session,
			$this->redirectRenderer,
			$this->translator,
		);
	}

	public function testRedirectsSilentlyWhenNoPending(): void
	{
		$this->session->expects($this->atLeastOnce())->method('get')->with('setup_license_pending')->willReturn(null);

		$this->licenseValidator->expects($this->never())->method('verifyTrial');
		$this->flash->expects($this->never())->method('add');

		$this->redirectRenderer->expects($this->once())
			->method('redirectFor')
			->with($this->anything(), 'setup-license');

		($this->action)($this->createRequest(['code' => '123456']), $this->createStub(ResponseInterface::class));
	}

	public function testFlashesOnBadCodeFormatWithoutCallingValidator(): void
	{
		$this->session->expects($this->atLeastOnce())->method('get')
			->with('setup_license_pending')
			->willReturn(['name' => 'Jane Smith', 'email' => 'jane@example.com']);

		$this->licenseValidator->expects($this->never())->method('verifyTrial');
		$this->flash->expects($this->once())->method('add')->with('error', $this->anything());

		($this->action)($this->createRequest(['code' => 'abc']), $this->createStub(ResponseInterface::class));
	}

	public function testFlashesOnBadCodeLengthWithoutCallingValidator(): void
	{
		$this->session->expects($this->atLeastOnce())->method('get')
			->with('setup_license_pending')
			->willReturn(['name' => 'Jane Smith', 'email' => 'jane@example.com']);

		$this->licenseValidator->expects($this->never())->method('verifyTrial');
		$this->flash->expects($this->once())->method('add')->with('error', $this->anything());

		($this->action)($this->createRequest(['code' => '12345']), $this->createStub(ResponseInterface::class));
	}

	public function testVerifiesCodeAndClearsPending(): void
	{
		$this->session->expects($this->atLeastOnce())->method('get')
			->with('setup_license_pending')
			->willReturn(['name' => 'Jane Smith', 'email' => 'jane@example.com']);

		$this->licenseValidator->expects($this->once())
			->method('verifyTrial')
			->with('jane@example.com', '123456');

		$this->session->expects($this->once())->method('delete')->with('setup_license_pending');
		$this->flash->expects($this->never())->method('add');

		($this->action)($this->createRequest(['code' => '123456']), $this->createStub(ResponseInterface::class));
	}

	public function testLicenseExceptionFlashesServerMessageAndKeepsPending(): void
	{
		$this->session->expects($this->atLeastOnce())->method('get')
			->with('setup_license_pending')
			->willReturn(['name' => 'Jane Smith', 'email' => 'jane@example.com']);

		$this->licenseValidator->method('verifyTrial')
			->willThrowException(new LicenseException('Invalid or expired code'));

		$this->session->expects($this->never())->method('delete');
		$this->flash->expects($this->once())->method('add')->with('error', $this->anything());

		$this->redirectRenderer->expects($this->once())
			->method('redirectFor')
			->with($this->anything(), 'setup-license');

		($this->action)($this->createRequest(['code' => '123456']), $this->createStub(ResponseInterface::class));
	}

	/**
	 * @param array<string,string> $body
	 */
	private function createRequest(array $body): ServerRequestInterface
	{
		$request = $this->createStub(ServerRequestInterface::class);
		$request->method('getParsedBody')->willReturn($body);

		return $request;
	}
}
