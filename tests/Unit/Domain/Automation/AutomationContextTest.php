<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Automation;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TotalCMS\Domain\Automation\Data\AutomationContext;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Import\CsvImporter;
use TotalCMS\Domain\Import\JsonImporter;
use TotalCMS\Domain\Import\RssImporter;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Index\Service\IndexQueryService;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Index\Service\IndexSearcher;
use TotalCMS\Domain\Mailer\Service\EmailService;
use TotalCMS\Domain\Object\Service\ObjectCloner;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectPropertyIncrementer;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Property\Service\DeckItemFetcher;
use TotalCMS\Domain\Property\Service\DeckItemRemover;
use TotalCMS\Domain\Property\Service\DeckItemSaver;
use TotalCMS\Domain\Property\Service\DeckItemUpdater;
use TotalCMS\Domain\Property\Service\FileSaver;
use TotalCMS\Domain\Property\Service\ImageSaver;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Sync\Service\SyncService;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpClientInterface;
use TotalCMS\Support\PublicHttpClient;

final class AutomationContextTest extends TestCase
{
	public function testExposesServicesAndPerTriggerPayloadSlots(): void
	{
		$config         = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$deckItemSaver  = $this->createStub(DeckItemSaver::class);
		$indexBuilder   = $this->createStub(IndexBuilder::class);
		$incrementer    = $this->createStub(ObjectPropertyIncrementer::class);
		$http           = $this->createStub(HttpClientInterface::class);
		$publicHttp     = new PublicHttpClient();

		$ctx = new AutomationContext(
			indexReader: $this->createStub(IndexReader::class),
			objectFetcher: $this->createStub(ObjectFetcher::class),
			objectSaver: $this->createStub(ObjectSaver::class),
			objectUpdater: $this->createStub(ObjectUpdater::class),
			objectRemover: $this->createStub(ObjectRemover::class),
			propertyIncrementer: $incrementer,
			objectCloner: $this->createStub(ObjectCloner::class),
			deckItemSaver: $deckItemSaver,
			deckItemUpdater: $this->createStub(DeckItemUpdater::class),
			deckItemRemover: $this->createStub(DeckItemRemover::class),
			deckItemFetcher: $this->createStub(DeckItemFetcher::class),
			indexBuilder: $indexBuilder,
			indexSearcher: $this->createStub(IndexSearcher::class),
			indexQueryService: $this->createStub(IndexQueryService::class),
			collectionFetcher: $this->createStub(CollectionFetcher::class),
			schemaFetcher: $this->createStub(SchemaFetcher::class),
			fileSaver: $this->createStub(FileSaver::class),
			imageSaver: $this->createStub(ImageSaver::class),
			csvImporter: $this->createStub(CsvImporter::class),
			jsonImporter: $this->createStub(JsonImporter::class),
			rssImporter: $this->createStub(RssImporter::class),
			syncService: $this->createStub(SyncService::class),
			mailer: $this->createStub(EmailService::class),
			http: $http,
			publicHttp: $publicHttp,
			config: $config,
			logger: new NullLogger(),
			trigger: ['type' => 'schedule', 'cron' => '0 1 * * *'],
			args: ['foo' => 'bar'],
		);

		// Per-trigger payload slots.
		expect($ctx->trigger['type'])->toBe('schedule');
		expect($ctx->args['foo'])->toBe('bar');
		expect($ctx->request)->toBeNull();
		expect($ctx->event)->toBeNull();

		// The expanded service surface is wired through verbatim.
		expect($ctx->deckItemSaver)->toBe($deckItemSaver);
		expect($ctx->indexBuilder)->toBe($indexBuilder);
		expect($ctx->propertyIncrementer)->toBe($incrementer);
		expect($ctx->http)->toBe($http);
		expect($ctx->publicHttp)->toBe($publicHttp);
	}
}
