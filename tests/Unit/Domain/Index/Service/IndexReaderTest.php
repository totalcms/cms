<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Index\Service;

use PHPUnit\Framework\TestCase;
use TotalCMS\Domain\Index\Data\IndexData;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\RowResult;

/**
 * The index is what every listing, query and admin page reads, and this is the
 * front door to it. The case worth pinning is the one nobody sees in
 * development: no built table yet, so it has to be built before it can be
 * returned.
 */
final class IndexReaderTest extends TestCase
{
	public function testReturnsTheStoredIndexWhenOneExists(): void
	{
		$stored  = new IndexData([['id' => 'post-1']]);
		$storage = $this->createMock(IndexRepository::class);
		$storage->method('fetchIndex')->willReturn($stored);

		$builder = $this->createMock(IndexBuilder::class);
		$builder->expects($this->never())->method('syncLayout');
		$builder->expects($this->never())->method('buildIndex');

		$reader = new IndexReader($storage, $builder);

		$this->assertSame($stored, $reader->fetchIndex('blog'));
	}

	public function testBuildsTheTableWhenThereIsNoneAndReturnsWhatIsThenThere(): void
	{
		// The reader asks for the cheap "make sure it is built" and then reads
		// the repository again. It never returns a build's own return value:
		// for a large collection that is an EMPTY IndexData, and returning it
		// served an empty listing for exactly the collections too large for
		// anyone to notice quickly.
		$storage = $this->createMock(IndexRepository::class);
		$builder = $this->createMock(IndexBuilder::class);

		$built = null;
		$storage->method('fetchIndex')->willReturnCallback(static function () use (&$built): ?IndexData {
			return $built;
		});
		$builder->expects($this->once())->method('syncLayout')->with('blog')->willReturnCallback(static function () use (&$built): void {
			$built = new IndexData([['id' => 'post-1'], ['id' => 'post-2']]);
		});

		$reader = new IndexReader($storage, $builder);

		$this->assertCount(2, $reader->fetchIndex('blog')->objects);
	}

	public function testReturnsAnEmptyIndexWhenThereIsStillNoneAfterTheBuild(): void
	{
		// A build asked for from inside the same collection's build returns at
		// once (IndexBuilder), so there may be nothing to read yet. That is an
		// empty listing, never a null handed to a caller that expects IndexData.
		$storage = $this->createMock(IndexRepository::class);
		$storage->method('fetchIndex')->willReturn(null);
		$builder = $this->createMock(IndexBuilder::class);

		$reader = new IndexReader($storage, $builder);

		$this->assertCount(0, $reader->fetchIndex('blog')->objects);
	}

	public function testPassesALookupToTheRepository(): void
	{
		$query   = RowQuery::all()->where('status', 'paid');
		$result  = new RowResult([['id' => 'a']], 1);
		$storage = $this->createMock(IndexRepository::class);
		$storage->expects($this->once())->method('find')->with('orders', $query)->willReturn($result);

		$reader = new IndexReader($storage, $this->createStub(IndexBuilder::class));

		$this->assertSame($result, $reader->find('orders', $query));
	}
}
