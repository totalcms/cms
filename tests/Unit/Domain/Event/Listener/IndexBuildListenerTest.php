<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Event\Listener;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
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
use TotalCMS\Domain\JobQueue\Service\JobQueuer;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * A save and a delete write their own row in ObjectRepository, so this
 * listener has nothing to do for them. It acts on the events that can leave a
 * table out of step in bulk: a schema change, the end of an import, the end
 * of a bulk delete.
 */
#[AllowMockObjectsWithoutExpectations]
final class IndexBuildListenerTest extends TestCase
{
	private EventDispatcher $dispatcher;
	private MockObject $indexBuilder;
	private MockObject $collectionLister;
	private MockObject $schemaFetcher;
	private MockObject $jobQueuer;

	protected function setUp(): void
	{
		$this->indexBuilder     = $this->createMock(IndexBuilder::class);
		$this->collectionLister = $this->createMock(CollectionLister::class);
		$this->dispatcher       = new EventDispatcher(new NullLogger());

		// isOrInherits() answers false for every pair here: these collections
		// use their schema directly.
		$this->schemaFetcher = $this->createMock(SchemaFetcher::class);
		$this->jobQueuer     = $this->createMock(JobQueuer::class);

		(new IndexBuildListener($this->indexBuilder, $this->collectionLister, $this->dispatcher, $this->schemaFetcher, $this->jobQueuer))->register($this->dispatcher);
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
		$collection1         = $this->createStub(CollectionData::class);
		$collection1->id     = 'posts';
		$collection1->schema = 'blog';

		$collection2         = $this->createStub(CollectionData::class);
		$collection2->id     = 'team';
		$collection2->schema = 'team-member';

		$collection3         = $this->createStub(CollectionData::class);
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

	public function testSchemaSavedReachesACollectionWhoseSchemaInheritsTheSavedOne(): void
	{
		$child         = $this->createStub(CollectionData::class);
		$child->id     = 'recipes';
		$child->schema = 'recipe';   // inherits from blog

		$this->collectionLister->method('listAllCollections')->willReturn([$child]);
		$this->schemaFetcher->expects($this->atLeastOnce())->method('isOrInherits')->with('recipe', 'blog')->willReturn(true);
		$this->indexBuilder->method('rebuildsFromFiles')->willReturn(true);

		$this->indexBuilder->expects($this->once())->method('schemaChanged')->with('recipes');
		// And a rebuild from the files is queued: a changed definition can
		// change what an old value reads as.
		$this->jobQueuer->expects($this->once())->method('queueBuildIndex')->with('recipes');

		$this->dispatcher->dispatch('schema.saved', new SchemaEventPayload('blog'));
	}

	public function testSchemaSavedQueuesNoRebuildForACollectionThatHasNoFilesToReadAgain(): void
	{
		$orders         = $this->createStub(CollectionData::class);
		$orders->id     = 'orders';
		$orders->schema = 'blog';

		$this->collectionLister->method('listAllCollections')->willReturn([$orders]);
		$this->indexBuilder->method('rebuildsFromFiles')->willReturn(false);

		$this->indexBuilder->expects($this->once())->method('schemaChanged')->with('orders');
		$this->jobQueuer->expects($this->never())->method('queueBuildIndex');

		$this->dispatcher->dispatch('schema.saved', new SchemaEventPayload('blog'));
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
