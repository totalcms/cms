<?php

namespace Tests\Unit\Domain\Import;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Import\JsonImporter;
use TotalCMS\Domain\Import\RecordBatchImporter;
use TotalCMS\Domain\JobQueue\Service\JobQueuer;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectImporter;
use TotalCMS\Factory\LoggerFactory;

#[AllowMockObjectsWithoutExpectations]
final class JsonImporterTest extends TestCase
{
	private JsonImporter $importer;
	private Stub $collectionFetcher;
	private Stub $objectFetcher;
	private Stub $objectImporter;
	private EventDispatcher $eventDispatcher;
	private Stub $jobQueuer;
	private Stub $logger;

	protected function setUp(): void
	{
		$this->collectionFetcher = $this->createMock(CollectionFetcher::class);
		$this->objectFetcher     = $this->createMock(ObjectFetcher::class);
		$this->objectImporter    = $this->createMock(ObjectImporter::class);
		$this->eventDispatcher   = new EventDispatcher(new NullLogger());
		$this->jobQueuer         = $this->createMock(JobQueuer::class);
		$this->logger            = $this->createStub(LoggerInterface::class);

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn($this->logger);

		$this->importer = new JsonImporter(
			$this->collectionFetcher,
			new RecordBatchImporter($this->objectFetcher, $this->objectImporter, $this->eventDispatcher, $this->jobQueuer),
			$loggerFactory
		);
	}

	public function testImportsJsonSuccessfully(): void
	{
		$jsonData = json_encode([
			['id' => 'record-1', 'name' => 'Test 1'],
			['id' => 'record-2', 'name' => 'Test 2'],
		]);

		$file = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->method('existsObject')->willReturn(false);

		$this->objectImporter->expects($this->exactly(2))
			->method('importObject');

		$count = $this->importer->import('products', $file);

		$this->assertEquals(2, $count);
	}

	public function testIdsAreSlugifiedLikeTheCsvImporterDoes(): void
	{
		// The CSV importer normalises incoming ids through SlugData; the JSON
		// importer did not, so the same id in the two formats produced two
		// different objects. Both the exists check and the write use the slug.
		$file = $this->createUploadedFile((string)json_encode([
			['id' => 'Hello World!', 'name' => 'Test'],
		]));

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->expects($this->once())
			->method('existsObject')
			->with('products', 'hello-world')
			->willReturn(false);
		$this->objectImporter->expects($this->once())
			->method('importObject')
			->with('products', $this->callback(fn (array $record): bool => $record['id'] === 'hello-world'));

		$this->assertSame(1, $this->importer->import('products', $file));
	}

	public function testThrowsExceptionForNonexistentCollection(): void
	{
		$file = $this->createUploadedFile('[]');

		$this->collectionFetcher->expects($this->once())
			->method('collectionExists')
			->with('nonexistent')
			->willReturn(false);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Collection does not exist: nonexistent');

		$this->importer->import('nonexistent', $file);
	}

	public function testThrowsExceptionForInvalidJson(): void
	{
		$file = $this->createUploadedFile('invalid json');

		$this->collectionFetcher->method('collectionExists')->willReturn(true);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid JSON structure');

		$this->importer->import('products', $file);
	}

	public function testThrowsExceptionForNonArrayJson(): void
	{
		$file = $this->createUploadedFile('"string"');

		$this->collectionFetcher->method('collectionExists')->willReturn(true);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid JSON structure');

		$this->importer->import('products', $file);
	}

	public function testSkipsExistingObjects(): void
	{
		$jsonData = json_encode([
			['id' => 'existing', 'name' => 'Existing'],
			['id' => 'new', 'name' => 'New'],
		]);

		$file = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->method('existsObject')
			->willReturnMap([
				['products', 'existing', true],
				['products', 'new', false],
			]);

		$this->objectImporter->expects($this->once())
			->method('importObject');

		$count = $this->importer->import('products', $file);

		$this->assertEquals(1, $count);
	}

	public function testUpdateModeUpdatesExistingObjects(): void
	{
		$jsonData = json_encode([
			['id' => 'existing', 'name' => 'Updated'],
		]);

		$file = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->method('existsObject')->willReturn(true);

		$this->objectImporter->expects($this->once())
			->method('updateObject')
			->with('products', ['id' => 'existing', 'name' => 'Updated']);

		$count = $this->importer->import('products', $file, true);

		$this->assertEquals(1, $count);
	}

	public function testUpdateModeSkipsNonexistentObjects(): void
	{
		$jsonData = json_encode([
			['id' => 'nonexistent', 'name' => 'Test'],
		]);

		$file = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->method('existsObject')->willReturn(false);

		$this->objectImporter->expects($this->never())
			->method('updateObject');

		$count = $this->importer->import('products', $file, true);

		$this->assertEquals(0, $count);
	}

	public function testQueuesJobsWhenQueueJobsEnabled(): void
	{
		$jsonData = json_encode([
			['id' => 'record-1', 'name' => 'Test'],
		]);

		$file = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->method('existsObject')->willReturn(false);

		$this->importer->queueJobs();

		$this->jobQueuer->expects($this->once())
			->method('queueImport')
			->with('products', ['id' => 'record-1', 'name' => 'Test']);

		$this->objectImporter->expects($this->never())
			->method('importObject');

		$this->importer->import('products', $file);
	}

	public function testQueuesUpdateJobsInUpdateMode(): void
	{
		$jsonData = json_encode([
			['id' => 'existing', 'name' => 'Updated'],
		]);

		$file = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->method('existsObject')->willReturn(true);

		$this->importer->queueJobs();

		$this->jobQueuer->expects($this->once())
			->method('queueUpdate')
			->with('products', ['id' => 'existing', 'name' => 'Updated']);

		$this->importer->import('products', $file, true);
	}

	public function testHandlesImportErrors(): void
	{
		$jsonData = json_encode([
			['id' => 'error', 'name' => 'Test'],
			['id' => 'success', 'name' => 'Test'],
		]);

		$file = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->method('existsObject')->willReturn(false);

		$objectData = $this->createStub(ObjectData::class);

		$this->objectImporter->expects($this->exactly(2))
			->method('importObject')
			->willReturnCallback(function ($collection, array $record) use ($objectData): Stub {
				if ($record['id'] === 'error') {
					throw new \Exception('Import failed');
				}

				return $objectData;
			});

		$count = $this->importer->import('products', $file);

		$this->assertEquals(1, $count);
	}

	public function testGetSkippedReportsExistingObjectsWithReason(): void
	{
		$jsonData = json_encode([
			['id' => 'existing', 'name' => 'Existing'],
			['id' => 'new', 'name' => 'New'],
		]);

		$file = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->method('existsObject')
			->willReturnMap([
				['products', 'existing', true],
				['products', 'new', false],
			]);

		$count   = $this->importer->import('products', $file);
		$skipped = $this->importer->getSkipped();

		$this->assertEquals(1, $count);
		$this->assertCount(1, $skipped);
		$this->assertSame('existing', $skipped[0]['id']);
		$this->assertSame(0, $skipped[0]['offset']);
		$this->assertStringContainsString('already exists', $skipped[0]['reason']);
	}

	public function testGetSkippedCapturesImportErrorReason(): void
	{
		$jsonData = json_encode([
			['id' => 'error', 'name' => 'Test'],
			['id' => 'success', 'name' => 'Test'],
		]);

		$file = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->method('existsObject')->willReturn(false);

		$objectData = $this->createStub(ObjectData::class);
		$this->objectImporter->method('importObject')
			->willReturnCallback(function ($collection, array $record) use ($objectData) {
				if ($record['id'] === 'error') {
					throw new \Exception('Boom');
				}

				return $objectData;
			});

		$count   = $this->importer->import('products', $file);
		$skipped = $this->importer->getSkipped();

		$this->assertEquals(1, $count);
		$this->assertCount(1, $skipped);
		$this->assertSame('error', $skipped[0]['id']);
		$this->assertSame('Boom', $skipped[0]['reason']);
	}

	public function testGetSkippedIsEmptyOnCleanImport(): void
	{
		$jsonData = json_encode([['id' => 'a', 'name' => 'A']]);
		$file     = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->method('existsObject')->willReturn(false);

		$this->importer->import('products', $file);

		$this->assertSame([], $this->importer->getSkipped());
	}

	public function testDispatchesImportCompletedEvent(): void
	{
		$jsonData = json_encode([['id' => 'test', 'name' => 'Test']]);

		$file = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->method('existsObject')->willReturn(false);

		$count = $this->importer->import('products', $file);

		// The importer suspends per-object index rebuilds via the dispatcher for
		// the duration of the batch. No IndexBuildListener is registered on this
		// dispatcher, so nothing resumes it — the suspended state proves the
		// importer routed suspension through the dispatcher seam.
		$this->assertTrue($this->eventDispatcher->isIndexRebuildSuspended('products'));

		$this->assertEquals(1, $count);
	}

	public function testImportNewObjectReturnsFalseForExisting(): void
	{
		$this->collectionFetcher->method('collectionExists')->willReturn(true);

		// First, import a record to set the collection
		$jsonData = json_encode([['id' => 'test', 'name' => 'Test']]);
		$file     = $this->createUploadedFile($jsonData);

		$this->objectFetcher->method('existsObject')->willReturn(true);

		$count = $this->importer->import('products', $file);

		$this->assertEquals(0, $count);
	}

	public function testUpdateObjectReturnsFalseForMissingId(): void
	{
		$jsonData = json_encode([
			['name' => 'No ID'], // Missing ID
		]);

		$file = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);

		$count = $this->importer->import('products', $file, true);

		$this->assertEquals(0, $count);
	}

	public function testImportsRecordWithoutIdCleanly(): void
	{
		// Regression (Sentry TOTAL-CMS-N9): records may omit `id` when the
		// schema autogenerates one — the importer must not warn on the missing
		// key, must not consult existsObject with it, and must count the record.
		$jsonData = json_encode([['name' => 'No ID', 'session' => 'telling-our-story']]);
		$file     = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);
		$this->objectFetcher->expects($this->never())->method('existsObject');
		$this->objectImporter->expects($this->once())->method('importObject');

		set_error_handler(static function (int $errno, string $errstr): bool {
			throw new \ErrorException($errstr, 0, $errno);
		});
		try {
			$count = $this->importer->import('products', $file);
		} finally {
			restore_error_handler();
		}

		$this->assertEquals(1, $count);
	}

	public function testQueuesRecordWithoutIdCleanly(): void
	{
		$jsonData = json_encode([['name' => 'No ID']]);
		$file     = $this->createUploadedFile($jsonData);

		$this->collectionFetcher->method('collectionExists')->willReturn(true);

		$this->importer->queueJobs();
		$this->jobQueuer->expects($this->once())
			->method('queueImport')
			->with('products', ['name' => 'No ID']);

		set_error_handler(static function (int $errno, string $errstr): bool {
			throw new \ErrorException($errstr, 0, $errno);
		});
		try {
			$count = $this->importer->import('products', $file);
		} finally {
			restore_error_handler();
		}

		$this->assertEquals(1, $count);
	}

	private function createUploadedFile(string $content): UploadedFileInterface
	{
		$stream = $this->createStub(StreamInterface::class);
		$stream->method('__toString')->willReturn($content);

		$file = $this->createStub(UploadedFileInterface::class);
		$file->method('getStream')->willReturn($stream);

		return $file;
	}
}
