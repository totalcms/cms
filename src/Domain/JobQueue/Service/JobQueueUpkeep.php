<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JobQueue\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Backup\Service\FileBackupStore;
use TotalCMS\Domain\ImageWorks\Cache\Service\ImageCacheService;
use TotalCMS\Domain\JobQueue\Repository\JobRepository;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

/**
 * The cleanup every run of the job processor does, whether or not there are
 * jobs. Apart from JobRunner because that one loads every importer, exporter
 * and mailer, and cron runs this every minute, mostly on an empty queue.
 */
readonly class JobQueueUpkeep
{
	private LoggerInterface $logger;

	public function __construct(
		private JobRepository $jobs,
		private FileBackupStore $fileBackups,
		private FileLock $locks,
		private ImageCacheService $imageCache,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::JobRunner);
	}

	/**
	 * Prune old failed jobs, and once a day vacuum the queue, clear expired
	 * file history, remove lock files nobody holds and, where the site asks
	 * for it, clear the image renders nobody requests any more.
	 *
	 * @return array{pruned: int, vacuumed: bool}
	 */
	public function run(int $daysOld = 30): array
	{
		$result = $this->jobs->maintenance($daysOld);

		// The file history's age rule: kept files and trash past their age, for
		// every object. It throttles itself to once a day and never throws.
		$swept = $this->fileBackups->sweep();

		// Lock files nobody holds: one is made per order, cart and upload.
		// Also once a day, and it never throws either.
		$locks = $this->locks->sweep();

		// Image renders unused for `imageworks.cacheUnusedDays` days: nothing
		// when that is 0. Once a day too, and it never throws.
		$renders = $this->imageCache->sweep();

		$this->logger->info('Job queue maintenance completed', [
			'pruned_jobs'           => $result['pruned'],
			'days_old'              => $daysOld,
			'vacuumed'              => $result['vacuumed'],
			'kept_files_swept'      => $swept,
			'lock_files_swept'      => $locks,
			'image_renders_cleared' => $renders,
		]);

		return $result;
	}
}
