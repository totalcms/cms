<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Export\Service;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\JumpStart\Data\JumpStartData;
use TotalCMS\Domain\JumpStart\Data\JumpStartExportOptions;
use TotalCMS\Domain\JumpStart\Service\Export\FileLimitException;
use TotalCMS\Domain\JumpStart\Service\Export\FilePacker;
use TotalCMS\Domain\JumpStart\Service\Export\JumpStartArchive;
use TotalCMS\Domain\JumpStart\Service\JumpStartExporter;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Export\Data\ExportRequest;
use TotalCMS\Domain\Package\Export\Data\ExportResult;
use TotalCMS\Domain\Package\Export\Data\ShareRequest;
use TotalCMS\Domain\Package\Install\Repository\PackageStaging;
use TotalCMS\Support\Config;

/**
 * Builds the file the JumpStart page's export form asked for.
 *
 * One form, two kinds of file. An export for yourself is a JumpStart: the
 * collections as they are set up here, access rules and access groups
 * included, and templates when asked. An export that is safe to share is a
 * package anyone can install, held to {@see ShareRules}. Both take their
 * content a collection at a time, and neither carries a password or secret.
 */
final readonly class JumpStartExportBuilder
{
	public function __construct(
		private JumpStartExporter $exporter,
		private JumpStartArchive $archive,
		private PackageSharer $sharer,
		private ShareRules $rules,
		private CollectionFetcher $collections,
		private PackageStaging $staging,
		private Config $config,
	) {
	}

	/**
	 * @throws PackageException when the request cannot be exported as it stands
	 */
	public function build(ExportRequest $request): ExportResult
	{
		if ($request->isEmpty()) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'Choose at least one collection, schema or template to export.');
		}

		return $request->share ? $this->share($request) : $this->own($request);
	}

	/** @throws PackageException */
	private function share(ExportRequest $request): ExportResult
	{
		$result = $this->sharer->share(new ShareRequest(
			$request->name,
			array_keys($request->choices),
			description: $request->description,
			version: $request->version,
			id: $request->id,
			choices: $request->choices,
			schemas: $request->schemas,
		));

		return new ExportResult($result->path, $result->filename, [
			'Schemas'                => count($result->schemas),
			'Collections'            => $result->collections,
			'Objects'                => $result->objects,
			'Sample objects ordered' => $result->samples,
			'Images and files'       => $result->files,
		], (int)filesize($result->path), $result->notes, true);
	}

	/** @throws PackageException */
	private function own(ExportRequest $request): ExportResult
	{
		$this->exporter->setMetadata($request->name, $request->description);

		$data = $this->exporter->exportCurrentData($this->options($request));

		$slug  = $this->config->displaySlug();
		$name  = sprintf('%s-%s', $slug !== '' ? "{$slug}-jumpstart" : 'jumpstart-export', date('Ymd-His'));
		$notes = [];

		if ($this->wantsFiles($request)) {
			try {
				$zip = $this->archive->write($data);
			} catch (FileLimitException) {
				throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf(
					'This export has more images and files than the admin can pack (%s). Take the files of fewer collections, or run "tcms jumpstart:export --files" on the server, which has no limit.',
					FilePacker::limits(),
				));
			}
			[$path, $filename, $files, $notes] = [$zip->path, "{$name}.zip", $zip->files, $zip->notes];
		} else {
			[$path, $filename, $files] = [$this->json($data), "{$name}.json", 0];
		}

		return new ExportResult($path, $filename, [
			'Schemas'                => count($data->schemas),
			'Collections'            => count($data->collections['reserved']) + count($data->collections['custom']),
			'Objects'                => count($data->objects),
			'Sample objects ordered' => array_sum(array_map(static fn (array $entry): int => (int)($entry['count'] ?? 1), $data->factory)),
			'Images and files'       => $files,
			'Templates'              => count($data->templates),
			'Access groups'          => count($data->accessGroups),
		], (int)filesize($path), $notes);
	}

	/**
	 * What an export for yourself takes: the chosen collections as they are
	 * set up here, the schemas behind them, the content each choice asks for
	 * and the templates named. The export page and `tcms jumpstart:export`
	 * both ask here, so they bring the same schemas and refuse the same
	 * collection.
	 *
	 * @throws PackageException for a collection the site does not have
	 */
	public function options(ExportRequest $request): JumpStartExportOptions
	{
		$ids = array_keys($request->choices);

		return new JumpStartExportOptions(
			schemaFilter: $this->schemasFor($ids, $request->schemas),
			collectionFilter: $ids,
			objectFilter: [],
			templateFilter: $request->templates,
			// An empty map would mean "no choices given": every collection, all objects.
			choices: $request->choices,
		);
	}

	/**
	 * The schemas of the chosen collections, with the ones those inherit
	 * from and build their cards and decks of, and any that were asked for
	 * on top.
	 *
	 * @param list<string> $collectionIds
	 * @param list<string> $extra
	 *
	 * @throws PackageException
	 *
	 * @return list<string>
	 */
	private function schemasFor(array $collectionIds, array $extra): array
	{
		$schemas = $extra;
		foreach ($collectionIds as $id) {
			$collection = $this->collections->fetchCollection($id);
			if (!$collection instanceof CollectionData) {
				throw PackageException::of(PackageException::INVALID_PACKAGE, "There is no collection \"{$id}\".");
			}
			$schemas[] = $collection->schema;
		}

		return $this->rules->schemasBehind(array_values(array_unique($schemas)));
	}

	private function wantsFiles(ExportRequest $request): bool
	{
		foreach ($request->choices as $choice) {
			if ($choice->bringsFiles()) {
				return true;
			}
		}

		return false;
	}

	/** @throws PackageException */
	private function json(JumpStartData $data): string
	{
		$path   = $this->staging->incomingPath();
		$handle = fopen($path, 'w');
		if ($handle === false) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'The export could not be written: the temp folder is not writable.');
		}
		$data->streamJsonToFile($handle);
		fclose($handle);

		return $path;
	}
}
