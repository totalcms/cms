<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Domain\JobQueue\Repository\JobRepository;
use TotalCMS\Domain\JobQueue\Service\JobQueueDrainer;
use TotalCMS\Domain\JobQueue\Service\JobQueueUpkeep;
use TotalCMS\Domain\JobQueue\Service\JobRunner;
use TotalCMS\Infrastructure\Filesystem\PathUtils;
use TotalCMS\Support\ProcessLock;
use TotalCMS\TotalCMS;

/**
 * Process the job queue.
 *
 * Migrated from resources/bin/processJobs.php.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
class JobsProcessCommand extends BaseCommand
{
	/**
	 * How long a failed job is kept before being pruned automatically.
	 *
	 * A failed job is diagnostic output rather than data — long enough to be
	 * noticed and investigated, short enough that the queue does not become a
	 * permanent error log.
	 */
	private const FAILED_JOB_RETENTION_DAYS = 15;

	/**
	 * @param bool $idle the queue had nothing ready to run, so the extensions
	 *                   were not loaded: do the upkeep and run no jobs. One that
	 *                   arrived since may need an extension, and waits for the
	 *                   next run.
	 */
	public function __construct(TotalCMS $totalcms, private readonly bool $idle = false)
	{
		parent::__construct($totalcms);
	}

	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('jobs:process')
			->setDescription('Process pending job queue')
			->addOption('memory', 'm', InputOption::VALUE_REQUIRED, 'Memory limit', '512M')
			->addOption('max-seconds', null, InputOption::VALUE_REQUIRED, 'Stop starting new jobs after this many seconds. Leftovers stay queued for the next run.');
	}

	/**
	 * @SuppressWarnings("PHPMD.Superglobals")
	 * @SuppressWarnings("PHPMD.ExitExpression")
	 */
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		// Memory limit
		$memory = $input->getOption('memory');
		if (is_string($memory)) {
			ini_set('memory_limit', $memory);
		}

		$lock = ProcessLock::open(PathUtils::absolutePath($this->totalcms->config->systemDir(), '.processJobs.lock'));
		if (!$lock instanceof ProcessLock) {
			return $this->outputError($input, $output, 'Unable to open lock file.');
		}
		if (!$lock->acquire()) {
			return $this->outputError($input, $output, 'Job processor is already running.');
		}
		$lock->stampPid();
		$lock->releaseOnShutdown();

		$verbose = $output->isVerbose();
		$isJson  = $this->isJson($input);

		$startTime = microtime(true);
		$container = $this->totalcms->container();

		// Building the runner loads every importer, exporter and mailer, so an
		// idle run does without it.
		$jobRunner = $this->idle ? null : $this->totalcms->jobRunner();

		// Reset stuck jobs
		$stuckCount = $jobRunner?->resetStuckJobs() ?? 0;

		// Maintenance runs before the queue is inspected, and so before the
		// empty-queue early returns below — a queue holding nothing but old
		// failures is exactly the case that needs pruning, and it used to exit
		// before ever reaching it. Reporting the status afterwards also means
		// the counts describe what is actually left.
		$maintenance = $jobRunner?->maintenance(self::FAILED_JOB_RETENTION_DAYS)
			?? $container->get(JobQueueUpkeep::class)->run(self::FAILED_JOB_RETENTION_DAYS);

		// Initial queue status
		$initialStatus = $jobRunner?->getQueueStatus() ?? $container->get(JobRepository::class)->queueByStatus();
		$initialByType = $jobRunner?->getQueueByType() ?? $container->get(JobRepository::class)->queueByType();
		$nothingToRun  = !$jobRunner instanceof JobRunner || $initialStatus['Total'] === 0;

		if (!$isJson) {
			$this->printSeparator($output);
			$output->writeln('Total CMS Job Processor');
			$this->printSeparator($output);

			if ($verbose) {
				$output->writeln('Memory limit: ' . ini_get('memory_limit'));
			}

			if ($stuckCount > 0) {
				$output->writeln('');
				$output->writeln("Recovered {$stuckCount} stuck job(s) from previous crash.");
			}

			if ($maintenance['pruned'] > 0) {
				$output->writeln('');
				$output->writeln(sprintf(
					'Pruned %d failed job(s) older than %d days.',
					$maintenance['pruned'],
					self::FAILED_JOB_RETENTION_DAYS
				));
			}

			// `vacuumed` now reports whether one actually ran — it is throttled to
			// once a day — so this line must not claim work that was skipped.
			if ($verbose && $maintenance['vacuumed']) {
				$output->writeln('Jobqueue vacuumed to reclaim disk space.');
			}

			$output->writeln('');
			$output->writeln('Initial Queue Status:');
			$this->printTableRow($output, $initialStatus);

			if ($verbose && array_sum($initialByType) > 0) {
				$output->writeln('');
				$output->writeln('Jobs by Type:');
				$this->printTableRow($output, $initialByType);
			}

			if ($nothingToRun) {
				$output->writeln('');
				$output->writeln($initialStatus['Total'] === 0 ? 'No jobs in queue.' : 'No jobs ready to run.');
				$this->printSeparator($output);

				return Command::SUCCESS;
			}
		}

		// Check for empty queue in JSON mode
		if ($isJson && $nothingToRun) {
			$output->writeln((string)json_encode([
				'stuck_recovered'  => $stuckCount,
				'processed'        => 0,
				'succeeded'        => 0,
				'failed'           => 0,
				'maintenance'      => $maintenance,
				'duration_seconds' => 0,
			], JSON_PRETTY_PRINT));

			return Command::SUCCESS;
		}

		// Retry failed jobs
		if (!$isJson) {
			$output->writeln('');
			$this->printSeparator($output);
			$output->writeln('Retrying failed jobs...');
		}

		$retryStats = $jobRunner->retryFailedJobsWithStats();

		if (!$isJson) {
			if ($retryStats['total_failed'] > 0) {
				$output->writeln("  Failed jobs found: {$retryStats['total_failed']}");
				$output->writeln("  Retried:           {$retryStats['retried']}");
				$output->writeln("  Skipped (max attempts): {$retryStats['skipped']}");
			} else {
				$output->writeln('  No failed jobs to retry.');
			}

			$output->writeln('');
			$this->printSeparator($output);
			$output->writeln('Processing pending jobs...');
		}

		// Enable import optimization
		$optimizedCollections = $jobRunner->enableImportOptimization();
		if (count($optimizedCollections) > 0 && $verbose && !$isJson) {
			$output->writeln('  Optimizing ' . count($optimizedCollections) . ' collection(s) for bulk import');
		}

		// Process jobs. The loop lives in JobQueueDrainer so the HTTP cron
		// endpoint runs exactly the same code — including the deadline handling,
		// which is the part that must not drift between the two.
		$maxSeconds = $input->getOption('max-seconds');
		$deadline   = is_numeric($maxSeconds) ? max(0, (int)$maxSeconds) : null;

		$drain            = $container->get(JobQueueDrainer::class)->drain($deadline);
		$processed        = $drain->processed;
		$succeeded        = $drain->succeeded;
		$failed           = $drain->failed;
		$jobsByCollection = $drain->byCollection;
		$jobsByType       = $drain->byType;

		// Finalize import optimization
		if (count($optimizedCollections) > 0) {
			if ($verbose && !$isJson) {
				$output->writeln('');
				$output->writeln('  Finalizing ' . count($optimizedCollections) . ' collection(s) (rebuilding indexes)...');
			}
			$jobRunner->finalizeImportOptimization($optimizedCollections);
		}

		$endTime       = microtime(true);
		$executionTime = round($endTime - $startTime, 2);
		$peakMemory    = memory_get_peak_usage(true);

		if ($isJson) {
			ksort($jobsByType);
			ksort($jobsByCollection);
			$data = [
				'stuck_recovered'  => $stuckCount,
				'processed'        => $processed,
				'succeeded'        => $succeeded,
				'failed'           => $failed,
				'deadline_hit'     => $drain->deadlineHit,
				'rate_limited'     => $drain->rateLimited,
				'by_type'          => $jobsByType,
				'by_collection'    => $jobsByCollection,
				'maintenance'      => $maintenance,
				'duration_seconds' => $executionTime,
			];
			$output->writeln((string)json_encode($data, JSON_PRETTY_PRINT));

			return Command::SUCCESS;
		}

		// Human output summary
		$output->writeln('');
		$this->printSeparator($output);
		$output->writeln('Processing Summary');
		$this->printSeparator($output);

		$output->writeln('');
		$output->writeln('Results:');
		$this->printTableRow($output, [
			'Total Processed' => $processed,
			'Succeeded'       => $succeeded,
			'Failed'          => $failed,
		]);

		if ($drain->rateLimited) {
			$output->writeln('');
			$output->writeln('Stopped at the email send rate limit. The remaining email jobs will go out on a later run.');
		}

		if ($drain->deadlineHit) {
			$output->writeln('');
			$output->writeln(sprintf(
				'Stopped after %d seconds with jobs still queued. They will be picked up on the next run.',
				(int)$deadline
			));
		}

		if ($verbose && count($jobsByType) > 0) {
			ksort($jobsByType);
			$output->writeln('');
			$output->writeln('Processed by Type:');
			$this->printTableRow($output, $jobsByType);
		}

		if ($verbose && count($jobsByCollection) > 0) {
			ksort($jobsByCollection);
			$output->writeln('');
			$output->writeln('Processed by Collection:');
			$this->printTableRow($output, $jobsByCollection, 25);
		}

		$finalStatus = $jobRunner->getQueueStatus();
		$output->writeln('');
		$output->writeln('Final Queue Status:');
		$this->printTableRow($output, $finalStatus);

		$output->writeln('');
		$this->printSeparator($output);
		$output->writeln(sprintf('Completed in %.2f seconds', $executionTime));
		if ($verbose) {
			$output->writeln(sprintf('Peak memory: %.1f MB', $peakMemory / 1024 / 1024));
		}
		$this->printSeparator($output);
		$output->writeln('');

		return Command::SUCCESS;
	}

	/**
	 * @param array<string,int|string> $data
	 */
	private function printTableRow(OutputInterface $output, array $data, int $labelWidth = 15): void
	{
		foreach ($data as $label => $value) {
			$output->writeln(sprintf("  %-{$labelWidth}s %8s", $label . ':', $value));
		}
	}

	private function printSeparator(OutputInterface $output, int $width = 50): void
	{
		$output->writeln(str_repeat('-', $width));
	}
}
