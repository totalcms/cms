<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class JumpStartImportCommand extends BaseCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('jumpstart:import')
			->setDescription('Import a JumpStart file')
			->addArgument('file', InputArgument::REQUIRED, 'Path to a JumpStart JSON file, or to a JumpStart zip with its images and files');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$filePath = (string)$input->getArgument('file');

		if (!file_exists($filePath)) {
			return $this->outputError($input, $output, "File not found: {$filePath}");
		}

		if (!$this->isJson($input)) {
			$output->writeln("Importing JumpStart from <info>{$filePath}</info>...");
		}

		try {
			// CLI runs with shell trust (equivalent to a super-admin), so it is
			// allowed to import code-executing system collections (e.g. automations),
			// and a zip's files are not held to what an upload in the admin may bring.
			$result = $this->totalcms->jumpStartImporter()->importFromFile($filePath, allowSystemCollections: true, limitFiles: false);
		} catch (\Throwable $e) {
			return $this->outputError($input, $output, "Import failed: {$e->getMessage()}");
		}

		if ($this->isJson($input)) {
			$output->writeln((string)json_encode($result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

			return Command::SUCCESS;
		}

		$summary = $result->data['summary'];
		$errors  = $result->data['errors'];

		$output->writeln('');
		$output->writeln('<info>JumpStart import complete.</info>');
		foreach ($summary as $key => $value) {
			$output->writeln("  {$key}: {$value}");
		}

		if ($errors !== []) {
			$output->writeln('');
			$output->writeln('<comment>Errors:</comment>');
			foreach ($errors as $error) {
				$output->writeln("  - {$error}");
			}
		}

		return Command::SUCCESS;
	}
}
