<?php

namespace Tests\Unit\Action\Admin\ApiKey;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Action\Admin\ApiKey\ApiKeyDeleteAction;
use TotalCMS\Domain\ApiKey\Service\ApiKeyDeleter;
use TotalCMS\Renderer\JsonRenderer;

#[AllowMockObjectsWithoutExpectations]
final class ApiKeyDeleteActionTest extends TestCase
{
	private ApiKeyDeleteAction $action;
	private MockObject $apiKeyDeleter;
	private MockObject $jsonRenderer;
	private Stub $request;
	private MockObject $response;

	protected function setUp(): void
	{
		$this->apiKeyDeleter = $this->createMock(ApiKeyDeleter::class);
		$this->jsonRenderer  = $this->createMock(JsonRenderer::class);
		$this->request       = $this->createStub(ServerRequestInterface::class);
		$this->response      = $this->createMock(ResponseInterface::class);

		$this->action = new ApiKeyDeleteAction(
			$this->apiKeyDeleter,
			$this->jsonRenderer
		);
	}

	public function testDeletesApiKeySuccessfully(): void
	{
		$args = ['id' => 'test-key-id'];

		$this->apiKeyDeleter->expects($this->once())
			->method('deleteKey')
			->with('test-key-id')
			->willReturn(true);

		$jsonResponse = $this->createStub(ResponseInterface::class);
		$this->jsonRenderer->expects($this->once())
			->method('json')
			->with($this->response, [
				'success' => true,
				'message' => 'API key deleted successfully',
			])
			->willReturn($jsonResponse);

		$actualResponse = ($this->action)($this->request, $this->response, $args);

		$this->assertSame($jsonResponse, $actualResponse);
	}

	public function testReturns404WhenApiKeyNotFound(): void
	{
		$args = ['id' => 'nonexistent-key'];

		$this->apiKeyDeleter->expects($this->once())
			->method('deleteKey')
			->with('nonexistent-key')
			->willReturn(false);

		$notFoundResponse = $this->createStub(ResponseInterface::class);
		$this->response->expects($this->once())
			->method('withStatus')
			->with(404)
			->willReturn($notFoundResponse);

		$jsonResponse = $this->createStub(ResponseInterface::class);
		$this->jsonRenderer->expects($this->once())
			->method('json')
			->with($notFoundResponse, [
				'error' => [
					'message' => 'API key not found',
				],
			])
			->willReturn($jsonResponse);

		$actualResponse = ($this->action)($this->request, $this->response, $args);

		$this->assertSame($jsonResponse, $actualResponse);
	}

	public function testReturns400WhenIdIsMissing(): void
	{
		$args = [];

		$this->apiKeyDeleter->expects($this->never())
			->method('deleteKey');

		$badRequestResponse = $this->createStub(ResponseInterface::class);
		$this->response->expects($this->once())
			->method('withStatus')
			->with(400)
			->willReturn($badRequestResponse);

		$jsonResponse = $this->createStub(ResponseInterface::class);
		$this->jsonRenderer->expects($this->once())
			->method('json')
			->with($badRequestResponse, [
				'error' => [
					'message' => 'API key ID is required',
				],
			])
			->willReturn($jsonResponse);

		$actualResponse = ($this->action)($this->request, $this->response, $args);

		$this->assertSame($jsonResponse, $actualResponse);
	}

	public function testReturns400WhenIdIsEmpty(): void
	{
		$args = ['id' => ''];

		$this->apiKeyDeleter->expects($this->never())
			->method('deleteKey');

		$badRequestResponse = $this->createStub(ResponseInterface::class);
		$this->response->expects($this->once())
			->method('withStatus')
			->with(400)
			->willReturn($badRequestResponse);

		$jsonResponse = $this->createStub(ResponseInterface::class);
		$this->jsonRenderer->expects($this->once())
			->method('json')
			->with($badRequestResponse, [
				'error' => [
					'message' => 'API key ID is required',
				],
			])
			->willReturn($jsonResponse);

		$actualResponse = ($this->action)($this->request, $this->response, $args);

		$this->assertSame($jsonResponse, $actualResponse);
	}

	public function testHandlesSpecialCharactersInId(): void
	{
		$args = ['id' => 'key-with-dashes-and_underscores_123'];

		$this->apiKeyDeleter->expects($this->once())
			->method('deleteKey')
			->with('key-with-dashes-and_underscores_123')
			->willReturn(true);

		$jsonResponse = $this->createStub(ResponseInterface::class);
		$this->jsonRenderer->expects($this->once())
			->method('json')
			->with($this->response, $this->callback(fn ($data): bool => $data['success'] === true && $data['message'] === 'API key deleted successfully'))
			->willReturn($jsonResponse);

		$actualResponse = ($this->action)($this->request, $this->response, $args);

		$this->assertSame($jsonResponse, $actualResponse);
	}
}
