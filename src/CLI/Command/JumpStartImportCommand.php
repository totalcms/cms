<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;
use TotalCMS\Support\OperationResult;

/**
 * Import a JumpStart: a .json file, a zip with its images and files, or
 * either at an https address (with --sha256).
 *
 * Two ways to import, for two kinds of file:
 *
 *  - Plain, for your own export. It runs with a shell's trust: schemas and
 *    templates the site has are replaced by the file's, users are created,
 *    and what runs code (automations, templates) is imported.
 *  - `--add-only`, for a file somebody else made. It is held to a package's
 *    rules: it only adds, it creates no users, it is shown first, and what
 *    runs code needs a yes (the prompt, or --trust).
 *
 * `--dry-run` shows what either would do and changes nothing. Each way has
 * one plan, which the dry run prints and the import runs, so the two cannot
 * differ.
 */
class JumpStartImportCommand extends PackageCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('jumpstart:import')
			->setDescription('Import a JumpStart file')
			->addArgument('file', InputArgument::REQUIRED, 'Path to a JumpStart JSON file or zip, or its https address')
			->addOption('add-only', null, InputOption::VALUE_NONE, 'For a file somebody else made: only add, keep what the site has, create no users, and ask first')
			->addPackageOptions();
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$source = (string)$input->getArgument('file');

		if ($input->getOption('add-only')) {
			return $this->installPackage($input, $output, $source, PackageKind::JumpStart);
		}

		try {
			$path = $this->fetch($input, $source);
		} catch (PackageException $e) {
			return $this->outputError($input, $output, $e->getMessage());
		}
		if (!file_exists($path)) {
			return $this->outputError($input, $output, "File not found: {$path}");
		}

		try {
			return $input->getOption('dry-run')
				? $this->dryRun($input, $output, $path)
				: $this->import($input, $output, $source, $path);
		} finally {
			$this->discard($source, $path);
		}
	}

	/**
	 * What a plain import would do: it replaces what the site has, and
	 * creates the users in the file. The same plan the import runs.
	 */
	private function dryRun(InputInterface $input, OutputInterface $output, string $path): int
	{
		try {
			$preview = $this->totalcms->container()->get(PackageInstaller::class)->previewTrusted($path);
		} catch (PackageException $e) {
			return $this->outputError($input, $output, $e->getMessage());
		}

		if ($this->isJson($input)) {
			return $this->outputData($input, $output, $preview->toArray());
		}

		$this->describe($preview, $output);
		$output->writeln('Dry run: nothing was changed.');

		return Command::SUCCESS;
	}

	private function import(InputInterface $input, OutputInterface $output, string $source, string $path): int
	{
		if (!$this->isJson($input)) {
			$output->writeln("Importing JumpStart from <info>{$source}</info>...");
		}

		try {
			// The command line runs with a shell's trust (a super admin's), so
			// what runs code is imported and a zip is not held to the sizes of
			// one uploaded in the admin. It runs the plan --dry-run shows.
			$result = $this->totalcms->container()->get(PackageInstaller::class)->importTrusted($path)->import;
		} catch (\Throwable $e) {
			return $this->outputError($input, $output, "Import failed: {$e->getMessage()}");
		}
		if (!$result instanceof OperationResult) {
			return $this->outputError($input, $output, 'Import failed: the file held nothing to import.');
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
