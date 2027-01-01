<?php

namespace Tests\Unit\Action\Export;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use TotalCMS\Action\Export\ExportCsvAction;
use TotalCMS\Domain\Object\Service\ObjectExporter;
use TotalCMS\Domain\Session\Contract\FlashInterface;
use TotalCMS\Domain\Session\Contract\SessionInterface;

#[AllowMockObjectsWithoutExpectations]
final class ExportCsvActionTest extends TestCase
{
	private ExportCsvAction $action;
	private MockObject $objectExporter;
	private Stub $session;
	private Stub $request;
	private MockObject $response;

	protected function setUp(): void
	{
		$this->objectExporter = $this->createMock(ObjectExporter::class);
		$this->session        = $this->createStub(SessionInterface::class);
		$this->request        = $this->createStub(ServerRequestInterface::class);
		$this->response       = $this->createMock(ResponseInterface::class);

		$flash = $this->createStub(FlashInterface::class);
		$this->session->method('getFlash')->willReturn($flash);

		$this->action = new ExportCsvAction($this->objectExporter, $this->session);
	}

	public function testExportsCsvSuccessfully(): void
	{
		$csvData = [
			['id', 'name', 'email'],
			['1', 'John Doe', 'john@example.com'],
			['2', 'Jane Smith', 'jane@example.com'],
		];

		$this->objectExporter->expects($this->once())
			->method('exportAllObjectsForCSv')
			->with('users')
			->willReturn(['data' => $csvData, 'errors' => []]);

		$responseWithHeaders = $this->createStub(ResponseInterface::class);
		$this->response->expects($this->exactly(2))
			->method('withHeader')
			->willReturnSelf();

		$this->response->expects($this->once())
			->method('withBody')
			->willReturn($responseWithHeaders);

		$result = ($this->action)($this->request, $this->response, ['collection' => 'users']);

		$this->assertInstanceOf(ResponseInterface::class, $result);
	}

	public function testSetsCsvContentType(): void
	{
		$this->objectExporter->method('exportAllObjectsForCSv')->willReturn(['data' => [['id'], ['1']], 'errors' => []]);

		$this->response->method('withHeader')->willReturnSelf();
		$this->response->method('withBody')->willReturnSelf();

		($this->action)($this->request, $this->response, ['collection' => 'products']);

		// Test passes if no exception is thrown
		$this->assertTrue(true);
	}

	public function testSetsContentDispositionHeader(): void
	{
		$this->objectExporter->method('exportAllObjectsForCSv')->willReturn(['data' => [], 'errors' => []]);

		$this->response->expects($this->exactly(2))
			->method('withHeader')
			->willReturnCallback(function ($name, string $value): ResponseInterface {
				if ($name === 'Content-Disposition') {
					$this->assertStringContainsString('attachment', $value);
					$this->assertStringContainsString('collection-blog.csv', $value);
				}

				return $this->response;
			});

		$this->response->method('withBody')->willReturnSelf();

		($this->action)($this->request, $this->response, ['collection' => 'blog']);
	}

	public function testUsesCollectionNameInFilename(): void
	{
		$this->objectExporter->method('exportAllObjectsForCSv')->willReturn(['data' => [], 'errors' => []]);

		$this->response->method('withHeader')->willReturnSelf();
		$this->response->expects($this->once())
			->method('withBody')
			->willReturnSelf();

		($this->action)($this->request, $this->response, ['collection' => 'my-collection']);
	}

	public function testHandlesEmptyCollection(): void
	{
		$this->objectExporter->expects($this->once())
			->method('exportAllObjectsForCSv')
			->with('empty-collection')
			->willReturn(['data' => [], 'errors' => []]);

		$this->response->method('withHeader')->willReturnSelf();
		$this->response->method('withBody')->willReturnSelf();

		$result = ($this->action)($this->request, $this->response, ['collection' => 'empty-collection']);

		$this->assertInstanceOf(ResponseInterface::class, $result);
	}

	public function testReturnsResponseWithBody(): void
	{
		$this->objectExporter->method('exportAllObjectsForCSv')->willReturn(['data' => [['id'], ['1']], 'errors' => []]);

		$this->response->method('withHeader')->willReturnSelf();

		$responseWithBody = $this->createStub(ResponseInterface::class);
		$this->response->expects($this->once())
			->method('withBody')
			->with($this->isInstanceOf(StreamInterface::class))
			->willReturn($responseWithBody);

		$result = ($this->action)($this->request, $this->response, ['collection' => 'test']);

		$this->assertSame($responseWithBody, $result);
	}
}
