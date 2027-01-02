<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackagePreview;
use TotalCMS\Domain\Package\Install\Service\PackageDownloader;

/**
 * What `package:install` and `jumpstart:import` share: the file may be at
 * an https address, and what it would do is shown row by row.
 *
 * The command line is not held to the admin's list of allowed hosts: a
 * person with a shell is already trusted.
 */
abstract class PackageCommand extends BaseCommand
{
	/** The options every command that reads a package file takes. */
	protected function addSourceOptions(): static
	{
		return $this
			->addOption('sha256', null, InputOption::VALUE_REQUIRED, 'The SHA-256 of the file at the address (required for an address)')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what the file would add and change nothing');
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
}
