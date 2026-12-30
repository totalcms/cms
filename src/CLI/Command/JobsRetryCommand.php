<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Domain\JobQueue\Data\JobData;
use TotalCMS\Domain\JobQueue\Service\FailedJobRequeuer;

/**
 * Put failed jobs back in the queue.
 *
 * `jobs:process` and the cron URL retry a failed job by themselves until it
 * has had three tries, then leave it failed. This is for those: once the
 * cause is fixed (the mail server is back, the SMTP password is right), it
 * gives each one three tries more. The jobs run on the next `jobs:process`.
 */
class JobsRetryCommand extends BaseCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('jobs:retry')
			->setDescription('Put failed jobs back in the queue, with their tries counted from zero')
			->addArgument('id', InputArgument::OPTIONAL, 'Id of one failed job (omit for every failed job)')
			->addOption('type', 't', InputOption::VALUE_REQUIRED, 'Only jobs of this type, such as email or import')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'List the failed jobs this would put back, and change nothing');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$type = trim((string)($input->getOption('type') ?? ''));
		$id   = trim((string)($input->getArgument('id') ?? ''));

		if ($type !== '' && !in_array($type, JobData::TYPE_LIST, true)) {
			return $this->outputError($input, $output, "Not a job type: {$type}. The types are " . implode(', ', JobData::TYPE_LIST) . '.');
		}

		$requeuer = $this->totalcms->container()->get(FailedJobRequeuer::class);
		$dryRun   = (bool)$input->getOption('dry-run');
		$jobs     = $dryRun ? $requeuer->failed($type, $id) : $requeuer->requeue($type, $id);

		if ($id !== '' && $jobs === []) {
			return $this->outputError($input, $output, "No failed job has the id {$id}.");
		}

		return $this->outputData($input, $output, ['dryRun' => $dryRun, 'requeued' => $dryRun ? 0 : count($jobs), 'jobs' => $jobs]);
	}

	/** @param array<string,mixed>|list<mixed> $data */
	#[\Override]
	protected function renderHuman(InputInterface $input, OutputInterface $output, array $data): void
	{
		$jobs = is_array($data['jobs'] ?? null) ? $data['jobs'] : [];
		if ($jobs === []) {
			$output->writeln('<comment>No failed jobs.</comment>');

			return;
		}

		foreach ($jobs as $job) {
			$output->writeln("  #{$job['id']}  {$job['type']}  {$job['collection']}  ({$job['attempts']} tries)  {$job['lastError']}");
		}

		$count = count($jobs);
		$noun  = $count === 1 ? 'job' : 'jobs';
		$output->writeln('');
		$output->writeln(($data['dryRun'] ?? false)
			? "<comment>{$count} failed {$noun} would go back in the queue. Nothing was changed.</comment>"
			: "<info>{$count} failed {$noun} put back in the queue. They run on the next jobs:process.</info>");
	}
}
