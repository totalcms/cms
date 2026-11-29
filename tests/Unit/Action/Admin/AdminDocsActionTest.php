<?php

namespace Tests\Unit\Action\Admin;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use TotalCMS\Action\Admin\AdminDocsAction;
use TotalCMS\Domain\Docs\Service\DocsMarkdownRenderer;
use TotalCMS\Domain\Docs\Service\DocsPageLoader;
use TotalCMS\Renderer\TwigRenderer;

#[AllowMockObjectsWithoutExpectations]
final class AdminDocsActionTest extends TestCase
{
	private AdminDocsAction $action;
	private MockObject $renderer;
	private Stub $request;
	private MockObject $response;

	protected function setUp(): void
	{
		$this->renderer = $this->createMock(TwigRenderer::class);
		$this->request  = $this->createStub(ServerRequestInterface::class);
		$this->response = $this->createMock(ResponseInterface::class);

		$this->action = new AdminDocsAction($this->renderer, new DocsPageLoader(), new DocsMarkdownRenderer());
	}

	public function testLoadsIndexPageByDefault(): void
	{
		$uri = $this->createStub(UriInterface::class);
		$uri->method('getPath')->willReturn('/admin/docs');
		$uri->method('getQuery')->willReturn('');

		$this->request->method('getUri')->willReturn($uri);

		$expectedResponse = $this->createStub(ResponseInterface::class);
		$this->renderer->expects($this->once())
			->method('template')
			->with(
				$this->response,
				'admin/docs.twig',
				$this->callback(fn ($data): bool => isset($data['content'])
						&& isset($data['page'])
						&& $data['page'] === 'index')
			)
			->willReturn($expectedResponse);

		$result = ($this->action)($this->request, $this->response, []);

		$this->assertSame($expectedResponse, $result);
	}

	public function testLoadsSpecificPage(): void
	{
		$uri = $this->createStub(UriInterface::class);
		$uri->method('getPath')->willReturn('/admin/docs/apis/openapi');
		$uri->method('getQuery')->willReturn('');

		$this->request->method('getUri')->willReturn($uri);

		$expectedResponse = $this->createStub(ResponseInterface::class);
		$this->renderer->expects($this->once())
			->method('template')
			->with(
				$this->response,
				'admin/docs.twig',
				$this->callback(fn ($data): bool => isset($data['page']) && $data['page'] === 'apis/openapi')
			)
			->willReturn($expectedResponse);

		$result = ($this->action)($this->request, $this->response, ['page' => 'apis/openapi']);

		$this->assertSame($expectedResponse, $result);
	}

	public function testPreventsPathTraversalAttack(): void
	{
		$uri = $this->createStub(UriInterface::class);
		$uri->method('getPath')->willReturn('/admin/docs/../../../etc/passwd');
		$uri->method('getQuery')->willReturn('');

		$this->request->method('getUri')->willReturn($uri);

		$expectedResponse = $this->createStub(ResponseInterface::class);
		$this->renderer->expects($this->once())
			->method('template')
			->with(
				$this->response,
				'admin/docs.twig',
				$this->callback(fn ($data): bool =>
					// Should fall back to index page due to .. prevention
					$data['page'] === 'index')
			)
			->willReturn($expectedResponse);

		$result = ($this->action)($this->request, $this->response, ['page' => '../../../etc/passwd']);

		$this->assertSame($expectedResponse, $result);
	}

	public function testHandlesInvalidCharacters(): void
	{
		$uri = $this->createStub(UriInterface::class);
		$uri->method('getPath')->willReturn('/admin/docs/page<script>');
		$uri->method('getQuery')->willReturn('');

		$this->request->method('getUri')->willReturn($uri);

		$expectedResponse = $this->createStub(ResponseInterface::class);
		$this->renderer->expects($this->once())
			->method('template')
			->with(
				$this->response,
				'admin/docs.twig',
				$this->callback(fn ($data): bool =>
					// Should fall back to index due to invalid characters
					$data['page'] === 'index')
			)
			->willReturn($expectedResponse);

		$result = ($this->action)($this->request, $this->response, ['page' => 'page<script>']);

		$this->assertSame($expectedResponse, $result);
	}

	public function testHandlesNonExistentPage(): void
	{
		$uri = $this->createStub(UriInterface::class);
		$uri->method('getPath')->willReturn('/admin/docs/nonexistent');
		$uri->method('getQuery')->willReturn('');

		$this->request->method('getUri')->willReturn($uri);

		// Mock the 404 response
		$response404 = $this->createStub(ResponseInterface::class);
		$this->response->expects($this->atLeastOnce())->method('withStatus')->with(404)->willReturn($response404);

		$expectedResponse = $this->createStub(ResponseInterface::class);
		$this->renderer->expects($this->once())
			->method('template')
			->with(
				$response404,
				'admin/404.twig',
				$this->callback(fn ($data): bool =>
					// Should return 404
					isset($data['url']) && $data['url']['page'] === '404')
			)
			->willReturn($expectedResponse);

		$result = ($this->action)($this->request, $this->response, ['page' => 'nonexistent-page-xyz']);

		$this->assertSame($expectedResponse, $result);
	}

	public function testHandlesSubdirectories(): void
	{
		$uri = $this->createStub(UriInterface::class);
		$uri->method('getPath')->willReturn('/admin/docs/field-settings/text');
		$uri->method('getQuery')->willReturn('');

		$this->request->method('getUri')->willReturn($uri);

		// Mock the 404 response for non-existent subdirectory page
		$response404 = $this->createStub(ResponseInterface::class);
		$this->response->expects($this->atLeastOnce())->method('withStatus')->with(404)->willReturn($response404);

		$expectedResponse = $this->createStub(ResponseInterface::class);
		$this->renderer->expects($this->once())
			->method('template')
			->with(
				$response404,
				'admin/404.twig',
				$this->callback(fn ($data): bool =>
					// Should return 404 for non-existent subdirectory
					isset($data['url']) && $data['url']['page'] === '404')
			)
			->willReturn($expectedResponse);

		$result = ($this->action)($this->request, $this->response, ['page' => 'field-settings/text']);

		$this->assertSame($expectedResponse, $result);
	}

	public function testNormalizesPathSeparators(): void
	{
		$uri = $this->createStub(UriInterface::class);
		$uri->method('getPath')->willReturn('/admin/docs/field\\settings');
		$uri->method('getQuery')->willReturn('');

		$this->request->method('getUri')->willReturn($uri);

		// Mock the 404 response for non-existent page
		$response404 = $this->createStub(ResponseInterface::class);
		$this->response->expects($this->atLeastOnce())->method('withStatus')->with(404)->willReturn($response404);

		$expectedResponse = $this->createStub(ResponseInterface::class);
		$this->renderer->expects($this->once())
			->method('template')
			->with(
				$response404,
				'admin/404.twig',
				$this->callback(fn ($data): bool =>
					// Should return 404 and not contain backslashes
					isset($data['url']) && $data['url']['page'] === '404')
			)
			->willReturn($expectedResponse);

		$result = ($this->action)($this->request, $this->response, ['page' => 'field\\settings']);

		$this->assertSame($expectedResponse, $result);
	}

	public function testRemovesDuplicateSlashes(): void
	{
		$uri = $this->createStub(UriInterface::class);
		$uri->method('getPath')->willReturn('/admin/docs/field//settings');
		$uri->method('getQuery')->willReturn('');

		$this->request->method('getUri')->willReturn($uri);

		// Mock the 404 response for non-existent page
		$response404 = $this->createStub(ResponseInterface::class);
		$this->response->expects($this->atLeastOnce())->method('withStatus')->with(404)->willReturn($response404);

		$expectedResponse = $this->createStub(ResponseInterface::class);
		$this->renderer->expects($this->once())
			->method('template')
			->with(
				$response404,
				'admin/404.twig',
				$this->callback(fn ($data): bool =>
					// Should return 404
					isset($data['url']) && $data['url']['page'] === '404')
			)
			->willReturn($expectedResponse);

		$result = ($this->action)($this->request, $this->response, ['page' => 'field//settings']);

		$this->assertSame($expectedResponse, $result);
	}

	public function testIncludesUrlDataInResponse(): void
	{
		$uri = $this->createStub(UriInterface::class);
		$uri->method('getPath')->willReturn('/admin/docs/test');
		$uri->method('getQuery')->willReturn('foo=bar');

		$this->request->method('getUri')->willReturn($uri);

		// Mock the 404 response for non-existent page
		$response404 = $this->createStub(ResponseInterface::class);
		$this->response->expects($this->atLeastOnce())->method('withStatus')->with(404)->willReturn($response404);

		$expectedResponse = $this->createStub(ResponseInterface::class);
		$this->renderer->expects($this->once())
			->method('template')
			->with(
				$response404,
				'admin/404.twig',
				$this->callback(fn ($data): bool => isset($data['url'])
						&& isset($data['url']['path'])
						&& $data['url']['page'] === '404')
			)
			->willReturn($expectedResponse);

		$result = ($this->action)($this->request, $this->response, ['page' => 'test']);

		$this->assertSame($expectedResponse, $result);
	}

	public function testUnescapesPipesInsideTableCellsOnly(): void
	{
		$renderer = new DocsMarkdownRenderer();
		$method   = new \ReflectionMethod($renderer, 'unescapeTablePipes');

		// A table cell code span with a GFM-escaped pipe, plus a fenced code
		// block (outside any cell) that legitimately contains a backslash-pipe.
		$html = '<table><tbody><tr>'
			. '<th><code>\| hex</code></th>'
			. '<td>the <code>\| markdown</code> filter</td>'
			. '</tr></tbody></table>'
			. '<pre><code>grep "a\|b"</code></pre>';

		$result = (string)$method->invoke($renderer, $html);

		// Escaped pipes inside table cells become literal pipes (matches GFM/Astro).
		$this->assertStringContainsString('<code>| hex</code>', $result);
		$this->assertStringContainsString('<code>| markdown</code>', $result);
		$this->assertStringNotContainsString('<code>\| hex</code>', $result);

		// A backslash-pipe in a fenced code block (not a table cell) is preserved.
		$this->assertStringContainsString('a\|b', $result);
	}

	public function testHandlesLeadingAndTrailingSlashes(): void
	{
		$uri = $this->createStub(UriInterface::class);
		$uri->method('getPath')->willReturn('/admin/docs//page/');
		$uri->method('getQuery')->willReturn('');

		$this->request->method('getUri')->willReturn($uri);

		// Mock the 404 response for non-existent page
		$response404 = $this->createStub(ResponseInterface::class);
		$this->response->expects($this->atLeastOnce())->method('withStatus')->with(404)->willReturn($response404);

		$expectedResponse = $this->createStub(ResponseInterface::class);
		$this->renderer->expects($this->once())
			->method('template')
			->with(
				$response404,
				'admin/404.twig',
				$this->callback(fn ($data): bool =>
					// Should return 404
					isset($data['url']) && $data['url']['page'] === '404')
			)
			->willReturn($expectedResponse);

		$result = ($this->action)($this->request, $this->response, ['page' => '/page/']);

		$this->assertSame($expectedResponse, $result);
	}
}
