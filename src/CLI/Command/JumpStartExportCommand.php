<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Domain\JumpStart\Data\JumpStartData;
use TotalCMS\Domain\JumpStart\Data\JumpStartExportOptions;
use TotalCMS\Domain\JumpStart\Data\JumpStartZip;
use TotalCMS\Domain\JumpStart\Service\Export\JumpStartArchive;

class JumpStartExportCommand extends BaseCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('jumpstart:export')
			->setDescription('Export site data as a JumpStart file')
			->addOption('name', null, InputOption::VALUE_REQUIRED, 'Name for the export', '')
			->addOption('description', null, InputOption::VALUE_REQUIRED, 'Description for the export', '')
			->addOption('files', null, InputOption::VALUE_NONE, 'Also export the images and files of the objects. Writes a zip.')
			->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Output file path');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$name        = (string)$input->getOption('name');
		$description = (string)$input->getOption('description');
		$outputFile  = $input->getOption('output');
		$files       = (bool)$input->getOption('files');

		$exporter = $this->totalcms->jumpStartExporter();
		$exporter->setMetadata($name, $description);

		if (!$this->isJson($input)) {
			$output->writeln('Exporting JumpStart data...');
		}

		$jumpstart = $files ? $exporter->exportCurrentData(new JumpStartExportOptions(files: true)) : $exporter->exportCurrentData();

		// Default filename if not specified
		if (!is_string($outputFile) || $outputFile === '') {
			$date       = date('Ymd-His');
			$slug       = $name !== '' ? preg_replace('/[^a-zA-Z0-9-_]/', '-', strtolower($name)) : 'export';
			$outputFile = "jumpstart-{$slug}-{$date}." . ($files ? 'zip' : 'json');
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

		if ($this->isJson($input)) {
			$output->writeln((string)json_encode([
				'success'     => true,
				'file'        => $outputFile,
				'schemas'     => count($jumpstart->schemas),
				'collections' => count($jumpstart->collections['reserved']) + count($jumpstart->collections['custom']),
				'objects'     => count($jumpstart->objects),
				'templates'   => count($jumpstart->templates),
			] + ($zip instanceof JumpStartZip ? ['files' => $zip->files, 'bytes' => $zip->bytes, 'notes' => $zip->notes] : []), JSON_PRETTY_PRINT));

			return Command::SUCCESS;
		}

		$output->writeln("<info>JumpStart exported to {$outputFile}</info>");
		$output->writeln('  Schemas:     ' . count($jumpstart->schemas));
		$output->writeln('  Collections: ' . (count($jumpstart->collections['reserved']) + count($jumpstart->collections['custom'])));
		$output->writeln('  Objects:     ' . count($jumpstart->objects));
		$output->writeln('  Templates:   ' . count($jumpstart->templates));
		if ($zip instanceof JumpStartZip) {
			$output->writeln(sprintf('  Files:       %s (%s MB)', number_format($zip->files), number_format($zip->bytes / 1048576, 1)));
			foreach ($zip->notes as $note) {
				$output->writeln("  <comment>{$note}</comment>");
			}
		}

		return Command::SUCCESS;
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
}
