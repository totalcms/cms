<?php

namespace Tests\Unit\Action\Sync;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Slim\Exception\HttpBadRequestException;
use TotalCMS\Action\Sync\SyncImportAction;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\Auth\Access\Service\AccessManager;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Support\OperationResult;

#[AllowMockObjectsWithoutExpectations]
final class SyncImportActionTest extends TestCase
{
	private MockObject $jumpStartImporter;
	private Stub $renderer;
	private Stub $request;
	private Stub $response;

	protected function setUp(): void
	{
		$this->jumpStartImporter = $this->createMock(JumpStartImporter::class);
		$this->renderer          = $this->createStub(JsonRenderer::class);
		$this->request           = $this->createStub(ServerRequestInterface::class);
		$this->response          = $this->createStub(ResponseInterface::class);
	}

	private function actionWithAccess(AccessManager $access): SyncImportAction
	{
		return new SyncImportAction($this->jumpStartImporter, $this->renderer, $access);
	}

	private function stubBody(string $json): void
	{
		$stream = $this->createStub(StreamInterface::class);
		$stream->method('__toString')->willReturn($json);
		$this->request->method('getBody')->willReturn($stream);
	}

	public function testNonSuperAdminSyncDoesNotAuthorizeSystemCollections(): void
	{
		$definition = ['name' => 'Mirror', 'objects' => []];
		$this->stubBody((string)json_encode($definition));

		// Anonymous caller: no AUTH_USER in session and no API key.
		$access = $this->createStub(AccessManager::class);
		$access->method('sessionIsSuperAdmin')->willReturn(false);

		// upsert = true (sync semantics), and no trust with what runs code.
		$this->jumpStartImporter->expects($this->once())
			->method('importFromDefinition')
			->with($definition, true, ImportTrust::None)
			->willReturn(OperationResult::success());

		$this->renderer->method('json')->willReturn($this->response);

		($this->actionWithAccess($access))($this->request, $this->response);
	}

	public function testLoggedInNonSuperAdminSyncDoesNotAuthorizeSystemCollections(): void
	{
		$definition = ['name' => 'Mirror', 'objects' => []];
		$this->stubBody((string)json_encode($definition));

		// A real, logged-in user who is NOT a super-admin — the likeliest
		// real-world bypass attempt.
		$access = $this->createStub(AccessManager::class);
		$access->method('sessionIsSuperAdmin')->willReturn(false);

		$this->jumpStartImporter->expects($this->once())
			->method('importFromDefinition')
			->with($definition, true, ImportTrust::None)
			->willReturn(OperationResult::success());

		$this->renderer->method('json')->willReturn($this->response);

		($this->actionWithAccess($access))($this->request, $this->response);
	}

	public function testSuperAdminSyncAuthorizesSystemCollections(): void
	{
		$definition = ['name' => 'Mirror', 'objects' => []];
		$this->stubBody((string)json_encode($definition));

		$access = $this->createStub(AccessManager::class);
		$access->method('sessionIsSuperAdmin')->willReturn(true);

		$this->jumpStartImporter->expects($this->once())
			->method('importFromDefinition')
			->with($definition, true, ImportTrust::Code)
			->willReturn(OperationResult::success());

		$this->renderer->method('json')->willReturn($this->response);

		($this->actionWithAccess($access))($this->request, $this->response);
	}

	/**
	 * A key with the Sync Manager permission was made by a super-admin (only
	 * they can create keys) for exactly this, so it may push everything sync
	 * moves, automations included.
	 *
	 * @return array<string,array{list<string>,bool}>
	 */
	public static function syncKeys(): array
	{
		return [
			'Sync Manager permission' => [['/sync'], true],
			'all endpoints'           => [['*'], true],
			'other endpoints only'    => [['/collections', '/import'], false],
		];
	}

	/**
	 * @param list<string> $paths
	 */
	#[DataProvider('syncKeys')]
	public function testApiKeyWithSyncPermissionAuthorizesSystemCollections(array $paths, bool $allowed): void
	{
		$definition = ['name' => 'Mirror', 'objects' => []];
		$this->stubBody((string)json_encode($definition));

		$key = new ApiKeyData(['id' => 'k1', 'name' => 'Sync', 'key' => 'x', 'created' => '', 'scopes' => ['methods' => ['GET', 'POST'], 'paths' => $paths]]);
		$this->request->method('getAttribute')->willReturnCallback(fn (string $name): mixed => match ($name) {
			'authMethod' => 'apikey',
			'apiKey'     => $key,
			default      => null,
		});

		$access = $this->createStub(AccessManager::class);
		$access->method('sessionIsSuperAdmin')->willReturn(false);

		$this->jumpStartImporter->expects($this->once())
			->method('importFromDefinition')
			->with($definition, true, $allowed ? ImportTrust::Code : ImportTrust::None)
			->willReturn(OperationResult::success());

		$this->renderer->method('json')->willReturn($this->response);

		($this->actionWithAccess($access))($this->request, $this->response);
	}

	public function testThrowsOnEmptyBody(): void
	{
		$this->stubBody('');
		$access = $this->createStub(AccessManager::class);

		$this->expectException(HttpBadRequestException::class);

		($this->actionWithAccess($access))($this->request, $this->response);
	}

	public function testThrowsOnInvalidJson(): void
	{
		$this->stubBody('not json');
		$access = $this->createStub(AccessManager::class);

		$this->expectException(HttpBadRequestException::class);

		($this->actionWithAccess($access))($this->request, $this->response);
	}

	public function testThrowsWhenJsonRootIsNotAnObject(): void
	{
		$this->stubBody('"a string"');
		$access = $this->createStub(AccessManager::class);

		$this->expectException(HttpBadRequestException::class);

		($this->actionWithAccess($access))($this->request, $this->response);
	}
}
