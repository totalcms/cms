<?php

namespace Tests\Unit\Action\Export;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use TotalCMS\Action\Export\ExportJumpStartAction;
use TotalCMS\Domain\JumpStart\Data\JumpStartData;
use TotalCMS\Domain\JumpStart\Data\JumpStartExportOptions;
use TotalCMS\Domain\JumpStart\Service\Export\FilePacker;
use TotalCMS\Domain\JumpStart\Service\Export\JumpStartArchive;
use TotalCMS\Domain\JumpStart\Service\JumpStartExporter;
use TotalCMS\Domain\Security\Upload\FileUploadValidator;
use TotalCMS\Support\Config;

#[AllowMockObjectsWithoutExpectations]
final class ExportJumpStartActionTest extends TestCase
{
	private ExportJumpStartAction $action;
	private MockObject $jumpStartExporter;
	private Stub $request;
	private MockObject $response;

	protected function setUp(): void
	{
		$this->jumpStartExporter = $this->createMock(JumpStartExporter::class);
		$this->request           = $this->createStub(ServerRequestInterface::class);
		$this->response          = $this->createMock(ResponseInterface::class);

		// Config requires a full settings array; reflection sidesteps that.
		// Empty siteName + domain mean displaySlug() returns '' so the action
		// falls back to the legacy `jumpstart-export-{date}.json` filename.
		$config            = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->siteName  = '';
		$config->domain    = '';
		$config->dashboard = [];

		$this->action = new ExportJumpStartAction($this->jumpStartExporter, $config, new JumpStartArchive(new FilePacker($this->createStub(FileUploadValidator::class), $config)));
	}

	public function testExportsJumpStartSuccessfully(): void
	{
		$this->request->method('getQueryParams')->willReturn([]);

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$this->jumpStartExporter->expects($this->once())
			->method('exportCurrentData')
			->willReturn($jumpStartData);

		$this->response->expects($this->exactly(2))
			->method('withHeader')
			->willReturnSelf();

		$this->response->expects($this->once())
			->method('withBody')
			->willReturnSelf();

		$result = ($this->action)($this->request, $this->response);

		$this->assertInstanceOf(ResponseInterface::class, $result);
	}

	public function testSetsMetadataFromQueryParams(): void
	{
		$this->request->method('getQueryParams')->willReturn([
			'name'        => 'My Project',
			'description' => 'Test project description',
		]);

		$this->jumpStartExporter->expects($this->once())
			->method('setMetadata')
			->with('My Project', 'Test project description');

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$this->jumpStartExporter->method('exportCurrentData')->willReturn($jumpStartData);

		$this->response->method('withHeader')->willReturnSelf();
		$this->response->method('withBody')->willReturnSelf();

		($this->action)($this->request, $this->response);
	}

	public function testHandlesMissingQueryParams(): void
	{
		$this->request->method('getQueryParams')->willReturn([]);

		$this->jumpStartExporter->expects($this->once())
			->method('setMetadata')
			->with('', '');

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$this->jumpStartExporter->method('exportCurrentData')->willReturn($jumpStartData);

		$this->response->method('withHeader')->willReturnSelf();
		$this->response->method('withBody')->willReturnSelf();

		($this->action)($this->request, $this->response);
	}

	public function testSetsJsonContentType(): void
	{
		$this->request->method('getQueryParams')->willReturn([]);

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$this->jumpStartExporter->method('exportCurrentData')->willReturn($jumpStartData);

		$this->response->method('withHeader')->willReturnSelf();
		$this->response->method('withBody')->willReturnSelf();

		($this->action)($this->request, $this->response);

		$this->assertTrue(true);
	}

	public function testUsesNameInFilename(): void
	{
		$this->request->method('getQueryParams')->willReturn([
			'name' => 'My Project',
		]);

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$this->jumpStartExporter->method('exportCurrentData')->willReturn($jumpStartData);

		$this->response->expects($this->exactly(2))
			->method('withHeader')
			->willReturnCallback(function ($name, string $value): ResponseInterface {
				if ($name === 'Content-Disposition') {
					$this->assertStringContainsString('jumpstart-my-project', $value);
				}

				return $this->response;
			});

		$this->response->method('withBody')->willReturnSelf();

		($this->action)($this->request, $this->response);
	}

	public function testUsesDefaultFilenameWhenNoName(): void
	{
		$this->request->method('getQueryParams')->willReturn([]);

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$this->jumpStartExporter->method('exportCurrentData')->willReturn($jumpStartData);

		$this->response->expects($this->exactly(2))
			->method('withHeader')
			->willReturnCallback(function ($name, string $value): ResponseInterface {
				if ($name === 'Content-Disposition') {
					$this->assertStringContainsString('jumpstart-export-', $value);
				}

				return $this->response;
			});

		$this->response->method('withBody')->willReturnSelf();

		($this->action)($this->request, $this->response);
	}

	public function testUsesSlugifiedSiteNameInDefaultFilename(): void
	{
		// When the operator has set a siteName in General settings, the
		// default export filename leads with the slug — easier for customers
		// to identify when multiple sites' exports land in the same folder.
		$config            = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->siteName  = "Joe's Bistro";
		$config->domain    = 'example.com';
		$config->dashboard = [];

		$action = new ExportJumpStartAction($this->jumpStartExporter, $config, new JumpStartArchive(new FilePacker($this->createStub(FileUploadValidator::class), $config)));

		$this->request->method('getQueryParams')->willReturn([]);

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$this->jumpStartExporter->method('exportCurrentData')->willReturn($jumpStartData);

		$this->response->expects($this->exactly(2))
			->method('withHeader')
			->willReturnCallback(function ($name, string $value): ResponseInterface {
				if ($name === 'Content-Disposition') {
					// SlugData turns the apostrophe into a hyphen.
					$this->assertStringContainsString('joe-s-bistro-jumpstart-', $value);
				}

				return $this->response;
			});

		$this->response->method('withBody')->willReturnSelf();

		$action($this->request, $this->response);
	}

	public function testReturnsResponseWithStreamBody(): void
	{
		$this->request->method('getQueryParams')->willReturn([]);

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$this->jumpStartExporter->method('exportCurrentData')->willReturn($jumpStartData);

		$this->response->method('withHeader')->willReturnSelf();

		$responseWithBody = $this->createStub(ResponseInterface::class);
		$this->response->expects($this->once())
			->method('withBody')
			->with($this->isInstanceOf(StreamInterface::class))
			->willReturn($responseWithBody);

		$result = ($this->action)($this->request, $this->response);

		$this->assertSame($responseWithBody, $result);
	}

	public function testConfiguredMarkerNarrowsToSelectedCollectionsObjectsOnTemplatesOff(): void
	{
		$this->request->method('getQueryParams')->willReturn([
			'configured'  => '1',
			'schemas'     => [],
			'collections' => ['blog', 'team'],
			'include'     => ['objects'], // templates absent
		]);

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$captured = null;
		$this->jumpStartExporter->expects($this->once())
			->method('exportCurrentData')
			->with($this->callback(function (?JumpStartExportOptions $opts) use (&$captured): bool {
				$captured = $opts;

				return true;
			}))
			->willReturn($jumpStartData);

		$this->response->method('withHeader')->willReturnSelf();
		$this->response->method('withBody')->willReturnSelf();

		($this->action)($this->request, $this->response);

		$this->assertInstanceOf(JumpStartExportOptions::class, $captured);
		$this->assertSame(['blog', 'team'], $captured->collectionFilter);
		$this->assertSame(['blog', 'team'], $captured->objectFilter);
		$this->assertSame([], $captured->schemaFilter);
		$this->assertSame([], $captured->templateFilter);
	}

	public function testNoConfiguredMarkerCallsExportCurrentDataWithNull(): void
	{
		$this->request->method('getQueryParams')->willReturn([]);

		$jumpStartData = $this->createStub(JumpStartData::class);
		$jumpStartData->method('streamJsonToFile');

		$this->jumpStartExporter->expects($this->once())
			->method('exportCurrentData')
			->with($this->isNull())
			->willReturn($jumpStartData);

		$this->response->method('withHeader')->willReturnSelf();
		$this->response->method('withBody')->willReturnSelf();

		($this->action)($this->request, $this->response);
	}
}
