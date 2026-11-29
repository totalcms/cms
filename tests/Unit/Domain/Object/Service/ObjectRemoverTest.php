<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Object\Service;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TotalCMS\Domain\Backup\Service\FileBackupStore;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Repository\ObjectRepository;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Property\Repository\PropertyRepository;

#[AllowMockObjectsWithoutExpectations]
final class ObjectRemoverTest extends TestCase
{
	private ObjectRemover $remover;
	private MockObject $propStorage;
	private MockObject $storage;
	private MockObject $objectFetcher;
	private MockObject $objectUpdater;
	private EventDispatcher $eventDispatcher;

	/** @var array<string,mixed>|null */
	private ?array $dispatchedPayload = null;

	protected function setUp(): void
	{
		$this->propStorage     = $this->createMock(PropertyRepository::class);
		$this->storage         = $this->createMock(ObjectRepository::class);
		$this->objectFetcher   = $this->createMock(ObjectFetcher::class);
		$this->objectUpdater   = $this->createMock(ObjectUpdater::class);
		$this->eventDispatcher = new EventDispatcher(new NullLogger());

		$this->eventDispatcher->listen('object.deleted', function (array $payload): void {
			$this->dispatchedPayload = $payload;
		});

		$this->remover = new ObjectRemover(
			$this->propStorage,
			$this->storage,
			$this->objectFetcher,
			$this->objectUpdater,
			$this->eventDispatcher,
			systemWriteGate(),
			$this->createStub(FileBackupStore::class),
		);
	}

	public function testDeleteObjectSuccessfully(): void
	{
		$this->storage
			->expects($this->once())
			->method('deleteObject')
			->with('posts', 'test-id')
			->willReturn(true);

		$result = $this->remover->deleteObject('posts', 'test-id');

		expect($result)->toBeTrue();
	}

	public function testDeleteObjectFailure(): void
	{
		$this->storage
			->expects($this->once())
			->method('deleteObject')
			->with('posts', 'test-id')
			->willReturn(false);

		$result = $this->remover->deleteObject('posts', 'test-id');

		expect($result)->toBeFalse();
	}

	public function testDeleteObjectDispatchesDeletedEvent(): void
	{
		$this->storage->method('deleteObject')->willReturn(true);

		$this->remover->deleteObject('posts', 'test-id');

		expect($this->dispatchedPayload)->not->toBeNull();
		expect($this->dispatchedPayload['collection'])->toBe('posts');
		expect($this->dispatchedPayload['id'])->toBe('test-id');
	}

	/**
	 * Every other listener on `object.deleted` used to be blind to what was
	 * deleted — the payload carried only the id. The backup store needs the
	 * record itself, so the remover now reads it before the delete and
	 * forwards it as `previous`.
	 */
	public function testDeleteObjectCarriesThePreviousStateOnTheEvent(): void
	{
		$record = new ObjectData('test-id', []);

		$this->storage->expects($this->atLeastOnce())->method('fetchObject')->with('posts', 'test-id')->willReturn($record);
		$this->storage->method('deleteObject')->willReturn(true);

		$this->remover->deleteObject('posts', 'test-id');

		expect($this->dispatchedPayload['previous'] ?? null)->toBe($record);
	}

	public function testDeleteOfAnUnreadableRecordStillDispatchesWithoutPrevious(): void
	{
		$this->storage->method('fetchObject')->willReturn(null);
		$this->storage->method('deleteObject')->willReturn(true);

		$this->remover->deleteObject('posts', 'test-id');

		expect($this->dispatchedPayload)->not->toBeNull();
		expect($this->dispatchedPayload)->not->toHaveKey('previous');
	}

	public function testDeleteObjectDoesNotDispatchEventOnFailure(): void
	{
		$this->storage->method('deleteObject')->willReturn(false);

		$this->remover->deleteObject('posts', 'test-id');

		expect($this->dispatchedPayload)->toBeNull();
	}

	public function testDeleteObjectPropertySetsPropertyToNull(): void
	{
		// Create mock object
		$mockObject = $this->createStub(ObjectData::class);
		$mockObject->method('toArray')->willReturn([
			'id'    => 'test-id',
			'title' => 'Test Title',
			'files' => ['file1.jpg', 'file2.jpg'],
		]);

		$updatedObject = $this->createStub(ObjectData::class);

		// Set up object fetcher expectation
		$this->objectFetcher
			->expects($this->once())
			->method('fetchObject')
			->with('posts', 'test-id')
			->willReturn($mockObject);

		// Set up property storage to delete directory
		$this->propStorage
			->expects($this->once())
			->method('deleteDirectory')
			->with('posts', 'test-id', 'files');

		// Set up object updater expectation with nullified property
		$expectedUpdatedData = [
			'id'    => 'test-id',
			'title' => 'Test Title',
			'files' => null,  // Should be null
		];

		$this->objectUpdater
			->expects($this->once())
			->method('updateObject')
			->with('posts', 'test-id', $expectedUpdatedData)
			->willReturn($updatedObject);

		// Execute
		$result = $this->remover->deleteObjectProperty('posts', 'test-id', 'files');

		// Verify
		expect($result)->toBe($updatedObject);
	}

	public function testDeleteObjectPropertyCleansUpStorageDirectory(): void
	{
		// Create mock object
		$mockObject = $this->createStub(ObjectData::class);
		$mockObject->method('toArray')->willReturn([
			'id'      => 'test-id',
			'gallery' => ['image1.jpg', 'image2.jpg'],
		]);

		$updatedObject = $this->createStub(ObjectData::class);

		// Set up object fetcher expectation
		$this->objectFetcher
			->expects($this->once())
			->method('fetchObject')
			->with('gallery-collection', 'gallery-id')
			->willReturn($mockObject);

		// Most important: verify storage cleanup is called
		$this->propStorage
			->expects($this->once())
			->method('deleteDirectory')
			->with('gallery-collection', 'gallery-id', 'images');

		// Set up object updater expectation
		$this->objectUpdater
			->expects($this->once())
			->method('updateObject')
			->willReturn($updatedObject);

		// Execute
		$result = $this->remover->deleteObjectProperty('gallery-collection', 'gallery-id', 'images');

		// Verify
		expect($result)->toBe($updatedObject);
	}

	public function testDeleteObjectPropertyMaintainsOtherProperties(): void
	{
		// Create mock object with multiple properties
		$mockObject   = $this->createStub(ObjectData::class);
		$originalData = [
			'id'          => 'test-id',
			'title'       => 'Keep This Title',
			'content'     => 'Keep This Content',
			'attachments' => ['file1.pdf', 'file2.doc'],  // This will be deleted
			'tags'        => ['tag1', 'tag2'],  // This should remain
		];
		$mockObject->method('toArray')->willReturn($originalData);

		$updatedObject = $this->createStub(ObjectData::class);

		// Set up object fetcher expectation
		$this->objectFetcher
			->expects($this->once())
			->method('fetchObject')
			->with('documents', 'doc-123')
			->willReturn($mockObject);

		// Set up property storage expectation
		$this->propStorage
			->expects($this->once())
			->method('deleteDirectory')
			->with('documents', 'doc-123', 'attachments');

		// Verify that only the specified property is nullified
		$expectedUpdatedData = [
			'id'          => 'test-id',
			'title'       => 'Keep This Title',
			'content'     => 'Keep This Content',
			'attachments' => null,  // Only this should be null
			'tags'        => ['tag1', 'tag2'],  // This should remain unchanged
		];

		$this->objectUpdater
			->expects($this->once())
			->method('updateObject')
			->with('documents', 'doc-123', $expectedUpdatedData)
			->willReturn($updatedObject);

		// Execute
		$result = $this->remover->deleteObjectProperty('documents', 'doc-123', 'attachments');

		// Verify
		expect($result)->toBe($updatedObject);
	}

	public function testDeleteNestedPropertyClearsChildAndPreservesSiblings(): void
	{
		// Existing card with image and title children. Deleting just the image
		// removes obj[mycard][image] and the disk dir at coll/id/mycard/image/.
		$existingObject = new class('test-id') extends ObjectData {
			public function __construct(string $id)
			{
				parent::__construct($id, []);
			}

			public function toArray(): array
			{
				return [
					'id'     => 'test-id',
					'mycard' => [
						'id'    => 'mycard',
						'title' => 'My card title',
						'image' => ['name' => 'photo.jpg'],
					],
				];
			}
		};

		$this->objectFetcher
			->expects($this->once())
			->method('fetchObject')
			->with('posts', 'test-id')
			->willReturn($existingObject);

		// Disk-side: must scope the delete to the nested dir (subpath = 'image').
		$this->propStorage
			->expects($this->once())
			->method('deleteDirectory')
			->with('posts', 'test-id', 'mycard', null, 'image');

		// JSON-side: image is removed, title preserved, sibling card metadata intact.
		$expectedObjectData = [
			'id'     => 'test-id',
			'mycard' => [
				'id'    => 'mycard',
				'title' => 'My card title',
			],
		];

		$updatedObject = new class('test-id') extends ObjectData {
			public function __construct(string $id)
			{
				parent::__construct($id, []);
			}
		};

		$this->objectUpdater
			->expects($this->once())
			->method('updateObject')
			->with('posts', 'test-id', $expectedObjectData)
			->willReturn($updatedObject);

		$this->remover->deleteNestedProperty('posts', 'test-id', 'mycard', 'image');
	}

	public function testDeleteNestedPropertyHandlesMultiSegmentDeckPath(): void
	{
		// Phase 3: deck-item child delete removes `obj[deckprop][itemId][childKey]`
		// and the matching nested directory on disk.
		$existingObject = new class('test-id') extends ObjectData {
			public function __construct(string $id)
			{
				parent::__construct($id, []);
			}

			public function toArray(): array
			{
				return [
					'id'     => 'test-id',
					'mydeck' => [
						'item-3' => [
							'id'    => 'item-3',
							'title' => 'Item 3',
							'image' => ['name' => 'photo.jpg'],
						],
						'item-4' => [
							'id' => 'item-4',
						],
					],
				];
			}
		};

		$this->objectFetcher
			->expects($this->once())
			->method('fetchObject')
			->with('posts', 'test-id')
			->willReturn($existingObject);

		// Disk delete must scope to the deep nested dir.
		$this->propStorage
			->expects($this->once())
			->method('deleteDirectory')
			->with('posts', 'test-id', 'mydeck', null, 'item-3/image');

		// JSON: only obj.mydeck.item-3.image is removed; siblings preserved.
		$expectedObjectData = [
			'id'     => 'test-id',
			'mydeck' => [
				'item-3' => [
					'id'    => 'item-3',
					'title' => 'Item 3',
				],
				'item-4' => [
					'id' => 'item-4',
				],
			],
		];

		$updatedObject = new class('test-id') extends ObjectData {
			public function __construct(string $id)
			{
				parent::__construct($id, []);
			}
		};

		$this->objectUpdater
			->expects($this->once())
			->method('updateObject')
			->with('posts', 'test-id', $expectedObjectData)
			->willReturn($updatedObject);

		$this->remover->deleteNestedProperty('posts', 'test-id', 'mydeck', 'item-3/image');
	}

	public function testDeleteNestedPropertyIsSafeWhenParentMissing(): void
	{
		// Object exists but has no `mycard` key — delete should be a vacuous no-op
		// at the JSON layer (still call updateObject for consistency) and still
		// attempt the disk cleanup (in case orphan files exist).
		$existingObject = new class('test-id') extends ObjectData {
			public function __construct(string $id)
			{
				parent::__construct($id, []);
			}

			public function toArray(): array
			{
				return ['id' => 'test-id'];
			}
		};

		$this->objectFetcher->method('fetchObject')->willReturn($existingObject);

		$this->propStorage
			->expects($this->once())
			->method('deleteDirectory')
			->with('posts', 'test-id', 'mycard', null, 'image');

		// Object data unchanged (no mycard key was present, none added).
		$this->objectUpdater
			->expects($this->once())
			->method('updateObject')
			->with('posts', 'test-id', ['id' => 'test-id']);

		$this->remover->deleteNestedProperty('posts', 'test-id', 'mycard', 'image');
	}

	public function testDeleteNestedPropertyLeavesTheDeckUntouchedWhenTheItemIsMissing(): void
	{
		// A directory can exist for an item id the JSON has no key for (a stale
		// upload, or an id whose case differs on a case-insensitive filesystem).
		// The walk comes up empty — the deck itself must survive intact.
		$existingObject = new class('test-id') extends ObjectData {
			public function __construct(string $id)
			{
				parent::__construct($id, []);
			}

			public function toArray(): array
			{
				return [
					'id'     => 'test-id',
					'mydeck' => [
						'item-3' => ['id' => 'item-3', 'title' => 'Item 3'],
					],
				];
			}
		};

		$this->objectFetcher->method('fetchObject')->willReturn($existingObject);

		$this->propStorage
			->expects($this->once())
			->method('deleteDirectory')
			->with('posts', 'test-id', 'mydeck', null, 'ghost/image');

		$this->objectUpdater
			->expects($this->once())
			->method('updateObject')
			->with('posts', 'test-id', [
				'id'     => 'test-id',
				'mydeck' => [
					'item-3' => ['id' => 'item-3', 'title' => 'Item 3'],
				],
			]);

		$this->remover->deleteNestedProperty('posts', 'test-id', 'mydeck', 'ghost/image');
	}

	/**
	 * The record is written BEFORE the directory goes. A rejected save (schema
	 * validation, uniqueness, a disk error) must leave the file in place —
	 * otherwise the record still names a file that no longer exists, and the
	 * file is unrecoverable. Reported against 3.5.2 with a styledtext property
	 * over a maxLength added after the content was written.
	 */
	public function testDeleteObjectPropertyLeavesTheDirectoryWhenTheSaveIsRejected(): void
	{
		$mockObject = $this->createStub(ObjectData::class);
		$mockObject->method('toArray')->willReturn(['id' => 'test-id', 'photo' => ['name' => 'hero.png']]);
		$this->objectFetcher->method('fetchObject')->willReturn($mockObject);

		$this->objectUpdater
			->expects($this->once())
			->method('updateObject')
			->willThrowException(new \DomainException('Schema Validation Failed. (/body) Maximum string length is 200, found 625'));

		$this->propStorage
			->expects($this->never())
			->method('deleteDirectory');

		$this->expectException(\DomainException::class);
		$this->remover->deleteObjectProperty('posts', 'test-id', 'photo');
	}

	public function testDeleteNestedPropertyLeavesTheDirectoryWhenTheSaveIsRejected(): void
	{
		$mockObject = $this->createStub(ObjectData::class);
		$mockObject->method('toArray')->willReturn(['id' => 'test-id', 'mycard' => ['id' => 'mycard', 'image' => ['name' => 'hero.png']]]);
		$this->objectFetcher->method('fetchObject')->willReturn($mockObject);

		$this->objectUpdater
			->expects($this->once())
			->method('updateObject')
			->willThrowException(new \DomainException('Schema Validation Failed.'));

		$this->propStorage
			->expects($this->never())
			->method('deleteDirectory');

		$this->expectException(\DomainException::class);
		$this->remover->deleteNestedProperty('posts', 'test-id', 'mycard', 'image');
	}
}
