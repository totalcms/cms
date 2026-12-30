<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageInstallResult;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Data\PackagePreview;
use TotalCMS\Domain\Package\Install\Service\PackageDownloader;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;

/**
 * What `theme:install` and `jumpstart:import --add-only` share: a package (a
 * file somebody else made) is shown first, then asked about, then installed.
 *
 * The same installer the admin's JumpStart page uses. The command line is
 * not held to the admin's list of allowed hosts: a person with a shell is
 * already trusted.
 */
abstract class PackageCommand extends BaseCommand
{
	/** The options every command that installs a package takes. */
	protected function addPackageOptions(): static
	{
		return $this
			->addOption('sha256', null, InputOption::VALUE_REQUIRED, 'The SHA-256 of the file at the address (required for an address)')
			->addOption('trust', null, InputOption::VALUE_NONE, 'Also install what runs code or decides who gets in (automations, templates, access groups, sign-in collections)')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what the file would add and change nothing')
			->addOption('force', 'f', InputOption::VALUE_NONE, 'Install without asking');
	}

	/**
	 * The file to work on: the path given, or the download of an address,
	 * checked against --sha256.
	 *
	 * @throws PackageException
	 */
	protected function fetch(InputInterface $input, string $source): string
	{
		return PackageDownloader::isUrl($source)
			? $this->totalcms->container()->get(PackageDownloader::class)->fetch($source, (string)$input->getOption('sha256'))
			: $source;
	}

	/** A download is deleted once it has been used; a file the operator named is left alone. */
	protected function discard(string $source, string $path): void
	{
		if (PackageDownloader::isUrl($source) && is_file($path)) {
			unlink($path);
		}
	}

	/**
	 * Show what the package would add, ask, and install it. A file of
	 * another kind is refused with the command that takes it.
	 */
	protected function installPackage(InputInterface $input, OutputInterface $output, string $source, PackageKind $kind): int
	{
		$installer = $this->totalcms->container()->get(PackageInstaller::class);

		try {
			$path = $this->fetch($input, $source);
		} catch (PackageException $e) {
			return $this->outputError($input, $output, $e->getMessage());
		}

		try {
			$preview = $installer->preview($path);
			if ($preview->manifest->kind !== $kind) {
				return $this->outputError($input, $output, $this->otherCommand($preview->manifest->kind));
			}

			if ($input->getOption('dry-run') && $this->isJson($input)) {
				return $this->outputData($input, $output, $preview->toArray());
			}
			if (!$this->isJson($input)) {
				$this->describe($preview, $output);
			}
			if ($input->getOption('dry-run')) {
				$output->writeln('Dry run: nothing was changed.');

				return Command::SUCCESS;
			}

			$refused = $this->confirm($input, $output, $preview, (bool)$input->getOption('trust'));
			if ($refused !== null) {
				return $refused;
			}

			// confirm() let this through, so whatever the package needed a
			// yes for has had one: --trust, or the answer at the prompt.
			$result = $installer->install($path, PackageDownloader::isUrl($source) ? $source : '', ImportTrust::Code);
		} catch (PackageException $e) {
			return $this->outputError($input, $output, $e->getMessage());
		} finally {
			$this->discard($source, $path);
		}

		if ($this->isJson($input)) {
			$output->writeln((string)json_encode($result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

			return $result->succeeded() ? Command::SUCCESS : Command::FAILURE;
		}

		return $this->report($result, $output);
	}

	private function otherCommand(PackageKind $kind): string
	{
		return match ($kind) {
			PackageKind::Extension => 'This file is an extension. Install it with: tcms extension:install <file>',
			PackageKind::Theme     => 'This file is a theme. Install it with: tcms theme:install <file>',
			PackageKind::JumpStart => 'This file is a JumpStart. Import it with: tcms jumpstart:import <file> --add-only',
		};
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
			return $this->outputError($input, $output, 'This file adds things that run code or decide who gets in. Run it with --dry-run to see them, then pass --trust to install it.');
		}

		/** @var QuestionHelper $helper */
		$helper = $this->getHelper('question');
		if ($helper->ask($input, $output, new ConfirmationQuestion(sprintf('Do you trust the author of %s, and install all of it? [y/N] ', $preview->manifest->name), false))) {
			return null;
		}

		$output->writeln('Aborted.');

		return Command::SUCCESS;
	}

	protected function describe(PackagePreview $preview, OutputInterface $output): void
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
			$output->writeln('  Nothing. This site already has everything in the file.');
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
		if ($result->theme !== null) {
			$theme = $result->theme;
			$output->writeln($theme->isUpdate
				? sprintf('<info>Updated the theme %s to %s</info>', $theme->id, $result->manifest->version !== '' ? $result->manifest->version : 'the new copy')
				: sprintf('<info>Stored the theme %s</info>', $theme->id));
			$output->writeln("Build a site from it with: tcms builder:init {$theme->id}");

			return Command::SUCCESS;
		}

		$data = $result->import->data ?? [];
		$output->writeln($result->succeeded() ? sprintf('<info>Imported %s.</info>', $result->manifest->name) : '<error>The file was imported with errors.</error>');
		foreach ((array)($data['summary'] ?? []) as $key => $value) {
			$output->writeln(sprintf('  %s: %s', $key, is_scalar($value) ? (string)$value : ''));
		}
		foreach ((array)($data['errors'] ?? []) as $error) {
			$output->writeln('  - ' . (is_scalar($error) ? (string)$error : ''));
		}

		return $result->succeeded() ? Command::SUCCESS : Command::FAILURE;
	}
}
