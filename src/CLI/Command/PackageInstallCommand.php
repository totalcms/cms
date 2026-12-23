<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use TotalCMS\Domain\Package\Data\PackageInstallResult;
use TotalCMS\Domain\Package\Data\PackagePreview;
use TotalCMS\Domain\Package\PackageException;
use TotalCMS\Domain\Package\Service\PackageDownloader;
use TotalCMS\Domain\Package\Service\PackageInstaller;

/**
 * Install a package (an extension, a theme or a JumpStart) from a file or from an
 * address. Shows what the package would add, then asks.
 *
 * The same installer the admin's Install a Package page uses. The command
 * line is not held to the admin's list of allowed hosts: a person with a
 * shell is already trusted.
 */
class PackageInstallCommand extends BaseCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('package:install')
			->setDescription('Install an extension, a theme or a JumpStart package from a file or an address')
			->addArgument('source', InputArgument::REQUIRED, 'Path to the package, or its https address')
			->addOption('sha256', null, InputOption::VALUE_REQUIRED, 'The SHA-256 of the file at the address (required for an address)')
			->addOption('trust', null, InputOption::VALUE_NONE, 'Also install what runs code or decides who gets in (automations, templates, access groups, sign-in collections)')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what the package would add and install nothing')
			->addOption('force', 'f', InputOption::VALUE_NONE, 'Install without asking');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$source    = (string)$input->getArgument('source');
		$isUrl     = PackageDownloader::isUrl($source);
		$container = $this->totalcms->container();
		$installer = $container->get(PackageInstaller::class);

		try {
			$path = $isUrl
				? $container->get(PackageDownloader::class)->fetch($source, (string)$input->getOption('sha256'))
				: $source;
		} catch (PackageException $e) {
			return $this->outputError($input, $output, $e->getMessage());
		}

		try {
			$preview = $installer->preview($path);

			if ($input->getOption('dry-run') && $this->isJson($input)) {
				return $this->outputData($input, $output, $preview->toArray());
			}
			if (!$this->isJson($input)) {
				$this->describe($preview, $output);
			}
			if ($input->getOption('dry-run')) {
				$output->writeln('Dry run: nothing was installed.');

				return Command::SUCCESS;
			}

			$refused = $this->confirm($input, $output, $preview, (bool)$input->getOption('trust'));
			if ($refused !== null) {
				return $refused;
			}

			// confirm() let this through, so whatever the package needed a
			// yes for has had one: --trust, or the answer at the prompt.
			$result = $installer->install($path, $isUrl ? $source : '', true);
		} catch (PackageException $e) {
			return $this->outputError($input, $output, $e->getMessage());
		} finally {
			if ($isUrl && is_file($path)) {
				unlink($path);
			}
		}

		if ($this->isJson($input)) {
			$output->writeln((string)json_encode($result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

			return $result->succeeded() ? Command::SUCCESS : Command::FAILURE;
		}

		return $this->report($result, $output);
	}

	/**
	 * Null when the install may go ahead; otherwise the exit code. A package
	 * that needs trust is asked about in those words, and without a terminal
	 * it needs --trust: --force alone does not say yes to code.
	 */
	private function confirm(InputInterface $input, OutputInterface $output, PackagePreview $preview, bool $trusted): ?int
	{
		if (!$preview->needsTrust() || $trusted) {
			return $this->confirmOrRefuse($input, $output, sprintf('Install %s? [y/N] ', $preview->manifest->name));
		}

		if ($this->isJson($input) || $input->getOption('force') || !$this->canPrompt($input)) {
			return $this->outputError($input, $output, 'This package adds things that run code or decide who gets in. Run it with --dry-run to see them, then pass --trust to install it.');
		}

		/** @var QuestionHelper $helper */
		$helper = $this->getHelper('question');
		if ($helper->ask($input, $output, new ConfirmationQuestion(sprintf('Do you trust the author of %s, and install all of it? [y/N] ', $preview->manifest->name), false))) {
			return null;
		}

		$output->writeln('Aborted.');

		return Command::SUCCESS;
	}

	private function describe(PackagePreview $preview, OutputInterface $output): void
	{
		$manifest = $preview->manifest;
		$output->writeln(sprintf('Package: %s%s', $manifest->name, $manifest->id !== '' ? " ({$manifest->id})" : ''));
		$output->writeln(sprintf('Kind:    %s', $manifest->kind->label()));
		if ($manifest->version !== '') {
			$output->writeln(sprintf('Version: %s', $manifest->version));
		}

		$output->writeln('');
		foreach ($preview->items as $item) {
			$output->writeln(sprintf('  %-8s %s%s', $this->stateLabel($item['state']), trim($item['type'] . ' ' . $item['id']), $item['note'] !== '' ? " — {$item['note']}" : ''));
		}
		if ($preview->items === []) {
			$output->writeln('  This package adds nothing to this site.');
		}

		if ($preview->trust !== []) {
			$output->writeln('');
			$output->writeln('<comment>Read before you install:</comment>');
			foreach ($preview->trust as $line) {
				$output->writeln("  - {$line}");
			}
		}
		foreach ($preview->warnings as $warning) {
			$output->writeln("<comment>Warning: {$warning}</comment>");
		}
		$output->writeln('');
	}

	private function stateLabel(string $state): string
	{
		return match ($state) {
			PackagePreview::STATE_NEW     => 'add',
			PackagePreview::STATE_UPDATE  => 'update',
			PackagePreview::STATE_EXISTS  => 'keep',
			PackagePreview::STATE_REFUSED => 'left out',
			default                       => $state,
		};
	}

	private function report(PackageInstallResult $result, OutputInterface $output): int
	{
		if ($result->extension !== null) {
			$extension = $result->extension;
			$output->writeln($extension->isUpdate
				? sprintf('<info>Updated %s %s → %s</info>', $extension->id, $extension->previousVersion ?? '?', $extension->version)
				: sprintf('<info>Installed %s %s</info>', $extension->id, $extension->version));
			if (!$extension->isUpdate) {
				$output->writeln("Enable it with: tcms extension:enable {$extension->id}");
			}
			if ($extension->findings > 0) {
				$output->writeln(sprintf('<comment>The source scan flagged %d pattern(s); review them before enabling.</comment>', $extension->findings));
			}

			return Command::SUCCESS;
		}

		if ($result->theme !== null) {
			$theme = $result->theme;
			$output->writeln($theme->isUpdate
				? sprintf('<info>Updated the theme %s to %s</info>', $theme->id, $result->manifest->version !== '' ? $result->manifest->version : 'the new copy')
				: sprintf('<info>Stored the theme %s</info>', $theme->id));
			$output->writeln("Build a site from it with: tcms builder:init {$theme->id}");

			return Command::SUCCESS;
		}

		$data = $result->import->data ?? [];
		$output->writeln($result->succeeded() ? sprintf('<info>Installed %s.</info>', $result->manifest->name) : '<error>The package was installed with errors.</error>');
		foreach ((array)($data['summary'] ?? []) as $key => $value) {
			$output->writeln(sprintf('  %s: %s', $key, is_scalar($value) ? (string)$value : ''));
		}
		foreach ((array)($data['errors'] ?? []) as $error) {
			$output->writeln('  - ' . (is_scalar($error) ? (string)$error : ''));
		}

		return $result->succeeded() ? Command::SUCCESS : Command::FAILURE;
	}
}
