<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Domain\Automation\Service\AutomationTicker;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Support\ProcessLock;

/**
 * Fires due scheduled automations. Runs on its own cron line, parallel to
 * jobs:process, so an import backlog never delays a scheduled automation.
 * Single-flight locked so overlapping cron ticks don't double-fire.
 */
class AutomationsProcessCommand extends BaseCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('automations:process')
			->setDescription('Fire due scheduled automations (run on its own cron line, parallel to jobs:process)');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$lock = ProcessLock::open(new FileLock($this->totalcms->config->datadir)->file(FileLock::AUTOMATIONS));
		if (!$lock instanceof ProcessLock || !$lock->acquire()) {
			$output->writeln('Automations processor already running.');

			return Command::SUCCESS;
		}
		$lock->releaseOnShutdown();

		$result = $this->totalcms->container()->get(AutomationTicker::class)->tick();

		return $this->outputData($input, $output, $result);
	}

	/**
	 * @param array<string,mixed>|list<mixed> $data
	 */
	#[\Override]
	protected function renderHuman(InputInterface $input, OutputInterface $output, array $data): void
	{
		// Two counts: queued event jobs (object saves, extension jobs) run
		// first, then due schedules fire.
		$output->writeln(sprintf('Ran %d queued job(s). Fired %d scheduled automation(s).', (int)($data['drained'] ?? 0), (int)($data['count'] ?? 0)));
	}
}
