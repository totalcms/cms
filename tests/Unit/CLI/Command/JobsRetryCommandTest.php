<?php

declare(strict_types=1);

use DI\Container;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\CLI\Command\JobsRetryCommand;
use TotalCMS\Domain\JobQueue\Data\JobData;
use TotalCMS\Domain\JobQueue\Repository\JobRepository;
use TotalCMS\Domain\JobQueue\Service\FailedJobRequeuer;
use TotalCMS\Domain\JobQueue\Service\JobRunner;
use TotalCMS\TotalCMS;

use function Tests\Unit\CLI\Command\createTestConfig;

require_once __DIR__ . '/helpers.php';

// `jobs:process` and the cron URL retry a failed job until its third try and
// then leave it. This command is the way back for those, against a real
// queue file: what it must get right is which rows change and how.

beforeEach(function (): void {
	$this->repository = new JobRepository(createTestConfig(['datadir' => tcmsTestTempDir('tcms-jobs-retry')]));
	$this->repository->clearQueue();

	/** Queue a job and leave it failed after $attempts tries. */
	$this->failed = function (string $type, string $collection, int $attempts = JobRunner::MAX_RETRY_ATTEMPTS): JobData {
		$this->repository->queueJob($type, $collection, '{"n":"' . uniqid() . '"}');
		$job = $this->repository->fetchNextJob();
		for ($i = 1; $i < $attempts; $i++) {
			$this->repository->markFailed($job, 'earlier');
			$this->repository->resetJobStatus($job);
			$job = $this->repository->fetchNextJob();
		}

		return $this->repository->markFailed($job, 'Connection refused');
	};

	$container = $this->createStub(Container::class);
	$container->method('get')->willReturnMap([[FailedJobRequeuer::class, new FailedJobRequeuer($this->repository)]]);
	$totalcms = $this->createStub(TotalCMS::class);
	$totalcms->method('container')->willReturn($container);

	$this->run = function (array $input = []) use ($totalcms): CommandTester {
		$tester = new CommandTester(new JobsRetryCommand($totalcms));
		$tester->execute($input);

		return $tester;
	};
});

test('a failed job that used up its tries goes back in the queue with its tries at zero', function (): void {
	$job = ($this->failed)(JobData::TYPE_EMAIL, 'mailer');
	expect($job->attempts)->toBe(JobRunner::MAX_RETRY_ATTEMPTS)
		->and($this->repository->hasRunnableJobs(JobRunner::MAX_RETRY_ATTEMPTS))->toBeFalse();

	$tester = ($this->run)();
	$again  = $this->repository->fetchJobById((int)$job->id);

	expect($tester->getStatusCode())->toBe(0)
		->and($tester->getDisplay())->toContain("#{$job->id}  email  mailer  (3 tries)  Connection refused")
		->and($tester->getDisplay())->toContain('1 failed job put back in the queue')
		->and($again->status)->toBe(JobData::STATUS_PENDING)
		->and($again->attempts)->toBe(0)
		->and($again->lastError)->toBe('');
});

test('--dry-run lists the jobs the run would put back and changes none', function (): void {
	$job = ($this->failed)(JobData::TYPE_EMAIL, 'mailer');

	$dry  = ($this->run)(['--dry-run' => true, '--json' => true]);
	$plan = json_decode($dry->getDisplay(), true);
	expect($plan['requeued'])->toBe(0)
		->and(array_column($plan['jobs'], 'id'))->toEqual([$job->id])
		->and($this->repository->fetchJobById((int)$job->id)->status)->toBe(JobData::STATUS_FAILED);

	$real = json_decode(($this->run)(['--json' => true])->getDisplay(), true);
	expect($real['requeued'])->toBe(1)
		->and($real['jobs'])->toEqual($plan['jobs']);
});

test('--type and an id each narrow it, and pending jobs are never touched', function (): void {
	$email  = ($this->failed)(JobData::TYPE_EMAIL, 'mailer');
	$import = ($this->failed)(JobData::TYPE_IMPORT, 'blog');
	$second = ($this->failed)(JobData::TYPE_IMPORT, 'news');
	$this->repository->queueJob(JobData::TYPE_EMAIL, 'mailer', '{"waiting":true}');

	($this->run)(['--type' => 'email']);
	expect($this->repository->fetchJobById((int)$email->id)->status)->toBe(JobData::STATUS_PENDING)
		->and($this->repository->fetchJobById((int)$import->id)->status)->toBe(JobData::STATUS_FAILED);

	($this->run)(['id' => (string)$second->id]);
	expect($this->repository->fetchJobById((int)$second->id)->status)->toBe(JobData::STATUS_PENDING)
		->and($this->repository->fetchJobById((int)$import->id)->status)->toBe(JobData::STATUS_FAILED)
		->and($this->repository->queueByStatus()['Pending'])->toBe(3)
		->and($this->repository->queueByStatus()['Failed'])->toBe(1);
});

test('a type that does not exist and an id that is not failed are refused', function (): void {
	$wrongType = ($this->run)(['--type' => 'emails']);
	$wrongId   = ($this->run)(['id' => '99999']);

	expect($wrongType->getStatusCode())->toBe(1)
		->and($wrongType->getDisplay())->toContain('Not a job type: emails')
		->and($wrongId->getStatusCode())->toBe(1)
		->and($wrongId->getDisplay())->toContain('No failed job has the id 99999.');
});

test('with nothing failed it says so', function (): void {
	expect(($this->run)()->getDisplay())->toContain('No failed jobs.');
});
