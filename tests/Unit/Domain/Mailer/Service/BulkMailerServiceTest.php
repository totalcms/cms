<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Mailer\Service;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Activity\Service\MailActivity;
use TotalCMS\Domain\Index\Service\IndexFilter;
use TotalCMS\Domain\JobQueue\Data\JobData;
use TotalCMS\Domain\JobQueue\Service\JobQueuer;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\Mailer\Data\MailerData;
use TotalCMS\Domain\Mailer\Repository\BulkMailerRepository;
use TotalCMS\Domain\Mailer\Service\BulkMailerService;
use TotalCMS\Domain\Mailer\Service\EmailLayout;
use TotalCMS\Domain\Mailer\Service\EmailSender;
use TotalCMS\Domain\Mailer\Service\EmailService;
use TotalCMS\Domain\Mailer\Service\BulkUnsubscribe;
use TotalCMS\Domain\Mailer\Service\MailerFetcher;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

#[AllowMockObjectsWithoutExpectations]
final class BulkMailerServiceTest extends TestCase
{
	private BulkMailerService $service;
	private Stub $mailerFetcher;
	private MockObject $indexFilter;
	private MockObject $objectFetcher;
	private MockObject $jobQueuer;
	private MockObject $editionFeatures;
	private MockObject $twigEngine;
	private Stub $logger;
	private MockObject $bulkMailerRepository;
	private MockObject $activity;
	private MockObject $unsubscribe;
	private Stub $layout;

	protected function setUp(): void
	{
		// Hands the rendered body back as it came; the layout has its own tests.
		$this->layout = $this->createStub(EmailLayout::class);
		$this->layout->method('compose')->willReturnArgument(0);

		$this->mailerFetcher   = $this->createStub(MailerFetcher::class);
		$this->indexFilter     = $this->createMock(IndexFilter::class);
		$this->objectFetcher   = $this->createMock(ObjectFetcher::class);
		$this->jobQueuer       = $this->createMock(JobQueuer::class);
		$this->editionFeatures = $this->createMock(EditionFeatureService::class);
		$this->twigEngine      = $this->createMock(TwigEngine::class);
		$this->logger          = $this->createStub(LoggerInterface::class);

		$this->bulkMailerRepository = $this->createMock(BulkMailerRepository::class);
		$this->activity             = $this->createMock(MailActivity::class);
		$this->unsubscribe          = $this->createMock(BulkUnsubscribe::class);

		// By default, allow bulk mailer actions
		$this->editionFeatures->method('can')->willReturn(true);

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn($this->logger);

		$this->service = new BulkMailerService(
			$this->mailerFetcher,
			$this->indexFilter,
			$this->objectFetcher,
			$this->jobQueuer,
			$this->editionFeatures,
			$this->emailService($loggerFactory),
			$this->bulkMailerRepository,
			$this->activity,
			$this->unsubscribe,
			$loggerFactory,
		);
	}

	/**
	 * A real EmailService around the Twig mock: the preview goes through it,
	 * and these tests say what Twig hands back.
	 */
	private function emailService(LoggerFactory $loggerFactory): EmailService
	{
		return new EmailService(
			$this->mailerFetcher,
			$this->createStub(EmailSender::class),
			$this->twigEngine,
			$this->createStub(Config::class),
			$this->editionFeatures,
			$this->createStub(MailActivity::class),
			$this->layout,
			fakeInkyRenderer($loggerFactory),
			$loggerFactory,
		);
	}

	// ── queueBulkSend tests ──

	public function testReturnsErrorWhenEditionCheckFails(): void
	{
		$this->editionFeatures = $this->createMock(EditionFeatureService::class);
		$this->editionFeatures->expects($this->atLeastOnce())->method('can')
			->with(EditionFeature::BULK_MAILER)
			->willReturn(false);

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn($this->logger);

		$service = new BulkMailerService(
			$this->mailerFetcher,
			$this->indexFilter,
			$this->objectFetcher,
			$this->jobQueuer,
			$this->editionFeatures,
			$this->emailService($loggerFactory),
			$this->bulkMailerRepository,
			$this->createStub(MailActivity::class),
			$this->createStub(BulkUnsubscribe::class),
			$loggerFactory,
		);

		$result = $service->queueBulkSend('test-mailer', 'subscribers');

		$this->assertFalse($result->success);
		$this->assertStringContainsString('Pro edition', $result->message);
	}

	public function testReturnsErrorWhenMailerNotFound(): void
	{
		$this->mailerFetcher->method('fetchMailer')
			->willThrowException(new \Exception('Not found'));

		$result = $this->service->queueBulkSend('nonexistent', 'subscribers');

		$this->assertFalse($result->success);
		$this->assertStringContainsString('not found', $result->message);
	}

	public function testReturnsErrorWhenMailerIsInactive(): void
	{
		$mailer = $this->createMailerData(active: false);
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers');

		$this->assertFalse($result->success);
		$this->assertStringContainsString('not active', $result->message);
	}

	public function testReturnsErrorWhenBulkCollectionIsEmpty(): void
	{
		$mailer = $this->createMailerData(bulkCollection: '');
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);

		$result = $this->service->queueBulkSend('test-mailer', '');

		$this->assertFalse($result->success);
		$this->assertStringContainsString('collection is required', $result->message);
	}

	public function testReturnsErrorWhenNoMatchingObjectsFound(): void
	{
		$mailer = $this->createMailerData();
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([]);

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers');

		$this->assertFalse($result->success);
		$this->assertStringContainsString('No matching objects', $result->message);
	}

	public function testQueuesJobsForEachMatchingObject(): void
	{
		$mailer = $this->createMailerData();
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);

		$this->indexFilter->method('fetchFilteredIndex')->willReturn([
			['id' => 'obj-1'],
			['id' => 'obj-2'],
			['id' => 'obj-3'],
		]);

		$jobData = $this->createStub(JobData::class);
		$this->jobQueuer->expects($this->exactly(3))
			->method('queueEmail')
			->willReturn($jobData);

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers');

		$this->assertTrue($result->success);
		$this->assertSame(3, $result->data['count']);
		$this->assertArrayHasKey('batchId', $result->data);
	}

	public function testRecordsTheQueuedSendOnce(): void
	{
		$this->mailerFetcher->method('fetchMailer')->willReturn($this->createMailerData());
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([['id' => 'obj-1'], ['id' => 'obj-2']]);
		$this->jobQueuer->method('queueEmail')->willReturn($this->createStub(JobData::class));

		$this->activity->expects($this->once())->method('bulkQueued')->with('test-mailer', 'subscribers', 2, null);

		$this->service->queueBulkSend('test-mailer', 'subscribers');
	}

	public function testPassesOverrideToThroughToJobData(): void
	{
		$mailer = $this->createMailerData();
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([['id' => 'obj-1']]);

		$jobData = $this->createStub(JobData::class);
		$this->jobQueuer->expects($this->once())
			->method('queueEmail')
			->with(
				$this->callback(fn (array $data): bool => $data['overrideTo'] === 'override@example.com'),
				$this->anything()
			)
			->willReturn($jobData);

		$this->service->queueBulkSend('test-mailer', 'subscribers', '', '', null, 'override@example.com');
	}

	public function testConvertsTheScheduleFromSiteTimeToUtc(): void
	{
		// The admin posts a datetime-local value in the site's timezone; the
		// job queue compares against SQLite's UTC CURRENT_TIMESTAMP.
		$tz = date_default_timezone_get();
		date_default_timezone_set('America/New_York');

		try {
			$this->mailerFetcher->method('fetchMailer')->willReturn($this->createMailerData());
			$this->indexFilter->method('fetchFilteredIndex')->willReturn([['id' => 'obj-1']]);
			$this->jobQueuer->expects($this->once())
				->method('queueEmail')
				->with($this->anything(), '2026-03-01 17:00:00')
				->willReturn($this->createStub(JobData::class));

			$this->service->queueBulkSend('test-mailer', 'subscribers', '', '', '2026-03-01T12:00');
		} finally {
			date_default_timezone_set($tz);
		}
	}

	public function testRejectsAnUnparseableSchedule(): void
	{
		$this->mailerFetcher->method('fetchMailer')->willReturn($this->createMailerData());
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([['id' => 'obj-1']]);
		$this->jobQueuer->expects($this->never())->method('queueEmail');

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers', '', '', 'next blursday');

		$this->assertFalse($result->success);
		$this->assertStringContainsString('Invalid schedule', $result->message);
	}

	public function testPassesIncludeExcludeFiltersToIndexFilter(): void
	{
		$mailer = $this->createMailerData();
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);

		$this->indexFilter->expects($this->once())
			->method('fetchFilteredIndex')
			->with(
				'subscribers',
				$this->callback(fn (array $options): bool => $options['include'] === 'status:active'
					&& $options['exclude'] === 'type:draft')
			)
			->willReturn([]);

		$this->service->queueBulkSend('test-mailer', 'subscribers', 'status:active', 'type:draft');
	}

	public function testSkipsObjectsWithEmptyIds(): void
	{
		$mailer = $this->createMailerData();
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([
			['id' => 'obj-1'],
			['id'   => ''],
			['name' => 'no-id'],
		]);

		$jobData = $this->createStub(JobData::class);
		$this->jobQueuer->expects($this->once())
			->method('queueEmail')
			->willReturn($jobData);

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers');

		$this->assertTrue($result->success);
		$this->assertSame(1, $result->data['count']);
	}

	public function testReturnsCorrectSuccessStructure(): void
	{
		$mailer = $this->createMailerData();
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([['id' => 'obj-1']]);

		$jobData = $this->createStub(JobData::class);
		$this->jobQueuer->method('queueEmail')->willReturn($jobData);

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers');

		$this->assertTrue($result->success);
		$this->assertArrayHasKey('batchId', $result->data);
		$this->assertStringStartsWith('bulk_', $result->data['batchId']);
		$this->assertSame(1, $result->data['count']);
		$this->assertStringContainsString('1 emails', $result->message);
	}

	public function testLeavesOutObjectsThatAlreadyReceivedTheEmail(): void
	{
		$this->mailerFetcher->method('fetchMailer')->willReturn($this->createMailerData());
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([['id' => 'obj-1'], ['id' => 'obj-2'], ['id' => 'obj-3']]);
		$this->bulkMailerRepository->method('fetchDeliveredObjectIds')->willReturn(['obj-2' => true]);

		$queued = [];
		$this->jobQueuer->method('queueEmail')
			->willReturnCallback(function (array $data) use (&$queued): JobData {
				$queued[] = $data['objectId'];

				return $this->createMock(JobData::class);
			});
		$this->bulkMailerRepository->expects($this->once())->method('recordBatch')
			->with($this->stringStartsWith('bulk_'), 'test-mailer', 'subscribers', 2, 1, null, null);

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers');

		$this->assertTrue($result->success);
		$this->assertSame(['obj-1', 'obj-3'], $queued);
		$this->assertSame(1, $result->data['excluded']);
		$this->assertStringContainsString('1 left out', $result->message);
	}

	public function testFailsWhenEveryObjectAlreadyReceivedTheEmail(): void
	{
		// "Queued N emails" followed by N silent skips is what hid this from
		// the operator; say so up front instead.
		$this->mailerFetcher->method('fetchMailer')->willReturn($this->createMailerData());
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([['id' => 'obj-1'], ['id' => 'obj-2']]);
		$this->bulkMailerRepository->method('fetchDeliveredObjectIds')->willReturn(['obj-1' => true, 'obj-2' => true]);
		$this->jobQueuer->expects($this->never())->method('queueEmail');
		$this->bulkMailerRepository->expects($this->never())->method('recordBatch');

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers');

		$this->assertFalse($result->success);
		$this->assertStringContainsString('already received', $result->message);
	}

	public function testLeavesOutRecipientsWhoUnsubscribed(): void
	{
		$this->mailerFetcher->method('fetchMailer')->willReturn($this->createMailerData());
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([['id' => 'obj-1'], ['id' => 'obj-2', 'unsubscribed' => true]]);
		$this->unsubscribe->method('isUnsubscribed')->willReturnCallback(static fn (string $c, array $row): bool => ($row['unsubscribed'] ?? false) === true);

		$queued = [];
		$this->jobQueuer->method('queueEmail')
			->willReturnCallback(function (array $data) use (&$queued): JobData {
				$queued[] = $data['objectId'];

				return $this->createMock(JobData::class);
			});
		$this->bulkMailerRepository->expects($this->once())->method('recordBatch')
			->with($this->anything(), 'test-mailer', 'subscribers', 1, 1, null, null);

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers');

		$this->assertSame(['obj-1'], $queued);
		$this->assertSame(1, $result->data['unsubscribed']);
		$this->assertStringContainsString('1 unsubscribed', $result->message);
	}

	public function testFailsWhenEveryRecipientUnsubscribed(): void
	{
		$this->mailerFetcher->method('fetchMailer')->willReturn($this->createMailerData());
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([['id' => 'obj-1', 'unsubscribed' => true]]);
		$this->unsubscribe->method('isUnsubscribed')->willReturn(true);
		$this->jobQueuer->expects($this->never())->method('queueEmail');

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers');

		$this->assertFalse($result->success);
		$this->assertStringContainsString('unsubscribed', $result->message);
	}

	public function testATestSendIgnoresUnsubscribes(): void
	{
		$this->mailerFetcher->method('fetchMailer')->willReturn($this->createMailerData());
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([['id' => 'obj-1', 'unsubscribed' => true]]);
		$this->unsubscribe->expects($this->never())->method('isUnsubscribed');
		$this->jobQueuer->expects($this->once())->method('queueEmail')->willReturn($this->createStub(JobData::class));

		$this->assertTrue($this->service->queueBulkSend('test-mailer', 'subscribers', '', '', null, 'me@example.com')->success);
	}

	public function testOverrideSendsIgnorePriorDeliveries(): void
	{
		$this->mailerFetcher->method('fetchMailer')->willReturn($this->createMailerData());
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([['id' => 'obj-1']]);
		$this->bulkMailerRepository->expects($this->never())->method('fetchDeliveredObjectIds');
		$this->jobQueuer->expects($this->once())->method('queueEmail')->willReturn($this->createStub(JobData::class));

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers', '', '', null, 'me@example.com');

		$this->assertTrue($result->success);
	}

	public function testUsesObjectIdsInsteadOfFiltersWhenProvided(): void
	{
		$mailer = $this->createMailerData(bulkInclude: 'status:active');
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);

		// IndexFilter should NOT be called when objectIds are provided
		$this->indexFilter->expects($this->never())->method('fetchFilteredIndex');

		$jobData = $this->createStub(JobData::class);
		$this->jobQueuer->expects($this->exactly(2))
			->method('queueEmail')
			->willReturn($jobData);

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers', '', '', null, null, ['obj-1', 'obj-2']);

		$this->assertTrue($result->success);
		$this->assertSame(2, $result->data['count']);
	}

	public function testObjectIdsPassedAsJobData(): void
	{
		$mailer = $this->createMailerData();
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);

		$capturedIds = [];
		$jobData     = $this->createStub(JobData::class);
		$this->jobQueuer->method('queueEmail')
			->willReturnCallback(function (array $data) use (&$capturedIds, $jobData): JobData {
				$capturedIds[] = $data['objectId'];

				return $jobData;
			});

		$this->service->queueBulkSend('test-mailer', 'subscribers', '', '', null, null, ['abc', 'def']);

		$this->assertSame(['abc', 'def'], $capturedIds);
	}

	public function testEmptyObjectIdsArrayFallsBackToFilters(): void
	{
		$mailer = $this->createMailerData();
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);

		$this->indexFilter->expects($this->once())
			->method('fetchFilteredIndex')
			->willReturn([['id' => 'obj-1']]);

		$jobData = $this->createStub(JobData::class);
		$this->jobQueuer->method('queueEmail')->willReturn($jobData);

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers', '', '', null, null, []);

		$this->assertTrue($result->success);
		$this->assertSame(1, $result->data['count']);
	}

	public function testNullObjectIdsFallsBackToFilters(): void
	{
		$mailer = $this->createMailerData();
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);

		$this->indexFilter->expects($this->once())
			->method('fetchFilteredIndex')
			->willReturn([['id' => 'obj-1']]);

		$jobData = $this->createStub(JobData::class);
		$this->jobQueuer->method('queueEmail')->willReturn($jobData);

		$result = $this->service->queueBulkSend('test-mailer', 'subscribers');

		$this->assertTrue($result->success);
	}

	public function testEmptyOverrideToIsNormalisedToNull(): void
	{
		$mailer = $this->createMailerData();
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);
		$this->indexFilter->method('fetchFilteredIndex')->willReturn([['id' => 'obj-1']]);

		$jobData = $this->createStub(JobData::class);
		$this->jobQueuer->expects($this->once())
			->method('queueEmail')
			->with(
				$this->callback(fn (array $data): bool => $data['overrideTo'] === null),
				$this->anything()
			)
			->willReturn($jobData);

		$this->service->queueBulkSend('test-mailer', 'subscribers', '', '', null, '');
	}

	// ── previewEmail tests ──

	public function testPreviewReturnsErrorWhenMailerNotFound(): void
	{
		$this->mailerFetcher->method('fetchMailer')
			->willThrowException(new \Exception('Not found'));

		$result = $this->service->previewEmail('nonexistent', 'obj-1', 'subscribers');

		$this->assertFalse($result->success);
		$this->assertStringContainsString('not found', $result->message);
	}

	public function testPreviewReturnsRenderedHtml(): void
	{
		$mailer = $this->createMailerData(
			to: '{{ data.email }}',
			subject: 'Hello {{ data.name }}',
			bodyHtml: '<p>Welcome {{ data.name }}</p>',
		);
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);

		$objectData = new ObjectData('obj-1', [
			'name'  => 'John',
			'email' => 'john@example.com',
		]);
		$this->objectFetcher->expects($this->atLeastOnce())->method('fetchObject')
			->with('subscribers', 'obj-1')
			->willReturn($objectData);

		$this->twigEngine->method('renderString')
			->willReturnCallback(fn (string $template): string => match (true) {
				str_contains($template, '{{ data.email }}') => 'john@example.com',
				str_contains($template, '{{ data.name }}')  => str_replace('{{ data.name }}', 'John', $template),
				default                                     => $template,
			});

		$result = $this->service->previewEmail('test-mailer', 'obj-1', 'subscribers');

		$this->assertTrue($result->success);
		$this->assertArrayHasKey('html', $result->data);
		$this->assertArrayHasKey('subject', $result->data);
		$this->assertArrayHasKey('to', $result->data);
		$this->assertSame('john@example.com', $result->data['to']);
	}

	public function testPreviewReturnsErrorOnObjectFetchFailure(): void
	{
		$mailer = $this->createMailerData();
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);

		$this->objectFetcher->method('fetchObject')
			->willThrowException(new \Exception('Object not found'));

		$result = $this->service->previewEmail('test-mailer', 'obj-1', 'subscribers');

		$this->assertFalse($result->success);
		$this->assertStringContainsString('Preview error', $result->message);
	}

	public function testPreviewPassesObjectPropertiesAsTwigData(): void
	{
		$mailer = $this->createMailerData();
		$this->mailerFetcher->method('fetchMailer')->willReturn($mailer);

		$objectData = new ObjectData('obj-1', [
			'name'  => 'Jane',
			'email' => 'jane@example.com',
		]);
		$this->objectFetcher->method('fetchObject')->willReturn($objectData);

		$this->twigEngine->expects($this->atLeastOnce())
			->method('renderString')
			->with(
				$this->anything(),
				$this->callback(fn (array $twigData): bool => isset($twigData['data'])
					&& $twigData['data']['name'] === 'Jane'
					&& $twigData['data']['email'] === 'jane@example.com')
			)
			->willReturnArgument(0);

		$this->service->previewEmail('test-mailer', 'obj-1', 'subscribers');
	}

	// ── Helper ──

	private function createMailerData(
		bool $active = true,
		string $to = 'user@example.com',
		string $subject = 'Test Subject',
		string $bodyHtml = '<p>Test</p>',
		string $bulkCollection = 'subscribers',
		string $bulkInclude = '',
		string $bulkExclude = '',
	): MailerData {
		return new MailerData(
			id: 'test-mailer',
			active: $active,
			name: 'Test Bulk Mailer',
			description: 'Test description',
			from: 'noreply@example.com',
			fromName: 'System',
			to: $to,
			toName: 'User',
			replyTo: '',
			cc: '',
			bcc: '',
			subject: $subject,
			bodyHtml: $bodyHtml,
			bodyText: 'Test',
			bulkCollection: $bulkCollection,
			bulkInclude: $bulkInclude,
			bulkExclude: $bulkExclude,
		);
	}
}
