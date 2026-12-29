<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\JumpStart\Data\ImportReport;
use TotalCMS\Domain\JumpStart\Service\Import\AccessGroupSection;
use TotalCMS\Domain\JumpStart\Service\Import\CollectionSection;
use TotalCMS\Domain\JumpStart\Service\Import\FactorySection;
use TotalCMS\Domain\JumpStart\Service\Import\FileSection;
use TotalCMS\Domain\JumpStart\Service\Import\FileSource;
use TotalCMS\Domain\JumpStart\Service\Import\ImportRun;
use TotalCMS\Domain\JumpStart\Service\Import\JumpStartFile;
use TotalCMS\Domain\JumpStart\Service\Import\ObjectSection;
use TotalCMS\Domain\JumpStart\Service\Import\SchemaSection;
use TotalCMS\Domain\JumpStart\Service\Import\TemplateSection;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\OperationResult;
use TotalCMS\Support\PathResolver;

/**
 * Runs a JumpStart definition: schemas, collections, templates, objects,
 * the files that came with them, factory, then the page orders the
 * collections carried — in that order,
 * because each section depends on the ones before it. The sections
 * themselves live in {@see Import}.
 */
readonly class JumpStartImporter
{
	private LoggerInterface $logger;

	public function __construct(
		private SchemaSection $schemas,
		private CollectionSection $collections,
		private TemplateSection $templates,
		private ObjectSection $objects,
		private FactorySection $factory,
		private AccessGroupSection $accessGroups,
		private FileSection $files,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::JumpStartImporter);
	}

	private function demoJumpstartFile(): string
	{
		return PathResolver::packageRoot() . '/resources/jumpstart/demo.json';
	}

	/**
	 * @param string $filePath               A JumpStart JSON file, or a JumpStart zip with its images and files
	 * @param bool   $allowSystemCollections See ImportRun — pass true only for shell-trusted callers (CLI)
	 * @param bool   $limitFiles             See ImportRun — pass false only for shell-trusted callers (CLI)
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public function importFromFile(string $filePath, bool $allowSystemCollections = false, bool $limitFiles = true): OperationResult
	{
		$read = JumpStartFile::read($filePath, $limitFiles);

		return $this->importFromDefinition($read['definition'], false, $allowSystemCollections, $read['files'], $limitFiles);
	}

	/** @SuppressWarnings("PHPMD.BooleanArgumentFlag") */
	public function importDemoDefinition(bool $allowSystemCollections = false): OperationResult
	{
		return $this->importFromFile($this->demoJumpstartFile(), $allowSystemCollections);
	}

	/**
	 * Import a JumpStart definition.
	 *
	 * With `$upsert` false (the default) an object that already exists in the
	 * target collection is left untouched and logged as "skipping" — the
	 * starter-kit semantics `tcms jumpstart:import` and the public
	 * `POST /api/import/jumpstart` endpoint need, where the operator's edits
	 * must not be trampled by a re-run.
	 *
	 * With `$upsert` true (sync push / sync pull) the payload is
	 * authoritative and existing objects are overwritten, so a push from a
	 * local environment lands a true mirror on the remote.
	 *
	 * `$files` is where the definition's `files` list is read from: the zip
	 * or the folder the definition came in. Without one the list is reported
	 * and skipped, since a definition on its own carries no binaries.
	 *
	 * @param array<string,mixed> $definition
	 * @param bool                $allowSystemCollections See ImportRun — true only for super-admin/shell-trusted callers
	 * @param bool                $limitFiles             See ImportRun — false only for shell-trusted callers
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public function importFromDefinition(array $definition, bool $upsert = false, bool $allowSystemCollections = false, ?FileSource $files = null, bool $limitFiles = true): OperationResult
	{
		$run = new ImportRun(new ImportReport($this->logger), $upsert, $allowSystemCollections, $files, $limitFiles);

		// Room for image generation: five minutes. A command-line import that
		// brings a whole site's files is not held to it.
		set_time_limit($limitFiles ? 300 : 0);

		$this->logger->info('Starting jumpstart import', [
			'name'    => $definition['name'] ?? 'Unknown',
			'version' => $definition['version'] ?? 'Unknown',
			'upsert'  => $upsert,
		]);

		// First: collections (groups, registrationGroups), pages and users
		// that name a group expect to find it.
		if (isset($definition['accessGroups']) && is_array($definition['accessGroups'])) {
			$this->accessGroups->import($definition['accessGroups'], $run);
		}
		if (isset($definition['schemas'])) {
			$this->schemas->import($definition['schemas'], $run);
		}
		if (isset($definition['collections'])) {
			$this->collections->import($definition['collections'], $run);
		}
		if (isset($definition['templates'])) {
			$this->templates->import($definition['templates'], $run);
		}
		try {
			if (isset($definition['objects'])) {
				$this->objects->import($definition['objects'], $run);
			}
			if (isset($definition['files']) && is_array($definition['files'])) {
				$this->files->import($definition['files'], $run);
			}
		} finally {
			// Once per collection, after its files: the index and the
			// listeners see the objects whole.
			$this->objects->complete($run);
		}
		if (isset($definition['factory'])) {
			$this->factory->import($definition['factory'], $run);
		}
		// Last, and deliberately so: the order arrived with the collection
		// settings but can only be applied once the pages it arranges exist.
		$this->collections->applyPendingPageOrder($run);

		$data = $run->report->toData();

		return $run->report->hasErrors()
			? OperationResult::failure('Import completed with errors', null, $data)
			: OperationResult::success('Import completed successfully', $data);
	}
}
