<?php

declare(strict_types=1);

namespace Tests\Unit\Action\Admin;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Action\Admin\SyncAction;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Sync\Service\SyncService;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;

#[AllowMockObjectsWithoutExpectations]
final class SyncActionTest extends TestCase
{
	private SyncAction $action;
	private MockObject $renderer;
	private Config $config;
	private MockObject $syncService;
	private Stub $request;
	private Stub $response;

	protected function setUp(): void
	{
		$this->renderer        = $this->createMock(JsonRenderer::class);
		// Config is a plain value holder, not an interface — build it without
		// the constructor rather than mocking it.
		$this->config          = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$this->syncService     = $this->createMock(SyncService::class);
		$this->request         = $this->createStub(ServerRequestInterface::class);
		$this->response        = $this->createStub(ResponseInterface::class);

		$this->action = new SyncAction(
			$this->renderer,
			$this->config,
			$this->syncService,
			$this->createStub(CollectionFetcher::class),
		);

		// Default: renderer returns response for chaining
		$this->renderer->method('json')->willReturn($this->response);
		$this->response->method('withStatus')->willReturn($this->response);
	}

	/**
	 * Stand in for the resolved `sync` config bucket. SyncAction reads
	 * Config::$sync rather than settings.json so a remote set in tcms.php is
	 * honoured; Config is mutable, so assigning after construction is enough.
	 *
	 * @param array<string,mixed> $sync
	 */
	private function syncSettings(array $sync): void
	{
		$this->config->sync = $sync;
	}

	public function testReturnsErrorWhenSyncNotConfigured(): void
	{
		$this->syncSettings([]);

		$this->renderer->expects($this->once())
			->method('json')
			->with($this->response, $this->callback(function (array $data): bool {
				expect($data['success'])->toBeFalse();
				expect($data['error'])->toContain('not configured');

				return true;
			}))
			->willReturn($this->response);

		($this->action)($this->request, $this->response, ['action' => 'push']);
	}

	public function testReturnsErrorWhenUrlEmpty(): void
	{
		$this->syncSettings(['url' => '', 'key' => 'some-key']);

		$this->renderer->expects($this->once())
			->method('json')
			->with($this->response, $this->callback(function (array $data): bool {
				expect($data['success'])->toBeFalse();

				return true;
			}))
			->willReturn($this->response);

		($this->action)($this->request, $this->response, ['action' => 'push']);
	}

	public function testPushDelegatesToSyncService(): void
	{
		$this->syncSettings([
			'url' => 'https://production.example.com',
			'key' => 'api-key',
		]);

		$this->request->method('getParsedBody')->willReturn([]);

		$pushResult = OperationResult::success('Push complete.', [
			'schemas'   => 2,
			'templates' => 1,
		]);

		$this->syncService->expects($this->once())
			->method('push')
			->with('https://production.example.com', 'api-key', null, null)
			->willReturn($pushResult);

		$this->renderer->expects($this->once())
			->method('json')
			->with($this->response, $pushResult->toArray())
			->willReturn($this->response);

		($this->action)($this->request, $this->response, ['action' => 'push']);
	}

	public function testPullDelegatesToSyncService(): void
	{
		$this->syncSettings([
			'url' => 'https://production.example.com',
			'key' => 'api-key',
		]);

		$this->request->method('getParsedBody')->willReturn([]);

		$pullResult = OperationResult::success('Pull complete.', [
			'schemas'   => 3,
			'templates' => 2,
		]);

		$this->syncService->expects($this->once())
			->method('pull')
			->with('https://production.example.com', 'api-key', null, null)
			->willReturn($pullResult);

		$this->renderer->expects($this->once())
			->method('json')
			->with($this->response, $pullResult->toArray())
			->willReturn($this->response);

		($this->action)($this->request, $this->response, ['action' => 'pull']);
	}

	public function testPassesSchemaAndTemplateFilters(): void
	{
		$this->syncSettings([
			'url' => 'https://example.com',
			'key' => 'key',
		]);

		$this->request->method('getParsedBody')->willReturn([
			'schemas'   => ['products', 'invoice'],
			'templates' => ['blog-post'],
		]);

		$this->syncService->expects($this->once())
			->method('push')
			->with('https://example.com', 'key', ['products', 'invoice'], ['blog-post'])
			->willReturn(OperationResult::success('Push complete.', ['schemas' => 2, 'templates' => 1]));

		($this->action)($this->request, $this->response, ['action' => 'push']);
	}

	public function testReturnsErrorForUnknownAction(): void
	{
		$this->syncSettings([
			'url' => 'https://example.com',
			'key' => 'key',
		]);

		$this->request->method('getParsedBody')->willReturn([]);

		$this->renderer->expects($this->once())
			->method('json')
			->with($this->response, $this->callback(function (array $data): bool {
				expect($data['success'])->toBeFalse();
				expect($data['error'])->toContain('Unknown sync action');

				return true;
			}))
			->willReturn($this->response);

		($this->action)($this->request, $this->response, ['action' => 'invalid']);
	}

	public function testReturns502OnSyncServiceFailure(): void
	{
		$this->syncSettings([
			'url' => 'https://example.com',
			'key' => 'key',
		]);

		$this->request->method('getParsedBody')->willReturn([]);

		$this->syncService->method('push')
			->willThrowException(new \RuntimeException('Connection refused'));

		$this->renderer->expects($this->once())
			->method('json')
			->with($this->response, $this->callback(function (array $data): bool {
				expect($data['success'])->toBeFalse();
				expect($data['error'])->toContain('Connection refused');

				return true;
			}))
			->willReturn($this->response);

		($this->action)($this->request, $this->response, ['action' => 'push']);
	}

	public function testSeedSelectionReachesPushAsAnAllOrNothingMap(): void
	{
		$this->syncSettings([
			'url' => 'https://production.example.com',
			'key' => 'api-key',
		]);

		$this->request->method('getParsedBody')->willReturn([
			'seed_objects' => ['blog', 'faq'],
		]);

		// All-or-nothing: every value is null (every object in the
		// collection). The UI has no way to express an id list.
		$this->syncService->expects($this->once())
			->method('push')
			->with(
				'https://production.example.com',
				'api-key',
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				['blog' => null, 'faq' => null],
				false,
			)
			->willReturn(OperationResult::success('Push complete.', []));

		($this->action)($this->request, $this->response, ['action' => 'push']);
	}

	public function testTheUiCanNeverOverwrite(): void
	{
		// Overwriting is CLI-only, behind --force. No form field, however
		// crafted, may flip the 8th argument.
		$this->syncSettings([
			'url' => 'https://production.example.com',
			'key' => 'api-key',
		]);

		$this->request->method('getParsedBody')->willReturn([
			'seed_objects' => ['blog'],
			'overwrite'    => '1',
			'force'        => 'true',
		]);

		$this->syncService->expects($this->once())
			->method('push')
			->with(
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				false,
			)
			->willReturn(OperationResult::success('Push complete.', []));

		($this->action)($this->request, $this->response, ['action' => 'push']);
	}

	public function testSeedSelectionIgnoresCollectionsTheUiMustNotOffer(): void
	{
		// A hand-crafted POST must not reach auth (never offered), the
		// binary-only collections, or a collection that has its own section.
		$this->syncSettings([
			'url' => 'https://production.example.com',
			'key' => 'api-key',
		]);

		$this->request->method('getParsedBody')->willReturn([
			'seed_objects' => ['blog', 'auth', 'image', 'playground', 'builder-pages'],
		]);

		$this->syncService->expects($this->once())
			->method('push')
			->with(
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				['blog' => null],
				false,
			)
			->willReturn(OperationResult::success('Push complete.', []));

		($this->action)($this->request, $this->response, ['action' => 'push']);
	}

	public function testPullNeverCarriesASeedSelection(): void
	{
		// Seeding is push-only. The section stays visible in the UI, so a
		// pull can carry the field — it must be dropped, not forwarded.
		$this->syncSettings([
			'url' => 'https://production.example.com',
			'key' => 'api-key',
		]);

		$this->request->method('getParsedBody')->willReturn([
			'seed_objects' => ['blog'],
		]);

		$this->syncService->expects($this->once())
			->method('pull')
			->with('https://production.example.com', 'api-key', null, null)
			->willReturn(OperationResult::success('Pull complete.', []));

		($this->action)($this->request, $this->response, ['action' => 'pull']);
	}
}
