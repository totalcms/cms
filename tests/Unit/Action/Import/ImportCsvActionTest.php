<?php

namespace Tests\Unit\Action\Import;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Exception\HttpBadRequestException;
use TotalCMS\Action\Import\ImportCsvAction;
use TotalCMS\Domain\Import\CsvImporter;
use TotalCMS\Renderer\JsonRenderer;

#[AllowMockObjectsWithoutExpectations]
final class ImportCsvActionTest extends TestCase
{
	private ImportCsvAction $action;
	private MockObject $csvImporter;
	private MockObject $renderer;
	private MockObject $request;
	private Stub $response;

	protected function setUp(): void
	{
		$this->csvImporter = $this->createMock(CsvImporter::class);
		$this->renderer    = $this->createMock(JsonRenderer::class);
		$this->request     = $this->createMock(ServerRequestInterface::class);
		$this->response    = $this->createStub(ResponseInterface::class);

		$this->action = new ImportCsvAction($this->csvImporter, $this->renderer);
	}

	public function testImportsCsvSuccessfully(): void
	{
		$file = $this->createStub(UploadedFileInterface::class);
		$file->method('getError')->willReturn(UPLOAD_ERR_OK);

		$this->request->expects($this->atLeastOnce())->method('getAttribute')->with('collection')->willReturn('products');
		$this->request->method('getParsedBody')->willReturn([]);
		$this->request->method('getUploadedFiles')->willReturn(['csv' => $file]);

		$this->csvImporter->expects($this->once())
			->method('import')
			->with('products', $file, false)
			->willReturn(10);

		$this->renderer->expects($this->once())
			->method('json')
			->with($this->response, ['import_count' => 10])
			->willReturn($this->response);

		$result = ($this->action)($this->request, $this->response);

		$this->assertSame($this->response, $result);
	}

	public function testThrowsExceptionWhenFileNotUploaded(): void
	{
		$this->request->expects($this->atLeastOnce())->method('getAttribute')->with('collection')->willReturn('products');
		$this->request->method('getParsedBody')->willReturn([]);
		$this->request->method('getUploadedFiles')->willReturn([]);

		$this->expectException(HttpBadRequestException::class);
		$this->expectExceptionMessage('Upload failed');

		($this->action)($this->request, $this->response);
	}

	public function testThrowsExceptionWhenUploadHasError(): void
	{
		$file = $this->createStub(UploadedFileInterface::class);
		$file->method('getError')->willReturn(UPLOAD_ERR_PARTIAL);

		$this->request->expects($this->atLeastOnce())->method('getAttribute')->with('collection')->willReturn('products');
		$this->request->method('getParsedBody')->willReturn([]);
		$this->request->method('getUploadedFiles')->willReturn(['csv' => $file]);

		$this->expectException(HttpBadRequestException::class);
		$this->expectExceptionMessage('Upload failed');

		($this->action)($this->request, $this->response);
	}

	public function testSupportsUpdateMode(): void
	{
		$file = $this->createStub(UploadedFileInterface::class);
		$file->method('getError')->willReturn(UPLOAD_ERR_OK);

		$this->request->expects($this->atLeastOnce())->method('getAttribute')->with('collection')->willReturn('products');
		$this->request->method('getParsedBody')->willReturn(['update' => 'yes']);
		$this->request->method('getUploadedFiles')->willReturn(['csv' => $file]);

		$this->csvImporter->expects($this->once())
			->method('import')
			->with('products', $file, true)
			->willReturn(5);

		$this->renderer->method('json')->willReturn($this->response);

		($this->action)($this->request, $this->response);
	}

	public function testSupportsQueueMode(): void
	{
		$file = $this->createStub(UploadedFileInterface::class);
		$file->method('getError')->willReturn(UPLOAD_ERR_OK);

		$this->request->expects($this->atLeastOnce())->method('getAttribute')->with('collection')->willReturn('products');
		$this->request->method('getParsedBody')->willReturn(['queue' => '1']);
		$this->request->method('getUploadedFiles')->willReturn(['csv' => $file]);

		$this->csvImporter->expects($this->once())
			->method('queueJobs');

		$this->csvImporter->expects($this->once())
			->method('import')
			->willReturn(20);

		$this->renderer->method('json')->willReturn($this->response);

		($this->action)($this->request, $this->response);
	}

	public function testReturnsImportCount(): void
	{
		$file = $this->createStub(UploadedFileInterface::class);
		$file->method('getError')->willReturn(UPLOAD_ERR_OK);

		$this->request->expects($this->atLeastOnce())->method('getAttribute')->with('collection')->willReturn('products');
		$this->request->method('getParsedBody')->willReturn([]);
		$this->request->method('getUploadedFiles')->willReturn(['csv' => $file]);

		$this->csvImporter->method('import')->willReturn(15);

		$this->renderer->expects($this->once())
			->method('json')
			->with($this->response, $this->callback(fn ($data): bool => isset($data['import_count']) && $data['import_count'] === 15))
			->willReturn($this->response);

		($this->action)($this->request, $this->response);
	}
}
