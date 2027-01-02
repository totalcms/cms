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
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageInstallResult;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Data\PackagePreview;
use TotalCMS\Domain\Package\Install\Service\PackageDownloader;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;
use TotalCMS\Domain\Package\Theme\Data\ThemeInstallResult;

/**
 * Install a package: a file somebody else made. It is a theme (templates,
 * assets, pages and sample content) or a JumpStart (schemas, collections
 * and sample content), as a zip, a .json file, or either at an https
 * address (with --sha256).
 *
 * One step, and a one-time import: the package is shown, asked about, and
 * written to the site. Nothing of the file is kept. It is held to a
 * package's rules: it only adds, it creates no users, and what runs code
 * (a theme's templates and scripts, an automation) needs a yes: at the
 * prompt, or with --trust where there is no terminal.
 *
 * The same installer the admin's JumpStart page uses. `--dry-run` prints
 * the plan the install runs, so the two cannot differ.
 *
 * Your own export is not a package: `tcms jumpstart:import` imports it with
 * a shell's trust. An extension has its own command, `extension:install`.
 */
class PackageInstallCommand extends PackageCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('package:install')
			->setDescription('Install a package somebody else made: a theme or a JumpStart, from a file or an address')
			->addArgument('source', InputArgument::REQUIRED, 'Path to the package (a zip, or a JumpStart .json file), or its https address')
			->addSourceOptions()
			->addOption('trust', null, InputOption::VALUE_NONE, 'Also install what runs code or decides who gets in (templates, scripts, automations, access groups, sign-in collections)')
			->addOption('replace', null, InputOption::VALUE_NONE, 'For a theme: replace the templates and assets this site already has with the theme\'s. Without it they are kept')
			->addOption('force', 'f', InputOption::VALUE_NONE, 'Install without asking');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$source    = (string)$input->getArgument('source');
		$replace   = (bool)$input->getOption('replace');
		$installer = $this->totalcms->container()->get(PackageInstaller::class);

		try {
			$path = $this->fetch($input, $source);
		} catch (PackageException $e) {
			return $this->outputError($input, $output, $e->getMessage());
		}

		try {
			$preview = $installer->preview($path, null, $replace);
			if ($preview->manifest->kind === PackageKind::Extension) {
				return $this->outputError($input, $output, 'This file is an extension. Install it with: tcms extension:install <file>');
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
			$result = $installer->install($path, PackageDownloader::isUrl($source) ? $source : '', ImportTrust::Code, null, $replace);
		} catch (PackageException $e) {
			return $this->outputError($input, $output, $e->getMessage());
		} finally {
			$this->discard($source, $path);
		}

		if ($this->isJson($input)) {
			$output->writeln((string)json_encode($result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

			return $result->succeeded() ? Command::SUCCESS : Command::FAILURE;
		}

		return $result->theme instanceof ThemeInstallResult
			? $this->reportTheme($result, $result->theme, $output)
			: $this->reportImport($result, $output);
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

	private function reportTheme(PackageInstallResult $result, ThemeInstallResult $theme, OutputInterface $output): int
	{
		$output->writeln(sprintf('<info>Installed the theme %s.</info>', $theme->id));
		$output->writeln(sprintf('  templates: %d written, %d kept', $theme->templates, $theme->templatesKept()));
		$output->writeln(sprintf('  assets: %d written, %d kept', $theme->assets, $theme->assetsKept()));
		if ($theme->contentImported === true) {
			$output->writeln('  pages and sample content: imported');
		}
		if ($theme->contentImported === false) {
			$output->writeln('<error>The pages and sample content were not imported: ' . ($theme->contentError !== '' ? $theme->contentError : 'unknown error') . '</error>');
		}

		return $result->succeeded() ? Command::SUCCESS : Command::FAILURE;
	}

	private function reportImport(PackageInstallResult $result, OutputInterface $output): int
	{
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
