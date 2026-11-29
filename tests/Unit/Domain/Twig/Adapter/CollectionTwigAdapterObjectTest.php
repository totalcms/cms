<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Twig\Adapter;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TotalCMS\Domain\Collection\Service\CollectionEditionService;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Collection\Service\ObjectUrlBuilder;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Index\Service\IndexSearcher;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Property\Data\PasswordData;
use TotalCMS\Domain\Property\Data\StringData;
use TotalCMS\Domain\Query\Service\TemplateQuery;
use TotalCMS\Domain\Twig\Adapter\CollectionTwigAdapter;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

final class CollectionTwigAdapterObjectTest extends TestCase
{
	private function makeAdapter(ObjectFetcher $objectFetcher): CollectionTwigAdapter
	{
		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

		return new CollectionTwigAdapter(
			$this->createStub(Config::class),
			$this->createStub(CollectionLister::class),
			$this->createStub(CollectionFetcher::class),
			$this->createStub(CollectionEditionService::class),
			$this->createStub(IndexReader::class),
			$this->createStub(IndexSearcher::class),
			$objectFetcher,
			$this->createStub(ObjectUrlBuilder::class),
			$this->createStub(TemplateQuery::class),
			$loggerFactory,
		);
	}

	public function testNullIdReturnsEmptyArrayInsteadOfTypeError(): void
	{
		// A pretty-URL detail page visited without a slug renders templates
		// that pass getData.id = null. Must degrade, never throw.
		$objectFetcher = $this->createMock(ObjectFetcher::class);
		$objectFetcher->expects($this->never())->method('fetchObject');

		expect($this->makeAdapter($objectFetcher)->object('blog', null))->toBe([]);
	}

	public function testEmptyIdReturnsEmptyArray(): void
	{
		$objectFetcher = $this->createMock(ObjectFetcher::class);
		$objectFetcher->expects($this->never())->method('fetchObject');

		expect($this->makeAdapter($objectFetcher)->object('blog', ''))->toBe([]);
	}

	public function testFetchExceptionReturnsEmptyArray(): void
	{
		$objectFetcher = $this->createStub(ObjectFetcher::class);
		$objectFetcher->method('fetchObject')
			->willThrowException(new \RuntimeException('Unable to fetch object'));

		expect($this->makeAdapter($objectFetcher)->object('blog', 'missing-post'))->toBe([]);
	}

	public function testObjectOmitsPasswordProperties(): void
	{
		$objectFetcher = $this->createStub(ObjectFetcher::class);
		$objectFetcher->method('fetchObject')->willReturn(new ObjectData('admin', [
			'name'     => new StringData('Admin'),
			'password' => new PasswordData('secret-pass'),
		]));

		$result = $this->makeAdapter($objectFetcher)->object('auth', 'admin');

		expect($result)->not->toHaveKey('password');
		expect($result['name'])->toBe('Admin');
	}
}
