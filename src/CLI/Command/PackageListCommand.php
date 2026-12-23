<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Domain\Package\Service\InstalledPackages;

/** The packages this site has installed, newest first, and where each came from. */
class PackageListCommand extends BaseCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('package:list')
			->setDescription('List the packages installed on this site');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		return $this->outputData($input, $output, $this->totalcms->container()->get(InstalledPackages::class)->all());
	}

	/** @param array<string,mixed>|list<mixed> $data */
	#[\Override]
	protected function renderHuman(InputInterface $input, OutputInterface $output, array $data): void
	{
		if ($data === []) {
			$output->writeln('No packages have been installed.');

			return;
		}

		$table = new Table($output);
		$table->setHeaders(['Package', 'Kind', 'Version', 'Installed', 'From']);
		foreach ($data as $key => $package) {
			if (!is_array($package)) {
				continue;
			}

			$name = (string)($package['name'] ?? '');
			$id   = (string)($package['id'] ?? '');
			$url  = (string)($package['url'] ?? '');
			$host = parse_url($url, PHP_URL_HOST);
			$table->addRow([
				$id !== '' ? "{$name} ({$id})" : ($name !== '' ? $name : (string)$key),
				(string)($package['kind'] ?? ''),
				(string)($package['version'] ?? ''),
				substr((string)($package['installedAt'] ?? ''), 0, 10),
				is_string($host) ? $host : 'a file',
			]);
		}
		$table->render();
	}
}
