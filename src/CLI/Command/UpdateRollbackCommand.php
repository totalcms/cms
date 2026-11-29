<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class UpdateRollbackCommand extends BaseCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('update:rollback')
			->setDescription('Roll back to the previous version')
			->addOption('force', null, InputOption::VALUE_NONE, 'Skip confirmation prompt');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$isJson = $this->isJson($input);

		if (!$input->getOption('force') && !$isJson) {
			$output->writeln('<comment>This will restore the previous version of Total CMS.</comment>');
			$output->writeln('');
		}
		$refused = $this->confirmOrRefuse($input, $output, 'Roll back to previous version? [y/N] ', 'Rollback cancelled.');
		if ($refused !== null) {
			return $refused;
		}

		try {
			$this->totalcms->updateApplier()->rollback();
		} catch (\Throwable $e) {
			return $this->outputError($input, $output, 'Rollback failed: ' . $e->getMessage());
		}

		if ($isJson) {
			$output->writeln((string)json_encode([
				'success' => true,
				'message' => 'Rollback complete.',
			], JSON_PRETTY_PRINT));

			return Command::SUCCESS;
		}

		$output->writeln('<info>Rollback complete.</info>');

		return Command::SUCCESS;
	}
}
