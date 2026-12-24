<?php

declare(strict_types=1);

namespace TotalCMS\Action\Export;

use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpBadRequestException;
use TotalCMS\Domain\Admin\Form\SelectionFilter;
use TotalCMS\Domain\JumpStart\Data\JumpStartData;
use TotalCMS\Domain\JumpStart\Data\JumpStartExportOptions;
use TotalCMS\Domain\JumpStart\Service\Export\FileLimitException;
use TotalCMS\Domain\JumpStart\Service\Export\FilePacker;
use TotalCMS\Domain\JumpStart\Service\Export\JumpStartArchive;
use TotalCMS\Domain\JumpStart\Service\JumpStartExporter;
use TotalCMS\Support\Config;

readonly class ExportJumpStartAction
{
	public function __construct(
		private JumpStartExporter $jumpStartExporter,
		private Config $config,
		private JumpStartArchive $archive,
	) {
	}

	/** @SuppressWarnings("PHPMD.ErrorControlOperator") */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$queryParams = $request->getQueryParams();
		$name        = $queryParams['name'] ?? '';
		$description = $queryParams['description'] ?? '';

		$this->jumpStartExporter->setMetadata($name, $description);

		// Selective export mode for CLI push/pull
		$mode  = $queryParams['mode'] ?? 'full';
		$files = false;

		if ($mode === 'sync') {
			$jumpStartData = $this->jumpStartExporter->exportSyncData();
		} elseif (!isset($queryParams['configured'])) {
			$jumpStartData = $this->jumpStartExporter->exportCurrentData(); // back-compat full export
		} else {
			$include          = SelectionFilter::ticked($queryParams, 'include');
			$collectionFilter = SelectionFilter::ticked($queryParams, 'collections');
			// Images and files belong to objects: without the objects there is nothing to put them on.
			$files = in_array('files', $include, true) && in_array('objects', $include, true);

			$jumpStartData = $this->jumpStartExporter->exportCurrentData(new JumpStartExportOptions(
				schemaFilter: SelectionFilter::ticked($queryParams, 'schemas'),
				collectionFilter: $collectionFilter,
				objectFilter: in_array('objects', $include, true) ? $collectionFilter : [],
				templateFilter: in_array('templates', $include, true) ? null : [],
				files: $files,
			));
		}

		$date = date('Ymd-His');

		// Set response headers for the download. Default to the site's
		// slugified display name (e.g. `joes-bistro-jumpstart-...`); an
		// explicit `?name=` override still wins.
		if ($name === '') {
			$slug     = $this->config->displaySlug();
			$filename = $slug !== ''
				? sprintf('%s-jumpstart-%s', $slug, $date)
				: sprintf('jumpstart-export-%s', $date);
		} else {
			$filename = sprintf('jumpstart-%s-%s', preg_replace('/[^a-zA-Z0-9-_]/', '-', strtolower((string)$name)), $date);
		}

		if ($files) {
			return $this->zip($request, $response, $jumpStartData, $filename . '.zip');
		}
		$filename .= '.json';

		$response = $response->withHeader('Content-Type', 'application/json')
			->withHeader('Content-Disposition', sprintf('attachment; filename="%s"', $filename));

		// Use streaming to avoid memory exhaustion with large datasets
		// php://temp is used as fallback since some hosts disable tmpfile().
		// On PHP 8 a disabled function throws "Call to undefined function",
		// which @ cannot suppress — function_exists() reports it as missing.
		$tempFile = \function_exists('tmpfile') ? @\tmpfile() : false;
		if ($tempFile === false) {
			$tempFile = \fopen('php://temp', 'r+');
		}
		if ($tempFile === false) {
			throw new \RuntimeException('Failed to create temporary file for export');
		}

		$jumpStartData->streamJsonToFile($tempFile);
		\rewind($tempFile);

		return $response->withBody(Stream::create($tempFile));
	}

	/**
	 * The export with its images and files, as a zip. Held to what an import
	 * in the admin accepts, so a file this page hands out is one that page
	 * can take back; the command line has no such limit.
	 */
	private function zip(ServerRequestInterface $request, ResponseInterface $response, JumpStartData $data, string $filename): ResponseInterface
	{
		try {
			$zip = $this->archive->write($data);
		} catch (FileLimitException) {
			throw new HttpBadRequestException($request, sprintf(
				'This export has more images and files than the admin can pack (%s). Export fewer collections, or run "tcms jumpstart:export --files" on the server, which has no limit.',
				FilePacker::limits(),
			));
		}

		$handle = fopen($zip->path, 'r');
		if ($handle === false) {
			throw new \RuntimeException('Failed to read the export that was just written');
		}
		$size = (int)filesize($zip->path);
		// The open handle keeps the file readable until the response is sent.
		unlink($zip->path);

		return $response
			->withHeader('Content-Type', 'application/zip')
			->withHeader('Content-Disposition', sprintf('attachment; filename="%s"', $filename))
			->withHeader('Content-Length', (string)$size)
			->withBody(Stream::create($handle));
	}
}
