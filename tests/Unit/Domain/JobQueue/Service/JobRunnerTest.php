<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TotalCMS\Domain\Backup\Service\FileBackupStore;
use TotalCMS\Domain\DataView\Service\DataViewBuilder;
use TotalCMS\Domain\Factory\Service\FactoryImporter;
use TotalCMS\Domain\ImageWorks\Cache\Service\ImageCacheService;
use TotalCMS\Domain\Index\Data\IndexData;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\JobQueue\Data\JobData;
use TotalCMS\Domain\JobQueue\Repository\JobRepository;
use TotalCMS\Domain\JobQueue\Service\JobQueueUpkeep;
use TotalCMS\Domain\JobQueue\Service\JobRunner;
use TotalCMS\Domain\Mailer\Job\BulkEmailJob;
use TotalCMS\Domain\Mailer\Repository\BulkMailerRepository;
use TotalCMS\Domain\Object\Service\ObjectExporter;
use TotalCMS\Domain\Object\Service\ObjectImporter;
use TotalCMS\Domain\Search\Job\ReindexJob;
use TotalCMS\Domain\Seo\IndexNow\IndexNowJob;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Domain\WebhookSubscription\Service\WebhookDeliveryJob;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

// JobRunner is where imports, index rebuilds, exports, data-view updates, bulk
// email and search reindexing all actually execute — usually from cron, with
// nobody watching. The behaviour that matters is the lifecycle around a job
// rather than any single handler: a job that succeeds must be removed, one
// that throws must be recorded as failed rather than silently dropped or left
// in progress forever, and a rate-limited email must go back on the queue
// instead of burning a retry.

function jobRunnerJob(string $type, string $collection = 'blog', string $payload = '{}', int $attempts = 0): JobData
{
	$job              = new JobData();
	$job->id          = 'job-1';
	$job->type        = $type;
	$job->payload     = $payload;
	$job->status      = JobData::STATUS_PENDING;
	$job->collection  = $collection;
	$job->attempts    = $attempts;
	$job->createdAt   = '2026-01-01T00:00:00+00:00';
	$job->updatedAt   = '2026-01-01T00:00:00+00:00';
	$job->lastError   = '';
	$job->scheduledAt = '2026-01-01T00:00:00+00:00';

	return $job;
}

/** @return array<string,mixed> */
function jobRunnerMocks(): array
{
	return [
		'jobRepository'        => test()->createMock(JobRepository::class),
		'objectImporter'       => test()->createMock(ObjectImporter::class),
		'objectExporter'       => test()->createMock(ObjectExporter::class),
		'indexBuilder'         => test()->createMock(IndexBuilder::class),
		'factoryImporter'      => test()->createMock(FactoryImporter::class),
		'viewBuilder'          => test()->createMock(DataViewBuilder::class),
		'bulkEmailJob'         => test()->createMock(BulkEmailJob::class),
		'bulkMailerRepository' => test()->createMock(BulkMailerRepository::class),
		'searchReindexJob'     => test()->createMock(ReindexJob::class),
		'indexNowJob'          => test()->createMock(IndexNowJob::class),
		'webhookJob'           => test()->createMock(WebhookDeliveryJob::class),
	];
}

/**
 * @param array<string,mixed> $m
 * @param array<string,mixed> $smtp rate-limit config; empty disables the check
 */
function jobRunnerFrom(array $m, array $smtp = []): JobRunner
{
	$config        = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->smtp  = $smtp;
	$loggerFactory = test()->createStub(LoggerFactory::class);
	$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

	return new JobRunner(
		$m['jobRepository'],
		$m['objectImporter'],
		$m['objectExporter'],
		$m['indexBuilder'],
		$m['factoryImporter'],
		$m['viewBuilder'],
		$m['bulkEmailJob'],
		$m['bulkMailerRepository'],
		$m['searchReindexJob'],
		$m['indexNowJob'],
		$m['webhookJob'],
		$config,
		systemActors(),
		new JobQueueUpkeep(
			$m['jobRepository'],
			$m['fileBackups'] ?? test()->createStub(FileBackupStore::class),
			new FileLock($m['datadir'] ?? sys_get_temp_dir() . '/tcms-jobrunner-locks'),
			test()->createStub(ImageCacheService::class),
			$loggerFactory,
		),
		$loggerFactory,
	);
}

describe('JobRunner::maintenance', function (): void {
	it('also clears kept files and trash past their age, so a site that uploads nothing still empties them', function (): void {
		$m = jobRunnerMocks();
		$m['jobRepository']->method('maintenance')->willReturn(['pruned' => 0, 'vacuumed' => false]);
		$m['fileBackups'] = test()->createMock(FileBackupStore::class);
		$m['fileBackups']->expects(test()->once())->method('sweep')->willReturn(3);

		expect(jobRunnerFrom($m)->maintenance())->toBe(['pruned' => 0, 'vacuumed' => false]);
	});
});

describe('JobRunner::processNextJobWithDetails lifecycle', function (): void {
	it('deletes a job that ran cleanly', function (): void {
		$job = jobRunnerJob(JobData::TYPE_REBUILD);
		$m   = jobRunnerMocks();
		$m['indexBuilder']->method('buildIndexQueuedAt')->willReturn(true);
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);
		$m['jobRepository']->expects(test()->once())->method('delete')->with($job);
		$m['jobRepository']->expects(test()->never())->method('markFailed');

		jobRunnerFrom($m)->processNextJobWithDetails();
	});

	it('records a throwing job as failed and does not delete it', function (): void {
		// The job has to survive so it can be retried; deleting it here would
		// lose the work silently.
		$job = jobRunnerJob(JobData::TYPE_REBUILD);
		$m   = jobRunnerMocks();
		$m['indexBuilder']->method('buildIndexQueuedAt')->willThrowException(new RuntimeException('index blew up'));
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);
		$m['jobRepository']->expects(test()->once())->method('markFailed')->with($job, 'index blew up');
		$m['jobRepository']->expects(test()->never())->method('delete');

		jobRunnerFrom($m)->processNextJobWithDetails();
	});

	it('swallows the handler exception rather than aborting the queue', function (): void {
		// JobQueueDrainer loops over this; letting the throwable escape
		// would stop every remaining job behind one bad one.
		$job = jobRunnerJob(JobData::TYPE_REBUILD);
		$m   = jobRunnerMocks();
		$m['indexBuilder']->method('buildIndexQueuedAt')->willThrowException(new RuntimeException('boom'));
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);

		jobRunnerFrom($m)->processNextJobWithDetails();

		expect(true)->toBeTrue();
	});

	it('puts a rate-limited email job back to pending instead of failing it', function (): void {
		// A rate limit is not the job's fault — it must not consume a retry.
		$job = jobRunnerJob(JobData::TYPE_EMAIL);
		$m   = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);
		// One send allowed per hour, one already sent.
		$m['bulkMailerRepository']->method('countSentSince')->willReturn(1);
		$m['jobRepository']->expects(test()->once())->method('resetJobStatus')->with($job);
		$m['jobRepository']->expects(test()->never())->method('markFailed');
		$m['jobRepository']->expects(test()->never())->method('delete');

		$result = jobRunnerFrom($m, ['maxPerHour' => 1])->processNextJobWithDetails();

		// Reported as deferred, not failed, so the drainer stops the run and the
		// job (and everything queued behind it) waits for the next tick.
		expect($result)->not->toBeNull()
			->and($result['success'])->toBeFalse()
			->and($result['deferred'] ?? false)->toBeTrue();
	});

	it('hands back the attempt a rate-limited job was charged', function (): void {
		// fetchNextJob() has already counted this run as an attempt. Without
		// handing it back, a job deferred three times would get no retries
		// left for a real failure later.
		$job = jobRunnerJob(JobData::TYPE_EMAIL, attempts: 2);
		$m   = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);
		$m['bulkMailerRepository']->method('countSentSince')->willReturn(1);
		$m['jobRepository']->expects(test()->once())->method('resetJobStatus')
			->with(test()->callback(fn (JobData $j): bool => $j->attempts === 1));

		jobRunnerFrom($m, ['maxPerHour' => 1])->processNextJobWithDetails();
	});

	it('measures the send-limit window in UTC, like the send log', function (): void {
		// sentAt is SQLite CURRENT_TIMESTAMP (UTC); a window in the site's
		// timezone would count the wrong hour.
		$tz = date_default_timezone_get();
		date_default_timezone_set('America/Los_Angeles');

		try {
			$job = jobRunnerJob(JobData::TYPE_EMAIL);
			$m   = jobRunnerMocks();
			$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
			$m['jobRepository']->method('fetchNextJob')->willReturn($job);
			$since = null;
			$m['bulkMailerRepository']->method('countSentSince')
				->willReturnCallback(function (string $s) use (&$since): int {
					$since = $s;

					return 1;
				});

			jobRunnerFrom($m, ['maxPerHour' => 1])->processNextJobWithDetails();

			$expected = gmdate('Y-m-d H:i:s', time() - 3600);
			expect(abs(strtotime($since . ' UTC') - strtotime($expected . ' UTC')))->toBeLessThan(5);
		} finally {
			date_default_timezone_set($tz);
		}
	});

	it('does not mark an ordinary failure as deferred', function (): void {
		$job = jobRunnerJob(JobData::TYPE_REBUILD);
		$m   = jobRunnerMocks();
		$m['indexBuilder']->method('buildIndexQueuedAt')->willThrowException(new RuntimeException('boom'));
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);

		$result = jobRunnerFrom($m)->processNextJobWithDetails();

		expect($result['success'])->toBeFalse()
			->and($result['deferred'] ?? false)->toBeFalse();
	});
});

describe('JobRunner job dispatch', function (): void {
	it('routes an import job to the object importer', function (): void {
		$job = jobRunnerJob(JobData::TYPE_IMPORT, payload: '{"id":"post-1"}');
		$m   = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);
		$m['objectImporter']->expects(test()->once())->method('importObject')
			->with('blog', ['id' => 'post-1']);

		jobRunnerFrom($m)->processNextJobWithDetails();
	});

	it('routes a rebuild job to the index builder', function (): void {
		$job = jobRunnerJob(JobData::TYPE_REBUILD);
		$m   = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);
		$m['indexBuilder']->expects(test()->once())->method('buildIndexQueuedAt')
			->with('blog', 1767225600)->willReturn(true);

		jobRunnerFrom($m)->processNextJobWithDetails();
	});

	it('reads the queue\'s timestamp as UTC', function (): void {
		// The queue stores SQLite's CURRENT_TIMESTAMP: no zone, always UTC.
		// Read in the server's zone it would be hours off, and a rebuild
		// could skip a build that began before it was queued.
		$job            = jobRunnerJob(JobData::TYPE_REBUILD);
		$job->createdAt = '2026-11-29 21:59:06';
		$m              = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);
		$m['indexBuilder']->expects(test()->once())->method('buildIndexQueuedAt')
			->with('blog', 1795989546)->willReturn(false);

		jobRunnerFrom($m)->processNextJobWithDetails();
	});

	it('builds without the skip check when the queue time cannot be read', function (string $createdAt): void {
		// Skipping on a time it cannot read could leave changed files out of
		// the table, so the job builds as it always did.
		$job            = jobRunnerJob(JobData::TYPE_REBUILD);
		$job->createdAt = $createdAt;
		$m              = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);
		$m['indexBuilder']->expects(test()->never())->method('buildIndexQueuedAt');
		$m['indexBuilder']->expects(test()->once())->method('buildIndex')
			->with('blog')->willReturn(new IndexData([]));

		jobRunnerFrom($m)->processNextJobWithDetails();
	})->with(['', 'not a date']);

	it('routes a search reindex job to the reindex job', function (): void {
		$job = jobRunnerJob(JobData::TYPE_SEARCH_REINDEX);
		$m   = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);
		$m['searchReindexJob']->expects(test()->once())->method('run')->with($job);

		jobRunnerFrom($m)->processNextJobWithDetails();
	});

	it('discards a job of unknown type instead of retrying it forever', function (): void {
		// Documents current behaviour: an unrecognised type logs an error, but
		// processJob() does not throw, so processNextJob() deletes the job. That
		// is deliberate — an unknown type will never become known on a retry.
		$job = jobRunnerJob('not-a-real-type');
		$m   = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);
		$m['jobRepository']->expects(test()->once())->method('delete')->with($job);
		$m['objectImporter']->expects(test()->never())->method('importObject');

		jobRunnerFrom($m)->processNextJobWithDetails();
	});

	it('skips an import whose payload is not valid JSON, without failing the job', function (): void {
		$job = jobRunnerJob(JobData::TYPE_IMPORT, payload: '{not json');
		$m   = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);
		$m['objectImporter']->expects(test()->never())->method('importObject');
		$m['jobRepository']->expects(test()->once())->method('delete');

		jobRunnerFrom($m)->processNextJobWithDetails();
	});
});

describe('JobRunner::retryFailedJobsWithStats', function (): void {
	it('resets a failed job that still has retries left', function (): void {
		$job = jobRunnerJob(JobData::TYPE_REBUILD, attempts: 1);
		$m   = jobRunnerMocks();
		$m['jobRepository']->method('fetchFailedJobs')->willReturn([$job]);
		$m['jobRepository']->expects(test()->once())->method('resetJobStatus')->with($job);

		jobRunnerFrom($m)->retryFailedJobsWithStats();
	});

	it('leaves a job alone once it has hit the retry ceiling', function (): void {
		// Three attempts is the cap; retrying past it would loop forever.
		$job = jobRunnerJob(JobData::TYPE_REBUILD, attempts: 3);
		$m   = jobRunnerMocks();
		$m['jobRepository']->method('fetchFailedJobs')->willReturn([$job]);
		$m['jobRepository']->expects(test()->never())->method('resetJobStatus');

		jobRunnerFrom($m)->retryFailedJobsWithStats();
	});

	it('retries the eligible jobs and skips the exhausted ones in one pass', function (): void {
		$ok       = jobRunnerJob(JobData::TYPE_REBUILD, attempts: 2);
		$ok->id   = 'retry-me';
		$done     = jobRunnerJob(JobData::TYPE_REBUILD, attempts: 5);
		$done->id = 'give-up';

		$m = jobRunnerMocks();
		$m['jobRepository']->method('fetchFailedJobs')->willReturn([$ok, $done]);
		$m['jobRepository']->expects(test()->once())->method('resetJobStatus')->with($ok);

		jobRunnerFrom($m)->retryFailedJobsWithStats();
	});

	it('does nothing when there is nothing failed', function (): void {
		$m = jobRunnerMocks();
		$m['jobRepository']->method('fetchFailedJobs')->willReturn([]);
		$m['jobRepository']->expects(test()->never())->method('resetJobStatus');

		jobRunnerFrom($m)->retryFailedJobsWithStats();
	});
});

describe('JobRunner queue helpers', function (): void {
	it('reports whether work is waiting', function (): void {
		$m = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);

		expect(jobRunnerFrom($m)->hasPendingJobs())->toBeTrue();
	});
});

describe('JobRunner::processNextJobWithDetails', function (): void {
	it('returns null when there is nothing to do', function (): void {
		// The CLI distinguishes "queue empty" from "job ran", so null here is
		// what stops it reporting phantom work.
		$m = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(false);
		$m['jobRepository']->expects(test()->never())->method('fetchNextJob');

		expect(jobRunnerFrom($m)->processNextJobWithDetails())->toBeNull();
	});

	it('reports the job it completed', function (): void {
		$m = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn(jobRunnerJob(JobData::TYPE_REBUILD));
		$m['indexBuilder']->method('buildIndexQueuedAt')->willReturn(true);
		$m['jobRepository']->expects(test()->once())->method('delete');

		$result = jobRunnerFrom($m)->processNextJobWithDetails();

		expect($result['success'])->toBeTrue()
			->and($result['job']['type'])->toBe(JobData::TYPE_REBUILD)
			->and($result)->not->toHaveKey('error');
	});

	it('reports the failure reason instead of throwing', function (): void {
		// The caller is a CLI command that has to keep going and print
		// something useful, so the error comes back in the payload.
		$m = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn(jobRunnerJob(JobData::TYPE_REBUILD));
		$m['indexBuilder']->method('buildIndexQueuedAt')->willThrowException(new RuntimeException('disk full'));
		$m['jobRepository']->expects(test()->once())->method('markFailed');
		$m['jobRepository']->expects(test()->never())->method('delete');

		$result = jobRunnerFrom($m)->processNextJobWithDetails();

		expect($result['success'])->toBeFalse()
			->and($result['error'])->toBe('disk full');
	});
});

describe('JobRunner::retryFailedJobsWithStats', function (): void {
	it('retries jobs that have attempts left and skips the exhausted ones', function (): void {
		// Without the cap a permanently broken job is retried on every cron
		// run forever, and its error drowns the log.
		$m = jobRunnerMocks();
		$m['jobRepository']->method('fetchFailedJobs')->willReturn([
			jobRunnerJob(JobData::TYPE_IMPORT, 'blog', '{}', 0),
			jobRunnerJob(JobData::TYPE_IMPORT, 'blog', '{}', 2),
			jobRunnerJob(JobData::TYPE_IMPORT, 'blog', '{}', 3),
			jobRunnerJob(JobData::TYPE_IMPORT, 'blog', '{}', 9),
		]);
		$m['jobRepository']->expects(test()->exactly(2))->method('resetJobStatus');

		$stats = jobRunnerFrom($m)->retryFailedJobsWithStats();

		expect($stats)->toBe(['total_failed' => 4, 'retried' => 2, 'skipped' => 2]);
	});

	it('reports zeros on an empty failure list', function (): void {
		$m = jobRunnerMocks();
		$m['jobRepository']->method('fetchFailedJobs')->willReturn([]);

		expect(jobRunnerFrom($m)->retryFailedJobsWithStats())
			->toBe(['total_failed' => 0, 'retried' => 0, 'skipped' => 0]);
	});
});

describe('JobRunner reporting', function (): void {
	it('passes the queue breakdown through untouched', function (): void {
		$m = jobRunnerMocks();
		$m['jobRepository']->method('queueByStatus')->willReturn(['pending' => 3, 'failed' => 1]);
		$m['jobRepository']->method('queueByType')->willReturn(['import' => 4]);

		$runner = jobRunnerFrom($m);

		expect($runner->getQueueStatus())->toBe(['pending' => 3, 'failed' => 1])
			->and($runner->getQueueByType())->toBe(['import' => 4]);
	});

	it('reports how many crashed jobs it returned to the queue', function (): void {
		// A worker killed mid-job leaves it in-progress forever; this is the
		// only thing that frees it.
		$m = jobRunnerMocks();
		$m['jobRepository']->method('resetInProgressJobs')->willReturn(2);

		expect(jobRunnerFrom($m)->resetStuckJobs())->toBe(2);
	});

	it('reports zero when nothing was stuck', function (): void {
		$m = jobRunnerMocks();
		$m['jobRepository']->method('resetInProgressJobs')->willReturn(0);

		expect(jobRunnerFrom($m)->resetStuckJobs())->toBe(0);
	});

	it('passes the maintenance window through and returns the outcome', function (): void {
		$m = jobRunnerMocks();
		$m['jobRepository']->expects(test()->once())->method('maintenance')->with(7)
			->willReturn(['pruned' => 12, 'vacuumed' => true]);

		expect(jobRunnerFrom($m)->maintenance(7))->toBe(['pruned' => 12, 'vacuumed' => true]);
	});

	it('defaults maintenance to a 30 day window', function (): void {
		$m = jobRunnerMocks();
		$m['jobRepository']->expects(test()->once())->method('maintenance')->with(30)
			->willReturn(['pruned' => 0, 'vacuumed' => true]);

		jobRunnerFrom($m)->maintenance();
	});
});

describe('JobRunner export job', function (): void {
	it('names the objects it could not read in the job log', function (): void {
		// An export job runs from cron with nobody watching, so a file that is
		// quietly short is the worst outcome available. The ids have to reach
		// the log or the operator never learns anything was dropped.
		$m = jobRunnerMocks();
		$m['objectExporter']->expects(test()->once())->method('exportAllObjectsForJson')
			->with('blog')
			->willReturn(['data' => [['id' => 'a']], 'errors' => ['broken-1', 'broken-2']]);
		// The non-reporting variant must not be the one the job reaches for.
		$m['objectExporter']->expects(test()->never())->method('exportAllObjects');

		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn(jobRunnerJob(JobData::TYPE_EXPORT, 'blog'));
		$m['jobRepository']->expects(test()->once())->method('delete');

		jobRunnerFrom($m)->processNextJobWithDetails();
	});

	it('writes the export file when the payload names a path', function (): void {
		$path = \tcmsTestTempDir('tcms-export') . '/out.json';
		mkdir(dirname($path), 0775, true);

		$m = jobRunnerMocks();
		$m['objectExporter']->method('exportAllObjectsForJson')
			->willReturn(['data' => [['id' => 'a']], 'errors' => []]);
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn(
			jobRunnerJob(JobData::TYPE_EXPORT, 'blog', json_encode(['export_path' => $path]))
		);

		jobRunnerFrom($m)->processNextJobWithDetails();

		expect(file_exists($path))->toBeTrue()
			->and(json_decode((string)file_get_contents($path), true))->toBe([['id' => 'a']]);

		unlink($path);
		rmdir(dirname($path));
	});

	it('fails the job when the export file cannot be written', function (): void {
		$m = jobRunnerMocks();
		$m['objectExporter']->method('exportAllObjectsForJson')
			->willReturn(['data' => [], 'errors' => []]);
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn(
			jobRunnerJob(JobData::TYPE_EXPORT, 'blog', json_encode(['export_path' => '/nonexistent-dir/out.json']))
		);
		$m['jobRepository']->expects(test()->once())->method('markFailed');
		$m['jobRepository']->expects(test()->never())->method('delete');

		// The production call is already suppressed with @, but PHPUnit installs
		// its own error handler that reports the warning anyway and marks the
		// test risky. Swallow it here so the assertion is about the failure
		// being turned into a job failure, not about the warning.
		set_error_handler(static fn (): bool => true);

		try {
			jobRunnerFrom($m)->processNextJobWithDetails();
		} finally {
			restore_error_handler();
		}
	});

	it('rejects a payload that is not valid JSON without exporting', function (): void {
		$m = jobRunnerMocks();
		$m['objectExporter']->expects(test()->never())->method('exportAllObjectsForJson');
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn(
			jobRunnerJob(JobData::TYPE_EXPORT, 'blog', '{not json')
		);

		jobRunnerFrom($m)->processNextJobWithDetails();

		expect(true)->toBeTrue();
	});
});

describe('JobRunner bulk email', function (): void {
	it('hands an email job to the bulk email job', function (): void {
		$job = jobRunnerJob(JobData::TYPE_EMAIL, payload: '{}');
		$m   = jobRunnerMocks();
		$m['jobRepository']->method('hasPendingJobs')->willReturn(true);
		$m['jobRepository']->method('fetchNextJob')->willReturn($job);
		$m['bulkEmailJob']->expects(test()->once())->method('run')->with($job);

		jobRunnerFrom($m)->processNextJobWithDetails();
	});
});

allowMocksWithoutExpectations();
