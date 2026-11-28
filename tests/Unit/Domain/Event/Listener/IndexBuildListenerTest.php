<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Event\Listener;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Event\Listener\IndexBuildListener;
use TotalCMS\Domain\Event\Payload\BulkEventPayload;
use TotalCMS\Domain\Event\Payload\ImportEventPayload;
use TotalCMS\Domain\Event\Payload\ObjectEventPayload;
use TotalCMS\Domain\Event\Payload\SchemaEventPayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Index\Service\IndexBuilder;

/**
 * A save and a delete write their own row in ObjectRepository, so this
 * listener has nothing to do for them. It acts on the events that can leave a
 * table out of step in bulk: a schema change, the end of an import, the end
 * of a bulk delete.
 */
final class IndexBuildListenerTest extends TestCase
{
	private EventDispatcher $dispatcher;
	private MockObject $indexBuilder;
	private MockObject $collectionLister;

	protected function setUp(): void
	{
		$this->indexBuilder     = $this->createMock(IndexBuilder::class);
		$this->collectionLister = $this->createMock(CollectionLister::class);
		$this->dispatcher       = new EventDispatcher(new NullLogger());

		(new IndexBuildListener($this->indexBuilder, $this->collectionLister, $this->dispatcher))->register($this->dispatcher);
	}

	public function testASaveOrADeleteBuildsNothing(): void
	{
		$this->indexBuilder->expects($this->never())->method('buildIndex');
		$this->indexBuilder->expects($this->never())->method('syncLayout');
		$this->indexBuilder->expects($this->never())->method('schemaChanged');

		$this->dispatcher->dispatch('object.created', new ObjectEventPayload('posts', 'a'));
		$this->dispatcher->dispatch('object.updated', new ObjectEventPayload('posts', 'a'));
		$this->dispatcher->dispatch('object.deleted', new ObjectEventPayload('posts', 'a'));
	}

	public function testSchemaSavedSyncsTheTableOfEachCollectionThatUsesIt(): void
	{
		$collection1         = $this->createMock(CollectionData::class);
		$collection1->id     = 'posts';
		$collection1->schema = 'blog';

		$collection2         = $this->createMock(CollectionData::class);
		$collection2->id     = 'team';
		$collection2->schema = 'team-member';

		$collection3         = $this->createMock(CollectionData::class);
		$collection3->id     = 'news';
		$collection3->schema = 'blog';

		$this->collectionLister
			->expects($this->once())
			->method('listAllCollections')
			->willReturn([$collection1, $collection2, $collection3]);

		// schemaChanged(), not buildIndex(): a new property or a changed index
		// list needs no rebuild; only a property whose kind changed does.
		$synced = [];
		$this->indexBuilder->expects($this->never())->method('buildIndex');
		$this->indexBuilder
			->expects($this->exactly(2))
			->method('schemaChanged')
			->willReturnCallback(function (string $collection) use (&$synced): void {
				$synced[] = $collection;
			});

		$this->dispatcher->dispatch('schema.saved', new SchemaEventPayload('blog'));

		$this->assertSame(['posts', 'news'], $synced);
	}

	public function testImportCompletedBuildsOnceAndResumes(): void
	{
		$this->dispatcher->suspendIndexRebuild('posts');

		$this->indexBuilder->expects($this->once())->method('buildIndex')->with('posts');

		$this->dispatcher->dispatch('import.completed', new ImportEventPayload('posts', 10));

		$this->assertFalse($this->dispatcher->isIndexRebuildSuspended('posts'));
	}

	public function testBulkDeletedBuildsOnceAndResumes(): void
	{
		$this->dispatcher->suspendIndexRebuild('posts');

		$this->indexBuilder->expects($this->once())->method('buildIndex')->with('posts');

		$this->dispatcher->dispatch('bulk.deleted', new BulkEventPayload('posts', ['a', 'b']));

		$this->assertFalse($this->dispatcher->isIndexRebuildSuspended('posts'));
	}
}
