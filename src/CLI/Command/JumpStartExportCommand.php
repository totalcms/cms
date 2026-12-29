<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\JumpStart\Data\JumpStartData;
use TotalCMS\Domain\JumpStart\Data\JumpStartExportOptions;
use TotalCMS\Domain\JumpStart\Data\JumpStartZip;
use TotalCMS\Domain\JumpStart\Service\Export\JumpStartArchive;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Export\Data\ShareRequest;
use TotalCMS\Domain\Package\Export\Data\ShareResult;
use TotalCMS\Domain\Package\Export\Service\PackageSharer;
use TotalCMS\Domain\Package\Export\Service\ShareRules;

/**
 * Export the site, or the collections named, as a JumpStart.
 *
 * Plain, the export is for yourself: everything the site holds, access
 * settings and templates included, written as .json (or a zip with --files).
 *
 * With --share it is a package anyone can install: the collections named,
 * the schemas behind them and, with --content, their objects, images and
 * files, without anything that belongs to this site alone (users, access
 * settings, secrets, templates). It is the file `tcms jumpstart:import
 * --add-only` and the admin's JumpStart page take.
 */
class JumpStartExportCommand extends BaseCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('jumpstart:export')
			->setDescription('Export site data as a JumpStart file, or (--share) as a package anyone can install')
			->addArgument('collections', InputArgument::IS_ARRAY, 'Export only these collections, with the schemas behind them (default: everything)')
			->addOption('name', null, InputOption::VALUE_REQUIRED, 'Name for the export', '')
			->addOption('description', null, InputOption::VALUE_REQUIRED, 'Description for the export', '')
			->addOption('files', null, InputOption::VALUE_NONE, 'Also export the images and files of the objects. Writes a zip.')
			->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Output file path (with --share: a file, or a folder)')
			->addOption('share', null, InputOption::VALUE_NONE, 'Make a package that is safe to hand to anyone: the collections named, without users, access settings, secrets or templates')
			->addOption('content', null, InputOption::VALUE_NONE, 'With --share: also share the objects in the collections, with their images and files')
			->addOption('no-files', null, InputOption::VALUE_NONE, 'With --share --content: leave the images and files out')
			->addOption('id', null, InputOption::VALUE_REQUIRED, 'With --share: vendor/name, for a package that will be listed in the store', '')
			->addOption('package-version', null, InputOption::VALUE_REQUIRED, 'With --share: the version of the package', '1.0.0')
			->addOption('list', null, InputOption::VALUE_NONE, 'List the collections and say which can be shared')
			->addOption('force', 'f', InputOption::VALUE_NONE, 'With --share: replace a file that is already there');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		if ($input->getOption('list')) {
			return $this->outputData($input, $output, $this->totalcms->container()->get(PackageSharer::class)->candidates());
		}

		$collections = array_values(array_filter((array)$input->getArgument('collections'), is_string(...)));
		if ($input->getOption('share')) {
			return $this->share($input, $output, $collections);
		}

		return $this->export($input, $output, $collections);
	}

	/** @param list<string> $collections */
	private function export(InputInterface $input, OutputInterface $output, array $collections): int
	{
		$name       = (string)$input->getOption('name');
		$outputFile = $input->getOption('output');
		$files      = (bool)$input->getOption('files');

		try {
			$options = $this->options($collections, $files);
		} catch (\InvalidArgumentException $e) {
			return $this->outputError($input, $output, $e->getMessage());
		}

		$exporter = $this->totalcms->jumpStartExporter();
		$exporter->setMetadata($name, (string)$input->getOption('description'));

		if (!$this->isJson($input)) {
			$output->writeln('Exporting JumpStart data...');
		}

		$jumpstart = $exporter->exportCurrentData($options);

		// Default filename if not specified
		if (!is_string($outputFile) || $outputFile === '') {
			$slug       = $name !== '' ? preg_replace('/[^a-zA-Z0-9-_]/', '-', strtolower($name)) : 'export';
			$outputFile = "jumpstart-{$slug}-" . date('Ymd-His') . '.' . ($files ? 'zip' : 'json');
		}

		$zip = null;
		if ($files) {
			try {
				$zip = $this->writeZip($jumpstart, $outputFile);
			} catch (\Throwable $e) {
				return $this->outputError($input, $output, "Export failed: {$e->getMessage()}");
			}
		} else {
			file_put_contents($outputFile, $jumpstart->toJson());
		}

		$this->reportExport($input, $output, $jumpstart, $outputFile, $zip);

		return Command::SUCCESS;
	}

	private function reportExport(InputInterface $input, OutputInterface $output, JumpStartData $jumpstart, string $outputFile, ?JumpStartZip $zip): void
	{
		$collections = count($jumpstart->collections['reserved']) + count($jumpstart->collections['custom']);

		if ($this->isJson($input)) {
			$output->writeln((string)json_encode([
				'success'     => true,
				'file'        => $outputFile,
				'schemas'     => count($jumpstart->schemas),
				'collections' => $collections,
				'objects'     => count($jumpstart->objects),
				'templates'   => count($jumpstart->templates),
			] + ($zip instanceof JumpStartZip ? ['files' => $zip->files, 'bytes' => $zip->bytes, 'notes' => $zip->notes] : []), JSON_PRETTY_PRINT));

			return;
		}

		$output->writeln("<info>JumpStart exported to {$outputFile}</info>");
		$output->writeln('  Schemas:     ' . count($jumpstart->schemas));
		$output->writeln('  Collections: ' . $collections);
		$output->writeln('  Objects:     ' . count($jumpstart->objects));
		$output->writeln('  Templates:   ' . count($jumpstart->templates));
		if ($zip instanceof JumpStartZip) {
			$output->writeln(sprintf('  Files:       %s (%s MB)', number_format($zip->files), number_format($zip->bytes / 1048576, 1)));
			foreach ($zip->notes as $note) {
				$output->writeln("  <comment>{$note}</comment>");
			}
		}
	}

	/**
	 * The export with its images and files. The command line packs whatever
	 * the site holds: the limit on a zip is for one the admin hands out.
	 */
	private function writeZip(JumpStartData $jumpstart, string $outputFile): JumpStartZip
	{
		$zip = $this->totalcms->container()->get(JumpStartArchive::class)->write($jumpstart, limited: false);

		// A rename fails across filesystems (the temp folder is often on another one).
		if (!@rename($zip->path, $outputFile)) {
			$copied = copy($zip->path, $outputFile);
			unlink($zip->path);
			if (!$copied) {
				throw new \RuntimeException("could not write {$outputFile}");
			}
		}

		return $zip;
	}

	/**
	 * What a plain export takes: everything, or the collections named with
	 * the schemas behind them and their objects, and then no templates.
	 *
	 * @param list<string> $collections
	 */
	private function options(array $collections, bool $files): ?JumpStartExportOptions
	{
		if ($collections === []) {
			return $files ? new JumpStartExportOptions(files: true) : null;
		}

		$container = $this->totalcms->container();
		$fetcher   = $container->get(CollectionFetcher::class);
		$schemas   = [];
		foreach ($collections as $id) {
			$collection = $fetcher->fetchCollection($id);
			if ($collection === null) {
				throw new \InvalidArgumentException("There is no collection \"{$id}\". Run tcms collection:list to see the ones this site has.");
			}
			$schemas[] = $collection->schema;
		}

		return new JumpStartExportOptions(
			schemaFilter: $container->get(ShareRules::class)->schemasBehind(array_values(array_unique($schemas))),
			collectionFilter: $collections,
			objectFilter: $collections,
			templateFilter: [],
			files: $files,
		);
	}

	/** @param list<string> $collections */
	private function share(InputInterface $input, OutputInterface $output, array $collections): int
	{
		$name = (string)$input->getOption('name');
		if ($name === '') {
			return $this->outputError($input, $output, 'Give the package a name with --name.');
		}

		try {
			$result = $this->totalcms->container()->get(PackageSharer::class)->share(new ShareRequest(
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

		$this->reportShare($result, $target, $output);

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

	private function reportShare(ShareResult $result, string $target, OutputInterface $output): void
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
		$output->writeln('Anyone can import it under Utilities → JumpStart, or with: tcms jumpstart:import ' . basename($target) . ' --add-only');
	}
}
