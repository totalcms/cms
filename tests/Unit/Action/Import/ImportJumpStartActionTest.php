<?php

namespace Tests\Unit\Action\Import;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Exception\HttpBadRequestException;
use TotalCMS\Action\Import\ImportJumpStartAction;
use TotalCMS\Domain\Auth\Access\Service\AccessManager;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Support\OperationResult;

#[AllowMockObjectsWithoutExpectations]
final class ImportJumpStartActionTest extends TestCase
{
	private ImportJumpStartAction $action;
	private MockObject $jumpStartImporter;
	private MockObject $renderer;
	private Stub $request;
	private Stub $response;
	private Stub $access;

	protected function setUp(): void
	{
		$this->jumpStartImporter = $this->createMock(JumpStartImporter::class);
		$this->renderer          = $this->createMock(JsonRenderer::class);
		$this->request           = $this->createStub(ServerRequestInterface::class);
		$this->response          = $this->createStub(ResponseInterface::class);
		$this->access            = $this->createStub(AccessManager::class);

		// Default: anonymous / non-super-admin caller.
		$this->access->method('sessionIsSuperAdmin')->willReturn(false);

		$this->action = new ImportJumpStartAction(
			$this->jumpStartImporter,
			$this->renderer,
			$this->access,
		);
	}

	public function testImportsDemoDefinition(): void
	{
		$demoResult = OperationResult::success('Import completed successfully', [
			'collections' => [],
			'schemas'     => [],
		]);

		$this->request->method('getQueryParams')->willReturn(['demo' => 'true']);

		$this->jumpStartImporter->expects($this->once())
			->method('importDemoDefinition')
			->with(ImportTrust::None)
			->willReturn($demoResult);

		$this->renderer->expects($this->once())
			->method('json')
			->with($this->response, $demoResult->toArray())
			->willReturn($this->response);

		$result = ($this->action)($this->request, $this->response);

		$this->assertSame($this->response, $result);
	}

	public function testImportsFromUploadedFile(): void
	{
		$definition  = ['name' => 'My Project', 'collections' => []];
		$jsonContent = json_encode($definition);

		$stream = $this->createStub(StreamInterface::class);
		$stream->method('__toString')->willReturn($jsonContent);

		$file = $this->createStub(UploadedFileInterface::class);
		$file->method('getError')->willReturn(UPLOAD_ERR_OK);
		$file->method('getStream')->willReturn($stream);

		$this->request->method('getQueryParams')->willReturn([]);
		$this->request->method('getUploadedFiles')->willReturn(['jumpstart' => $file]);

		$result = OperationResult::success('Import completed successfully', ['collections' => 5]);

		$this->jumpStartImporter->expects($this->once())
			->method('importFromDefinition')
			->with($definition, false, ImportTrust::None)
			->willReturn($result);

		$this->renderer->expects($this->once())
			->method('json')
			->with($this->response, $result->toArray())
			->willReturn($this->response);

		($this->action)($this->request, $this->response);
	}

	public function testSuperAdminCallerAllowsSystemCollections(): void
	{
		$definition  = ['name' => 'My Project', 'collections' => []];
		$jsonContent = json_encode($definition);

		$stream = $this->createStub(StreamInterface::class);
		$stream->method('__toString')->willReturn($jsonContent);

		$file = $this->createStub(UploadedFileInterface::class);
		$file->method('getError')->willReturn(UPLOAD_ERR_OK);
		$file->method('getStream')->willReturn($stream);

		// Super-admin session: get(AUTH_USER) returns an id, isSuperAdmin true.
		$access = $this->createStub(AccessManager::class);
		$access->method('sessionIsSuperAdmin')->willReturn(true);

		$action = new ImportJumpStartAction($this->jumpStartImporter, $this->renderer, $access);

		$this->request->method('getQueryParams')->willReturn([]);
		$this->request->method('getUploadedFiles')->willReturn(['jumpstart' => $file]);

		$result = OperationResult::success('Import completed successfully', ['collections' => 5]);

		$this->jumpStartImporter->expects($this->once())
			->method('importFromDefinition')
			->with($definition, false, ImportTrust::Code)
			->willReturn($result);

		$this->renderer->method('json')->willReturn($this->response);

		($action)($this->request, $this->response);
	}

	public function testLoggedInNonSuperAdminDoesNotAllowSystemCollections(): void
	{
		$definition  = ['name' => 'My Project', 'collections' => []];
		$jsonContent = json_encode($definition);

		$stream = $this->createStub(StreamInterface::class);
		$stream->method('__toString')->willReturn($jsonContent);

		$file = $this->createStub(UploadedFileInterface::class);
		$file->method('getError')->willReturn(UPLOAD_ERR_OK);
		$file->method('getStream')->willReturn($stream);

		// A real, logged-in user who is NOT a super-admin — the likeliest
		// real-world bypass attempt. Must resolve to ImportTrust::None.
		$access = $this->createStub(AccessManager::class);
		$access->method('sessionIsSuperAdmin')->willReturn(false);

		$action = new ImportJumpStartAction($this->jumpStartImporter, $this->renderer, $access);

		$this->request->method('getQueryParams')->willReturn([]);
		$this->request->method('getUploadedFiles')->willReturn(['jumpstart' => $file]);

		$result = OperationResult::success('Import completed successfully', ['collections' => 5]);

		$this->jumpStartImporter->expects($this->once())
			->method('importFromDefinition')
			->with($definition, false, ImportTrust::None)
			->willReturn($result);

		$this->renderer->method('json')->willReturn($this->response);

		($action)($this->request, $this->response);
	}

	public function testThrowsExceptionWhenFileNotUploaded(): void
	{
		$this->request->method('getQueryParams')->willReturn([]);
		$this->request->method('getUploadedFiles')->willReturn([]);

		$this->expectException(HttpBadRequestException::class);
		$this->expectExceptionMessage('Upload failed');

		($this->action)($this->request, $this->response);
	}

	public function testThrowsExceptionWhenUploadHasError(): void
	{
		$file = $this->createStub(UploadedFileInterface::class);
		$file->method('getError')->willReturn(UPLOAD_ERR_NO_FILE);

		$this->request->method('getQueryParams')->willReturn([]);
		$this->request->method('getUploadedFiles')->willReturn(['jumpstart' => $file]);

		$this->expectException(HttpBadRequestException::class);
		$this->expectExceptionMessage('Upload failed');

		($this->action)($this->request, $this->response);
	}

	public function testThrowsExceptionForInvalidJson(): void
	{
		$stream = $this->createStub(StreamInterface::class);
		$stream->method('__toString')->willReturn('invalid json');

		$file = $this->createStub(UploadedFileInterface::class);
		$file->method('getError')->willReturn(UPLOAD_ERR_OK);
		$file->method('getStream')->willReturn($stream);

		$this->request->method('getQueryParams')->willReturn([]);
		$this->request->method('getUploadedFiles')->willReturn(['jumpstart' => $file]);

		$this->expectException(HttpBadRequestException::class);
		$this->expectExceptionMessage('Invalid JSON format');

		($this->action)($this->request, $this->response);
	}

	public function testThrowsExceptionForNonArrayJson(): void
	{
		$stream = $this->createStub(StreamInterface::class);
		$stream->method('__toString')->willReturn('"string"');

		$file = $this->createStub(UploadedFileInterface::class);
		$file->method('getError')->willReturn(UPLOAD_ERR_OK);
		$file->method('getStream')->willReturn($stream);

		$this->request->method('getQueryParams')->willReturn([]);
		$this->request->method('getUploadedFiles')->willReturn(['jumpstart' => $file]);

		$this->expectException(HttpBadRequestException::class);
		$this->expectExceptionMessage('Invalid JSON format');

		($this->action)($this->request, $this->response);
	}

	public function testDemoModeUsesImportDemoDefinition(): void
	{
		$this->request->method('getQueryParams')->willReturn(['demo' => 'true']);

		$this->jumpStartImporter->expects($this->once())
			->method('importDemoDefinition')
			->willReturn(OperationResult::success());

		$this->jumpStartImporter->expects($this->never())
			->method('importFromDefinition');

		$this->renderer->method('json')->willReturn($this->response);

		($this->action)($this->request, $this->response);
	}
}
