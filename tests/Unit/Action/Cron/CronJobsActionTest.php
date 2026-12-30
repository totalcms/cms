<?php

declare(strict_types=1);

use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use TotalCMS\Action\Cron\CronJobsAction;
use TotalCMS\Domain\JobQueue\Service\JobQueueDrainer;
use TotalCMS\Domain\JobQueue\Service\JobRunner;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Renderer\JsonRenderer;

// The cron URL is the whole job runner of a site without shell cron. A step
// `tcms jobs:process` takes and this leaves out is work such a site never
// gets done: before it retried failed jobs, one refused SMTP connection lost
// the mail for good.

beforeEach(function (): void {
	$this->datadir = tcmsTestTempDir('tcms-cron-jobs');
});

test('a run puts failed jobs back in the queue before it drains it', function (): void {
	$steps  = [];
	$runner = $this->createStub(JobRunner::class);
	$runner->method('resetStuckJobs')->willReturn(0);
	$runner->method('maintenance')->willReturn(['pruned' => 0, 'vacuumed' => false]);
	$runner->method('retryFailedJobsWithStats')->willReturnCallback(function () use (&$steps): array {
		$steps[] = 'retry';

		return ['total_failed' => 3, 'retried' => 2, 'skipped' => 1];
	});
	$runner->method('hasPendingJobs')->willReturnCallback(function () use (&$steps): bool {
		$steps[] = 'drain';

		return false;
	});

	$action   = new CronJobsAction(new JsonRenderer(), new JobQueueDrainer($runner), $runner, new FileLock($this->datadir));
	$response = $action((new ServerRequestFactory())->createServerRequest('GET', '/cron/jobs'), (new ResponseFactory())->createResponse());
	$body     = json_decode((string)$response->getBody(), true);

	expect($response->getStatusCode())->toBe(200)
		->and($body['retried'])->toBe(2)
		->and($steps[0])->toBe('retry')
		->and($steps)->toContain('drain');
});
