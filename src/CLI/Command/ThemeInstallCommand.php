<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Domain\Package\Install\Data\PackageKind;

/**
 * Store a theme (a Site Builder starter somebody else made, packed as a zip)
 * on this site. Nothing on the site changes: `tcms builder:init <theme>`
 * builds a site from it afterwards.
 *
 * A theme's templates and scripts are code, so it is shown first and needs a
 * yes: at the prompt, or with --trust where there is no terminal.
 */
class ThemeInstallCommand extends PackageCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('theme:install')
			->setDescription('Store a theme on this site, from a zip or an address')
			->addArgument('source', InputArgument::REQUIRED, 'Path to the theme zip, or its https address')
			->addPackageOptions();
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		return $this->installPackage($input, $output, (string)$input->getArgument('source'), PackageKind::Theme);
	}
}
