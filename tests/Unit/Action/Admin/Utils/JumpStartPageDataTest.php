<?php

declare(strict_types=1);

namespace Tests\Unit\Action\Admin\Utils;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Action\Admin\Utils\JumpStartPageData;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Package\Export\Service\PackageSharer;
use TotalCMS\Domain\Schema\Service\SchemaLister;
use TotalCMS\Domain\Template\Service\TemplateLister;

final class JumpStartPageDataTest extends TestCase
{
	public function testListsCustomSchemasAndAllCollections(): void
	{
		$schemas     = $this->createStub(SchemaLister::class);
		$collections = $this->createStub(CollectionLister::class);
		$schemas->method('listCustomSchemas')->willReturn(['custom']);
		$collections->method('listAllCollections')->willReturn([$this->collection('blog', 'Blog')]);

		$data = $this->pageData($schemas, $collections)
			->build($this->createStub(ServerRequestInterface::class), 'jumpstart', '');

		$this->assertSame(['custom'], $data['jumpstartData']['schemas']);
		// The export form's own lists ride along.
		$this->assertSame([['id' => 'blog']], $data['candidates']);
		$this->assertSame(['pages/home'], $data['templates']);
		$this->assertSame(JumpStartPageData::PICK_LIMIT, $data['pickLimit']);
		$this->assertSame(['blog'], array_map(static fn (CollectionData $c): string => $c->id, $data['jumpstartData']['collections']));
	}

	public function testCollectionsAreSortedByDisplayedNameNotId(): void
	{
		$schemas     = $this->createStub(SchemaLister::class);
		$collections = $this->createStub(CollectionLister::class);
		$schemas->method('listCustomSchemas')->willReturn([]);
		// The lister returns id order; the picker shows names, so it must
		// not come out as [Zebra, Apples, mid].
		$collections->method('listAllCollections')->willReturn([
			$this->collection('a-first', 'Zebra'),
			$this->collection('b-second', 'Apples'),
			$this->collection('c-third', 'mid'),
		]);

		$data = $this->pageData($schemas, $collections)
			->build($this->createStub(ServerRequestInterface::class), 'jumpstart', '');

		$this->assertSame(
			['Apples', 'mid', 'Zebra'],
			array_map(static fn (CollectionData $c): string => $c->name, $data['jumpstartData']['collections']),
		);
	}

	private function pageData(SchemaLister $schemas, CollectionLister $collections): JumpStartPageData
	{
		$sharer    = $this->createStub(PackageSharer::class);
		$templates = $this->createStub(TemplateLister::class);
		$sharer->method('candidates')->willReturn([['id' => 'blog']]);
		$templates->method('listBuilderTemplates')->willReturn(['pages/home']);

		return new JumpStartPageData($schemas, $collections, $sharer, $templates);
	}

	private function collection(string $id, string $name): CollectionData
	{
		$collection       = (new \ReflectionClass(CollectionData::class))->newInstanceWithoutConstructor();
		$collection->id   = $id;
		$collection->name = $name;

		return $collection;
	}
}
