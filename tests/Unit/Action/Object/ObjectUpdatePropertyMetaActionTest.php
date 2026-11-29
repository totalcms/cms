<?php

namespace Tests\Unit\Action\Object;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Action\Object\ObjectUpdatePropertyMetaAction;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Property\Service\FileFetcher;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Transformer\ObjectMetaTransformer;

#[AllowMockObjectsWithoutExpectations]
final class ObjectUpdatePropertyMetaActionTest extends TestCase
{
	private ObjectUpdatePropertyMetaAction $action;
	private MockObject $objectUpdater;
	private MockObject $renderer;
	private Stub $fileFetcher;
	private Stub $request;
	private Stub $response;

	protected function setUp(): void
	{
		$this->objectUpdater = $this->createMock(ObjectUpdater::class);
		$this->renderer      = $this->createMock(JsonRenderer::class);
		$this->fileFetcher   = $this->createStub(FileFetcher::class);
		$this->request       = $this->createStub(ServerRequestInterface::class);
		$this->response      = $this->createStub(ResponseInterface::class);

		// Default: paths in these tests are filenames, not directories — so the
		// action's filesystem dispatch falls through to the existing meta flow.
		$this->fileFetcher->method('isNestedDirectory')->willReturn(false);

		$this->action = new ObjectUpdatePropertyMetaAction($this->renderer, $this->objectUpdater, $this->fileFetcher);
	}

	public function testUpdatesPropertyMetaSuccessfully(): void
	{
		$args = [
			'collection' => 'products',
			'id'         => 'product-1',
			'property'   => 'gallery',
			'name'       => 'image1.jpg',
		];

		$data = ['alt' => 'Updated alt text'];

		$this->request->method('getParsedBody')->willReturn($data);
		$this->request->method('getQueryParams')->willReturn([]);

		$objectData = $this->createStub(ObjectData::class);

		$this->objectUpdater->expects($this->once())
			->method('updateObjectPropertyMeta')
			->with('products', 'product-1', 'gallery', 'image1.jpg', $data, null)
			->willReturn($objectData);

		$this->renderer->expects($this->once())
			->method('jsonItem')
			->with($this->response, $objectData, $this->anything())
			->willReturn($this->response);

		$result = ($this->action)($this->request, $this->response, $args);

		$this->assertSame($this->response, $result);
	}

	public function testPassesOptionalPathParameter(): void
	{
		$args = [
			'collection' => 'blog',
			'id'         => 'post-5',
			'property'   => 'images',
			'name'       => 'header.jpg',
		];

		$data = ['alt' => 'Header image'];

		$this->request->method('getParsedBody')->willReturn($data);
		$this->request->method('getQueryParams')->willReturn(['path' => 'uploads/2024']);

		$objectData = $this->createStub(ObjectData::class);

		$this->objectUpdater->expects($this->once())
			->method('updateObjectPropertyMeta')
			->with('blog', 'post-5', 'images', 'header.jpg', $data, 'uploads/2024')
			->willReturn($objectData);

		$this->renderer->method('jsonItem')->willReturn($this->response);

		($this->action)($this->request, $this->response, $args);
	}

	public function testPassesNullWhenNoPathParameter(): void
	{
		$args = [
			'collection' => 'test',
			'id'         => 'test-1',
			'property'   => 'files',
			'name'       => 'doc.pdf',
		];

		$this->request->method('getParsedBody')->willReturn([]);
		$this->request->method('getQueryParams')->willReturn([]);

		$objectData = $this->createStub(ObjectData::class);

		$this->objectUpdater->expects($this->once())
			->method('updateObjectPropertyMeta')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $this->anything(), null)
			->willReturn($objectData);

		$this->renderer->method('jsonItem')->willReturn($this->response);

		($this->action)($this->request, $this->response, $args);
	}

	public function testPassesBodyDataToUpdater(): void
	{
		$args = [
			'collection' => 'products',
			'id'         => 'product-1',
			'property'   => 'gallery',
			'name'       => 'image1.jpg',
		];

		$data = [
			'alt'  => 'Product image',
			'tags' => ['featured', 'new'],
		];

		$this->request->method('getParsedBody')->willReturn($data);
		$this->request->method('getQueryParams')->willReturn([]);

		$objectData = $this->createStub(ObjectData::class);

		$this->objectUpdater->expects($this->once())
			->method('updateObjectPropertyMeta')
			->with($this->anything(), $this->anything(), $this->anything(), $this->anything(), $data, $this->anything())
			->willReturn($objectData);

		$this->renderer->method('jsonItem')->willReturn($this->response);

		($this->action)($this->request, $this->response, $args);
	}

	public function testReturnsJsonItemWithTransformer(): void
	{
		$args = [
			'collection' => 'test',
			'id'         => 'test-1',
			'property'   => 'prop',
			'name'       => 'file.jpg',
		];

		$this->request->method('getParsedBody')->willReturn([]);
		$this->request->method('getQueryParams')->willReturn([]);

		$objectData = $this->createStub(ObjectData::class);

		$this->objectUpdater->method('updateObjectPropertyMeta')->willReturn($objectData);

		$this->renderer->expects($this->once())
			->method('jsonItem')
			->with($this->response, $objectData, $this->isInstanceOf(ObjectMetaTransformer::class))
			->willReturn($this->response);

		($this->action)($this->request, $this->response, $args);
	}
}
