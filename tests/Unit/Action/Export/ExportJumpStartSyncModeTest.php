<?php

declare(strict_types=1);

namespace Tests\Unit\Action\Export;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Action\Export\ExportJumpStartAction;
use TotalCMS\Domain\JumpStart\Data\JumpStartData;
use TotalCMS\Domain\JumpStart\Service\Export\FilePacker;
use TotalCMS\Domain\JumpStart\Service\Export\JumpStartArchive;
use TotalCMS\Domain\JumpStart\Service\JumpStartExporter;
use TotalCMS\Domain\Security\Upload\FileUploadValidator;
use TotalCMS\Support\Config;

final class ExportJumpStartSyncModeTest extends TestCase
{
	private ExportJumpStartAction $action;
	private MockObject $jumpStartExporter;
	private Stub $request;
	private Stub $response;

	protected function setUp(): void
	{
		$this->jumpStartExporter = $this->createMock(JumpStartExporter::class);
		$this->request           = $this->createStub(ServerRequestInterface::class);
		$this->response          = $this->createStub(ResponseInterface::class);

		$config            = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->siteName  = '';
		$config->domain    = '';
		$config->dashboard = [];

		$this->action = new ExportJumpStartAction($this->jumpStartExporter, $config, new JumpStartArchive(new FilePacker($this->createStub(FileUploadValidator::class), $config)));

		$this->response->method('withHeader')->willReturnSelf();
		$this->response->method('withBody')->willReturnSelf();
	}

	public function testSyncModeCallsExportSyncData(): void
	{
		$this->request->method('getQueryParams')->willReturn(['mode' => 'sync']);

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$this->jumpStartExporter->expects($this->once())
			->method('exportSyncData')
			->willReturn($jumpStartData);

		$this->jumpStartExporter->expects($this->never())
			->method('exportCurrentData');

		($this->action)($this->request, $this->response);
	}

	public function testFullModeCallsExportCurrentData(): void
	{
		$this->request->method('getQueryParams')->willReturn(['mode' => 'full']);

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$this->jumpStartExporter->expects($this->once())
			->method('exportCurrentData')
			->willReturn($jumpStartData);

		$this->jumpStartExporter->expects($this->never())
			->method('exportSyncData');

		($this->action)($this->request, $this->response);
	}

	public function testDefaultModeCallsExportCurrentData(): void
	{
		$this->request->method('getQueryParams')->willReturn([]);

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$this->jumpStartExporter->expects($this->once())
			->method('exportCurrentData')
			->willReturn($jumpStartData);

		$this->jumpStartExporter->expects($this->never())
			->method('exportSyncData');

		($this->action)($this->request, $this->response);
	}
}
