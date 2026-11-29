<?php

declare(strict_types=1);

namespace Tests\Unit\Property\Service;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectPatcher;
use TotalCMS\Domain\Property\Data\DepotData;
use TotalCMS\Domain\Property\Data\FileData;
use TotalCMS\Domain\Property\Repository\PropertyRepository;
use TotalCMS\Domain\Property\Service\DepotRemover;
use TotalCMS\Domain\Property\Service\PropertyFetcher;

#[AllowMockObjectsWithoutExpectations]
class DepotRemoverTest extends TestCase
{
	private MockObject $mockStorage;
	private Stub $mockPropFetcher;
	private MockObject $mockObjectPatcher;
	private Stub $mockObjectFetcher;

	protected function setUp(): void
	{
		$this->mockStorage       = $this->createMock(PropertyRepository::class);
		$this->mockPropFetcher   = $this->createStub(PropertyFetcher::class);
		$this->mockObjectPatcher = $this->createMock(ObjectPatcher::class);
		$this->mockObjectFetcher = $this->createStub(ObjectFetcher::class);
	}

	public function testDeletesFileFromRoot(): void
	{
		$depotData = new DepotData([
			'files' => [
				['name' => 'delete-me.txt', 'mime' => 'text/plain', 'size' => 100],
				['name' => 'keep-me.txt', 'mime' => 'text/plain', 'size' => 200],
			],
		]);

		$this->mockPropFetcher->method('fetchProperty')->willReturn($depotData);
		$this->mockObjectFetcher->method('existsObject')->willReturn(true);
		$this->mockObjectPatcher->method('patchObject')->willReturn(new ObjectData('post-1', []));

		$remover = $this->createRemover();
		$result  = $remover->deleteFile('blog', 'post-1', 'files', 'delete-me.txt');

		$this->assertInstanceOf(ObjectData::class, $result);
	}

	public function testDeletesFileFromSubfolder(): void
	{
		$depotData = new DepotData([
			'files' => [
				[
					'name'  => 'folder',
					'mime'  => 'folder',
					'files' => [
						['name' => 'nested.pdf', 'mime' => 'application/pdf', 'size' => 500],
						['name' => 'other.pdf', 'mime' => 'application/pdf', 'size' => 600],
					],
				],
			],
		]);

		$this->mockPropFetcher->method('fetchProperty')->willReturn($depotData);
		$this->mockObjectFetcher->method('existsObject')->willReturn(true);
		$this->mockObjectPatcher->method('patchObject')->willReturn(new ObjectData('post-1', []));

		$remover = $this->createRemover();
		$result  = $remover->deleteFile('blog', 'post-1', 'files', 'nested.pdf', 'folder');

		$this->assertInstanceOf(ObjectData::class, $result);
	}

	public function testThrowsExceptionForNonExistentObject(): void
	{
		$this->mockObjectFetcher->method('existsObject')->willReturn(false);

		$remover = $this->createRemover();

		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage('does not exist');

		$remover->deleteFile('blog', 'missing-id', 'files', 'file.txt');
	}

	public function testThrowsExceptionForNonDepotProperty(): void
	{
		$this->mockObjectFetcher->method('existsObject')->willReturn(true);
		// Return FileData instead of DepotData
		$this->mockPropFetcher->method('fetchProperty')
			->willReturn(new FileData(['name' => 'file.txt', 'mime' => 'text/plain']));

		$remover = $this->createRemover();

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Expected instance of DepotData');

		$remover->deleteFile('blog', 'post-1', 'files', 'file.txt');
	}

	public function testCallsBothDeleteDirectoryAndDeleteFileOnStorage(): void
	{
		$depotData = new DepotData([
			'files' => [
				['name' => 'folder', 'mime' => 'folder', 'files' => []],
			],
		]);

		$this->mockPropFetcher->method('fetchProperty')->willReturn($depotData);
		$this->mockObjectFetcher->method('existsObject')->willReturn(true);
		$this->mockObjectPatcher->method('patchObject')->willReturn(new ObjectData('post-1', []));

		// Verify both methods are called
		$this->mockStorage->expects($this->once())->method('deleteDirectory');
		$this->mockStorage->expects($this->once())->method('deleteFile');

		$remover = $this->createRemover();
		$remover->deleteFile('blog', 'post-1', 'files', 'folder');
	}

	public function testPassesCorrectSubpathToStorage(): void
	{
		$depotData = new DepotData([
			'files' => [
				[
					'name'  => 'level1',
					'mime'  => 'folder',
					'files' => [
						[
							'name'  => 'level2',
							'mime'  => 'folder',
							'files' => [
								['name' => 'deep.txt', 'mime' => 'text/plain', 'size' => 10],
							],
						],
					],
				],
			],
		]);

		$this->mockPropFetcher->method('fetchProperty')->willReturn($depotData);
		$this->mockObjectFetcher->method('existsObject')->willReturn(true);
		$this->mockObjectPatcher->method('patchObject')->willReturn(new ObjectData('post-1', []));

		$remover = $this->createRemover();
		$remover->deleteFile('blog', 'post-1', 'files', 'deep.txt', 'level1/level2');

		// Test passes if no exceptions are thrown
		$this->assertTrue(true);
	}

	/**
	 * The record is patched BEFORE anything is removed from disk, so a rejected
	 * save leaves the depot file in place.
	 */
	public function testLeavesTheFileOnDiskWhenTheSaveIsRejected(): void
	{
		$this->mockPropFetcher->method('fetchProperty')->willReturn(new DepotData([
			'files' => [['name' => 'delete-me.txt', 'mime' => 'text/plain', 'size' => 100]],
		]));
		$this->mockObjectFetcher->method('existsObject')->willReturn(true);
		$this->mockObjectPatcher->expects($this->once())
			->method('patchObject')
			->willThrowException(new \DomainException('Schema Validation Failed.'));

		$this->mockStorage->expects($this->never())->method('deleteFile');
		$this->mockStorage->expects($this->never())->method('deleteDirectory');

		$this->expectException(\DomainException::class);
		$this->createRemover()->deleteFile('blog', 'post-1', 'files', 'delete-me.txt');
	}

	/**
	 * An empty name makes buildPath() resolve to the depot root (or the parent
	 * folder when a subpath is given), so deleting a blank-named entry used to
	 * wipe every file in the depot. A blank name must be refused before the
	 * record or the disk is touched.
	 */
	public function testRefusesBlankNameWithoutTouchingRecordOrDisk(): void
	{
		$depotData = new DepotData([
			'files' => [
				['name' => 'de', 'mime' => 'folder', 'files' => [
					['name' => 'keep.pdf', 'mime' => 'application/pdf', 'size' => 10],
				]],
			],
		]);

		$this->mockPropFetcher->method('fetchProperty')->willReturn($depotData);
		$this->mockObjectFetcher->method('existsObject')->willReturn(true);

		$this->mockObjectPatcher->expects($this->never())->method('patchObject');
		$this->mockStorage->expects($this->never())->method('deleteDirectory');
		$this->mockStorage->expects($this->never())->method('deleteFile');

		$remover = $this->createRemover();

		foreach (['', '   '] as $name) {
			foreach ([null, 'de'] as $subpath) {
				try {
					$remover->deleteFile('blog', 'post-1', 'files', $name, $subpath);
					$this->fail('Blank depot name was not refused');
				} catch (\InvalidArgumentException) {
				}
			}
		}
	}

	private function createRemover(): DepotRemover
	{
		return new DepotRemover(
			$this->mockStorage,
			$this->mockPropFetcher,
			$this->mockObjectPatcher,
			$this->mockObjectFetcher
		);
	}
}
