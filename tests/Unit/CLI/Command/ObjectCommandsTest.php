<?php

declare(strict_types=1);

namespace Tests\Unit\CLI\Command;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\CLI\Command\ObjectDeleteCommand;
use TotalCMS\CLI\Command\ObjectGetCommand;
use TotalCMS\CLI\Command\ObjectListCommand;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Index\Data\IndexData;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\TotalCMS;

beforeEach(function (): void {
	$this->totalcms = $this->createStub(TotalCMS::class);

	$collectionFetcher = $this->createStub(CollectionFetcher::class);
	$collectionFetcher->method('collectionExists')->willReturnCallback(
		fn (string $id): bool => $id === 'blog'
	);
	$this->totalcms->method('collectionFetcher')->willReturn($collectionFetcher);
});

describe('object:list', function (): void {
	beforeEach(function (): void {
		$indexData = new IndexData([
			['id' => 'post-1', 'title' => 'First'],
			['id' => 'post-2', 'title' => 'Second'],
			['id' => 'post-3', 'title' => 'Third'],
		]);

		$indexReader = $this->createStub(IndexReader::class);
		$indexReader->method('fetchIndex')->willReturn($indexData);
		$this->totalcms->method('indexReader')->willReturn($indexReader);

		$app     = new Application();
		$command = new ObjectListCommand($this->totalcms);
		$app->addCommand($command);
		$this->tester = new CommandTester($command);
	});

	it('lists object IDs', function (): void {
		$this->tester->execute(['collection' => 'blog']);

		$output = $this->tester->getDisplay();
		expect($output)->toContain('post-1');
		expect($output)->toContain('post-2');
		expect($output)->toContain('post-3');
		expect($output)->toContain('3 object(s)');
	});

	it('outputs JSON array with --json', function (): void {
		$this->tester->execute(['collection' => 'blog', '--json' => true]);

		$data = json_decode((string)$this->tester->getDisplay(), true);
		expect($data)->toBe(['post-1', 'post-2', 'post-3']);
	});

	it('respects --limit', function (): void {
		$this->tester->execute(['collection' => 'blog', '--limit' => '2', '--json' => true]);

		$data = json_decode((string)$this->tester->getDisplay(), true);
		expect($data)->toHaveCount(2);
	});

	it('respects --offset', function (): void {
		$this->tester->execute(['collection' => 'blog', '--offset' => '1', '--limit' => '2', '--json' => true]);

		$data = json_decode((string)$this->tester->getDisplay(), true);
		expect($data)->toHaveCount(2);
		expect($data[0])->toBe('post-2');
	});

	it('returns error for nonexistent collection', function (): void {
		$this->tester->execute(['collection' => 'nonexistent']);

		expect($this->tester->getStatusCode())->toBe(1);
	});
});

describe('object:get', function (): void {
	beforeEach(function (): void {
		$object     = $this->createStub(ObjectData::class);
		$object->id = 'post-1';
		$object->method('toArray')->willReturn([
			'id'      => 'post-1',
			'title'   => 'First Post',
			'draft'   => false,
			'content' => 'Hello world',
		]);

		$objectFetcher = $this->createStub(ObjectFetcher::class);
		$objectFetcher->method('existsObject')->willReturnCallback(
			fn (string $col, string $id): bool => $col === 'blog' && $id === 'post-1'
		);
		$objectFetcher->method('fetchObject')->willReturn($object);
		$this->totalcms->method('objectFetcher')->willReturn($objectFetcher);

		$app     = new Application();
		$command = new ObjectGetCommand($this->totalcms);
		$app->addCommand($command);
		$this->tester = new CommandTester($command);
	});

	it('shows object details', function (): void {
		$this->tester->execute(['collection' => 'blog', 'id' => 'post-1']);

		$output = $this->tester->getDisplay();
		expect($output)->toContain('Object: post-1');
	});

	it('outputs JSON with --json', function (): void {
		$this->tester->execute(['collection' => 'blog', 'id' => 'post-1', '--json' => true]);

		$data = json_decode((string)$this->tester->getDisplay(), true);
		expect($data)->toBeArray();
		expect($data['id'])->toBe('post-1');
	});

	it('returns error for nonexistent object', function (): void {
		$this->tester->execute(['collection' => 'blog', 'id' => 'nonexistent']);

		expect($this->tester->getStatusCode())->toBe(1);
	});
});

describe('object:delete', function (): void {
	beforeEach(function (): void {
		$objectFetcher = $this->createStub(ObjectFetcher::class);
		$objectFetcher->method('existsObject')->willReturnCallback(
			fn (string $col, string $id): bool => $col === 'blog' && $id === 'post-1'
		);
		$this->totalcms->method('objectFetcher')->willReturn($objectFetcher);

		$this->remover = $this->createMock(ObjectRemover::class);
		$this->totalcms->method('objectRemover')->willReturn($this->remover);

		$app     = new Application();
		$command = new ObjectDeleteCommand($this->totalcms);
		$app->addCommand($command);
		$this->tester = new CommandTester($command);
	});

	it('deletes an existing object with --force', function (): void {
		$this->remover->expects($this->once())
			->method('deleteObject')
			->with('blog', 'post-1')
			->willReturn(true);

		$this->tester->execute(['collection' => 'blog', 'id' => 'post-1', '--force' => true]);

		expect($this->tester->getStatusCode())->toBe(0);
		expect($this->tester->getDisplay())->toContain('deleted');
	});

	it('outputs JSON with --json', function (): void {
		$this->remover->method('deleteObject')->willReturn(true);

		$this->tester->execute(['collection' => 'blog', 'id' => 'post-1', '--json' => true]);

		$data = json_decode((string)$this->tester->getDisplay(), true);
		expect($data['status'])->toBe('deleted');
		expect($data['id'])->toBe('post-1');
	});

	it('refuses, with exit code 1, when nobody can answer the prompt and --force is absent', function (): void {
		// The question's default is no; taking it silently would print
		// "Aborted." and exit 0, and a cron or CI script would believe the
		// delete happened.
		$this->remover->expects($this->never())->method('deleteObject');

		$this->tester->execute(['collection' => 'blog', 'id' => 'post-1'], ['interactive' => false]);

		expect($this->tester->getStatusCode())->toBe(1)
			->and($this->tester->getDisplay())->toContain('--force');
	});

	it('returns error for nonexistent object', function (): void {
		$this->remover->expects($this->never())->method('deleteObject');

		$this->tester->execute(['collection' => 'blog', 'id' => 'nonexistent', '--force' => true]);

		expect($this->tester->getStatusCode())->toBe(1);
	});

	it('returns error for nonexistent collection', function (): void {
		$this->remover->expects($this->never())->method('deleteObject');

		$this->tester->execute(['collection' => 'nonexistent', 'id' => 'post-1', '--force' => true]);

		expect($this->tester->getStatusCode())->toBe(1);
	});
});

allowMocksWithoutExpectations();
