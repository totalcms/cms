<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Backup;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TotalCMS\Domain\Backup\Listener\ObjectBackupListener;
use TotalCMS\Domain\Backup\Service\BackupStore;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Event\Payload\ObjectEventPayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Property\Data\CommentsData;
use TotalCMS\Domain\Property\Data\RatingData;
use TotalCMS\Domain\Property\Data\StringData;
use TotalCMS\Support\Config;

/**
 * The listener is the only writer on the lifecycle path, so what it forwards
 * — and when it stays silent — is the whole contract. It is driven through a
 * real EventDispatcher so the payload arrives in exactly the shape the
 * container's $lazy() registration delivers (toArray(), with `previous` as a
 * live ObjectData, not its array form).
 */
final class ObjectBackupListenerTest extends TestCase
{
	private EventDispatcher $dispatcher;
	private MockObject $store;
	private Config $config;

	protected function setUp(): void
	{
		$this->store      = $this->createMock(BackupStore::class);
		$this->config     = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$this->dispatcher = new EventDispatcher(new NullLogger());

		// Two collections: "posts" on a schema of the site's own, and a store's carts.
		$collections = $this->createStub(CollectionFetcher::class);
		$collections->method('fetchCollection')->willReturnCallback(static function (string $id): ?CollectionData {
			$collection         = new CollectionData();
			$collection->id     = $id;
			$collection->schema = $id === 'baskets' ? 'commerce-cart' : 'post';

			return $id === 'gone' ? null : $collection;
		});

		$listener = new ObjectBackupListener($this->store, $this->config, $collections);
		$this->dispatcher->listen('object.updated', $listener->onObjectUpdated(...));
		$this->dispatcher->listen('object.deleted', $listener->onObjectDeleted(...));
	}

	public function testUpdateSnapshotsThePreviousStateNotTheNewOne(): void
	{
		$previous = new ObjectData('post-1', []);
		$current  = new ObjectData('post-1', []);

		$this->store
			->expects($this->once())
			->method('snapshotObject')
			->with('posts', 'post-1', $previous->toArray());

		$this->dispatcher->dispatch('object.updated', new ObjectEventPayload('posts', 'post-1', $current, $previous));
	}

	public function testDeleteSnapshotsTheFinalState(): void
	{
		$previous = new ObjectData('post-1', []);

		$this->store
			->expects($this->once())
			->method('snapshotObject')
			->with('posts', 'post-1', $previous->toArray());

		$this->dispatcher->dispatch('object.deleted', new ObjectEventPayload('posts', 'post-1', null, $previous));
	}

	public function testFirstWriteWithNoPreviousIsSkipped(): void
	{
		$this->store->expects($this->never())->method('snapshotObject');

		$this->dispatcher->dispatch('object.updated', new ObjectEventPayload('posts', 'post-1', new ObjectData('post-1', [])));
	}

	public function testDeleteOfAnUnreadableRecordIsSkipped(): void
	{
		$this->store->expects($this->never())->method('snapshotObject');

		$this->dispatcher->dispatch('object.deleted', new ObjectEventPayload('posts', 'post-1'));
	}

	public function testACountOfReviewsOrCommentsIsNotAVersion(): void
	{
		// The site counts again with every review. Ten of those would push
		// every version an editor made out of the history.
		$this->store->expects($this->never())->method('snapshotObject');

		$previous = $this->product('Hello', ['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4.0], []);
		$this->dispatcher->dispatch('object.updated', new ObjectEventPayload('posts', 'post-1', $this->product('Hello', ['max' => 5, 'total' => 2, 'sum' => 9, 'average' => 4.5], []), $previous));
		$this->dispatcher->dispatch('object.updated', new ObjectEventPayload('posts', 'post-1', $this->product('Hello', ['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4.0], ['total' => 1, 'latest' => '2026-09-05T14:02:11+00:00']), $previous));
	}

	public function testAnEditThatAlsoMovesTheCountIsAVersion(): void
	{
		$previous = $this->product('Hello', ['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4.0], []);
		$this->store->expects($this->once())->method('snapshotObject')->with('posts', 'post-1', $previous->toArray());

		$this->dispatcher->dispatch('object.updated', new ObjectEventPayload('posts', 'post-1', $this->product('Goodbye', ['max' => 5, 'total' => 2, 'sum' => 9, 'average' => 4.5], []), $previous));
	}

	/**
	 * @param array<string,mixed> $rating
	 * @param array<string,mixed> $comments
	 */
	private function product(string $title, array $rating, array $comments): ObjectData
	{
		return new ObjectData('post-1', [
			'title'    => new StringData($title),
			'rating'   => new RatingData($rating, ['max' => 5]),
			'comments' => new CommentsData($comments),
		]);
	}

	public function testACartKeepsNoHistoryWhateverItsCollectionIsCalled(): void
	{
		// A cart changes with every click and is priced again from the catalog
		// each time it is read: an old copy of one is of no use to anyone.
		$this->store->expects($this->never())->method('snapshotObject');

		$previous = new ObjectData('cart-1', []);
		$this->dispatcher->dispatch('object.updated', new ObjectEventPayload('baskets', 'cart-1', $previous, $previous));
		$this->dispatcher->dispatch('object.deleted', new ObjectEventPayload('baskets', 'cart-1', null, $previous));
	}

	public function testACollectionOnlyNamedCartsKeepsItsHistory(): void
	{
		$previous = new ObjectData('cart-1', []);
		$this->store->expects($this->once())->method('snapshotObject')->with('carts', 'cart-1', $previous->toArray());

		$this->dispatcher->dispatch('object.updated', new ObjectEventPayload('carts', 'cart-1', $previous, $previous));
	}

	public function testARecordOfACollectionThatIsGoneIsStillKept(): void
	{
		// Deleting a collection deletes its objects; their last state is what a restore needs.
		$previous = new ObjectData('post-1', []);
		$this->store->expects($this->once())->method('snapshotObject');

		$this->dispatcher->dispatch('object.deleted', new ObjectEventPayload('gone', 'post-1', null, $previous));
	}

	public function testDisabledInSettingsWritesNothing(): void
	{
		$this->config->backups = ['enable' => false];
		$this->store->expects($this->never())->method('snapshotObject');

		$previous = new ObjectData('post-1', []);
		$this->dispatcher->dispatch('object.updated', new ObjectEventPayload('posts', 'post-1', $previous, $previous));
		$this->dispatcher->dispatch('object.deleted', new ObjectEventPayload('posts', 'post-1', null, $previous));
	}

	public function testEnabledByDefaultWhenSettingIsAbsent(): void
	{
		$this->config->backups = [];
		$previous              = new ObjectData('post-1', []);

		$this->store->expects($this->once())->method('snapshotObject');

		$this->dispatcher->dispatch('object.updated', new ObjectEventPayload('posts', 'post-1', $previous, $previous));
	}
}
