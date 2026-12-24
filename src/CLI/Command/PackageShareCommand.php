<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Domain\Package\Data\ShareRequest;
use TotalCMS\Domain\Package\Data\ShareResult;
use TotalCMS\Domain\Package\PackageException;
use TotalCMS\Domain\Package\Service\PackageSharer;

/**
 * Pack collections into a JumpStart package to hand to somebody else: the
 * file `tcms package:install` and the admin's Packages page take.
 *
 * The same sharer the admin's Share page uses. Schemas follow the
 * collections; content goes only with --content.
 */
class PackageShareCommand extends BaseCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('package:share')
			->setDescription('Pack collections, their schemas and optionally their content into a package file to share')
			->addArgument('collections', InputArgument::IS_ARRAY, 'The collections to share')
			->addOption('name', null, InputOption::VALUE_REQUIRED, 'The name of the package')
			->addOption('description', null, InputOption::VALUE_REQUIRED, 'One or two sentences about what it is', '')
			->addOption('id', null, InputOption::VALUE_REQUIRED, 'vendor/name, for a package that will be listed in the store', '')
			->addOption('package-version', null, InputOption::VALUE_REQUIRED, 'The version of the package', '1.0.0')
			->addOption('content', null, InputOption::VALUE_NONE, 'Also share the objects in the collections, with their images and files')
			->addOption('no-files', null, InputOption::VALUE_NONE, 'With --content, leave the images and files out')
			->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Where to write the package: a file, or a folder (default: the current folder)')
			->addOption('list', null, InputOption::VALUE_NONE, 'List the collections and say which can be shared')
			->addOption('force', 'f', InputOption::VALUE_NONE, 'Replace a file that is already there');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$sharer = $this->totalcms->container()->get(PackageSharer::class);

		if ($input->getOption('list')) {
			return $this->outputData($input, $output, $sharer->candidates());
		}

		$collections = array_values(array_filter((array)$input->getArgument('collections'), is_string(...)));
		$name        = (string)$input->getOption('name');
		if ($name === '') {
			return $this->outputError($input, $output, 'Give the package a name with --name.');
		}

		try {
			$result = $sharer->share(new ShareRequest(
				name: $name,
				collections: $collections,
				content: (bool)$input->getOption('content'),
				files: !$input->getOption('no-files'),
				description: (string)$input->getOption('description'),
				version: (string)$input->getOption('package-version'),
				id: (string)$input->getOption('id'),
			));
		} catch (PackageException $e) {
			return $this->outputError($input, $output, $e->getMessage());
		}

		$target = $this->target((string)$input->getOption('output'), $result->filename);
		if (is_file($target) && !$input->getOption('force')) {
			unlink($result->path);

			return $this->outputError($input, $output, sprintf('%s is already there. Use --force to replace it, or --output to write somewhere else.', $target));
		}
		if (!@copy($result->path, $target)) {
			unlink($result->path);

			return $this->outputError($input, $output, sprintf('The package could not be written to %s.', $target));
		}
		unlink($result->path);

		if ($this->isJson($input)) {
			$output->writeln((string)json_encode(['path' => $target, 'sha256' => hash_file('sha256', $target)] + $result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

			return Command::SUCCESS;
		}

		$this->report($result, $target, $output);

		return Command::SUCCESS;
	}

	/** @param array<string,mixed>|list<mixed> $data the candidates of --list */
	#[\Override]
	protected function renderHuman(InputInterface $input, OutputInterface $output, array $data): void
	{
		$table = new Table($output);
		$table->setHeaders(['Collection', 'Schema', 'Objects', 'Can be shared']);
		foreach ($data as $candidate) {
			if (!is_array($candidate)) {
				continue;
			}
			$reason = (string)($candidate['reason'] ?? '');
			$table->addRow([
				(string)($candidate['id'] ?? ''),
				(string)($candidate['schema'] ?? ''),
				(string)($candidate['objects'] ?? 0),
				$reason === '' ? 'yes' : 'no: ' . $reason,
			]);
		}
		$table->render();
	}

	/** A folder gets the package's own file name; anything else is the file to write. */
	private function target(string $option, string $filename): string
	{
		if ($option === '') {
			return (getcwd() ?: '.') . '/' . $filename;
		}

		return is_dir($option) ? rtrim($option, '/') . '/' . $filename : $option;
	}

	private function report(ShareResult $result, string $target, OutputInterface $output): void
	{
		$output->writeln(sprintf('<info>Wrote %s</info>', $target));
		$output->writeln(sprintf(
			'  %d %s, %d %s, %d %s, %d %s',
			$result->collections,
			$result->collections === 1 ? 'collection' : 'collections',
			count($result->schemas),
			count($result->schemas) === 1 ? 'schema' : 'schemas',
			$result->objects,
			$result->objects === 1 ? 'object' : 'objects',
			$result->files,
			$result->files === 1 ? 'image or file' : 'images and files',
		));
		foreach ($result->notes as $note) {
			$output->writeln('  <comment>' . $note . '</comment>');
		}
		$output->writeln('  SHA-256: ' . hash_file('sha256', $target));
		$output->writeln('');
		$output->writeln('Anyone can install it with: tcms package:install ' . basename($target));
	}
}
