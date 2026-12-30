<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JobQueue\Service;

use TotalCMS\Domain\JobQueue\Data\JobData;
use TotalCMS\Domain\JobQueue\Repository\JobRepository;

/**
 * Puts failed jobs back in the queue by hand, for `tcms jobs:retry`.
 *
 * The runner retries a failed job by itself until it has had
 * JobRunner::MAX_RETRY_ATTEMPTS tries, then leaves it failed. This is the
 * way back for those, once the cause is fixed: a mail server that was down,
 * a wrong SMTP password.
 */
final readonly class FailedJobRequeuer
{
	public function __construct(private JobRepository $jobs)
	{
	}

	/**
	 * The failed jobs, newest first: all of them, those of one type, or the
	 * one with this id.
	 *
	 * @return list<array<string,string|int>>
	 */
	public function failed(string $type = '', string $id = ''): array
	{
		return array_map(static fn (JobData $job): array => $job->toArray(), $this->matching($type, $id));
	}

	/**
	 * Put them back with their attempts at zero, so each gets its full
	 * number of tries again.
	 *
	 * @return list<array<string,string|int>> the jobs as they were while failed
	 */
	public function requeue(string $type = '', string $id = ''): array
	{
		$requeued = [];
		foreach ($this->matching($type, $id) as $job) {
			$requeued[]    = $job->toArray();
			$job->attempts = 0;
			$this->jobs->resetJobStatus($job);
		}

		return $requeued;
	}

	/** @return list<JobData> */
	private function matching(string $type, string $id): array
	{
		return array_values(array_filter(
			$this->jobs->fetchFailedJobs(),
			static fn (JobData $job): bool => ($type === '' || $job->type === $type) && ($id === '' || (string)$job->id === $id),
		));
	}
}
