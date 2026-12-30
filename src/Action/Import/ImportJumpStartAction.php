<?php

declare(strict_types=1);

namespace TotalCMS\Action\Import;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Exception\HttpBadRequestException;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Service\ApiKeyGrants;
use TotalCMS\Domain\Auth\Access\Service\AccessManager;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Service\Import\JumpStartFile;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Infrastructure\Filesystem\UntrustedZip;
use TotalCMS\Renderer\JsonRenderer;

readonly class ImportJumpStartAction
{
	public function __construct(
		private JumpStartImporter $jumpStartImporter,
		private JsonRenderer $renderer,
		private AccessManager $accessManager,
	) {
	}

	/**
	 * What runs code (the `automations` collection), access groups and admin
	 * accounts need a super admin's authority: their session, or an API key
	 * with every endpoint and every method. Only a super admin can make a
	 * key, and that one is the operator's admin key everywhere else. A key
	 * limited to some endpoints or methods imports without it, as a
	 * signed-in user who is not a super admin would.
	 */
	private function trust(ServerRequestInterface $request): ImportTrust
	{
		if ($this->accessManager->sessionIsSuperAdmin()) {
			return ImportTrust::Code;
		}

		$apiKey = $request->getAttribute('apiKey');

		return $request->getAttribute('authMethod') === 'apikey'
			&& $apiKey instanceof ApiKeyData
			&& ApiKeyGrants::isUnlimited($apiKey)
			? ImportTrust::Code
			: ImportTrust::None;
	}

	/**
	 * Import a JumpStart: an uploaded JSON file, an uploaded zip with its
	 * images and files, or a JSON request body.
	 */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$params = $request->getQueryParams();

		if (isset($params['demo']) && $params['demo'] === 'true') {
			return $this->importDemoDefinition($request, $response);
		}

		// Two callers use this endpoint with different bodies:
		//   1. Admin UI's JumpStart Import form posts multipart/form-data with
		//      a `jumpstart` file field (browser file picker).
		//   2. Server-to-server callers (SyncService push, future CLI flows)
		//      POST a raw JSON body with Content-Type: application/json.
		// Dispatch by Content-Type so both shapes share the same route.
		$contentType = strtolower($request->getHeaderLine('Content-Type'));
		if (str_contains($contentType, 'application/json')) {
			return $this->importFromJsonBody($request, $response);
		}

		return $this->importFromUploadedFile($request, $response);
	}

	private function importFromJsonBody(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$body = (string)$request->getBody();
		if ($body === '') {
			throw new HttpBadRequestException($request, 'Empty request body');
		}

		try {
			$definition = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw new HttpBadRequestException($request, 'Invalid JSON: ' . $e->getMessage());
		}

		if (!is_array($definition)) {
			throw new HttpBadRequestException($request, 'JSON root must be an object');
		}

		$result = $this->jumpStartImporter->importFromDefinition($definition, false, $this->trust($request));

		return $this->renderer->json($response, $result->toArray());
	}

	private function importDemoDefinition(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$result = $this->jumpStartImporter->importDemoDefinition($this->trust($request));

		return $this->renderer->json($response, $result->toArray());
	}

	private function importFromUploadedFile(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		/** @var UploadedFileInterface[] $files */
		$files = $request->getUploadedFiles();

		if (!isset($files['jumpstart']) || $files['jumpstart']->getError() !== UPLOAD_ERR_OK) {
			throw new HttpBadRequestException($request, 'Upload failed');
		}

		if ($this->looksLikeZip($files['jumpstart'])) {
			return $this->importFromUploadedZip($request, $response, $files['jumpstart']);
		}

		// Read the uploaded JSON file
		$jsonContent = (string)$files['jumpstart']->getStream();

		try {
			$definition = json_decode($jsonContent, true);
			if (!is_array($definition)) {
				throw new HttpBadRequestException($request, 'Invalid JSON format');
			}
		} catch (\JsonException $e) {
			throw new HttpBadRequestException($request, 'Invalid JSON: ' . $e->getMessage());
		}

		// Import using JumpstartImporter
		$result = $this->jumpStartImporter->importFromDefinition($definition, false, $this->trust($request));

		return $this->renderer->json($response, $result->toArray());
	}

	/**
	 * By the first bytes of the upload, the test every JumpStart reader uses,
	 * read from the stream so a JSON upload is never moved to disk to find out.
	 */
	private function looksLikeZip(UploadedFileInterface $file): bool
	{
		$stream = $file->getStream();
		$start  = $stream->read(4);
		$stream->rewind();

		return UntrustedZip::startsAsZip($start);
	}

	/**
	 * A JumpStart zip: the definition, and the images and files of its
	 * objects beside it. The zip is kept only for as long as the import runs.
	 */
	private function importFromUploadedZip(ServerRequestInterface $request, ResponseInterface $response, UploadedFileInterface $file): ResponseInterface
	{
		$path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jumpstart-upload-' . bin2hex(random_bytes(8)) . '.zip';
		$file->moveTo($path);

		try {
			try {
				$read = JumpStartFile::read($path);
			} catch (\RuntimeException $e) {
				throw new HttpBadRequestException($request, $e->getMessage());
			}

			$result = $this->jumpStartImporter->importFromDefinition($read['definition'], false, $this->trust($request), $read['files']);
			// Let go of the zip before it is deleted.
			unset($read);
		} finally {
			if (is_file($path)) {
				unlink($path);
			}
		}

		return $this->renderer->json($response, $result->toArray());
	}
}
