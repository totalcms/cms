<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Stream;
use TotalCMS\Domain\Backup\Service\BackupAccess;
use TotalCMS\Domain\Backup\Service\FileBackupStore;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Renderer\ActiveContentHeaders;

/**
 * GET /admin/utils/backups/picture.
 *
 * One picture a snapshot of an object names, so the Backups page can show
 * what a restore brings back: the file in the field when it is the one named,
 * else the kept copy. Kept copies sit in `.system/backups`, which no other
 * route serves.
 *
 * The request never carries a path to read. It says which file a record
 * named (`property`, the folder under it, `name`, `size`) and the store finds
 * it, with the same checks a restore runs. The answer is the file as it is,
 * sent as the image type its extension says.
 *
 * Behind the `backups` utility grant; here the actor must also be allowed to
 * edit the object, as for its history.
 */
final readonly class BackupPictureAction
{
	public function __construct(
		private FileBackupStore $files,
		private BackupAccess $access,
		private StorageAdapterInterface $filesystem,
	) {
	}

	public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$query      = $request->getQueryParams();
		$collection = $this->text($query['collection'] ?? '');
		$id         = $this->text($query['id'] ?? '');
		$name       = $this->text($query['name'] ?? '');
		$size       = is_numeric($query['size'] ?? null) && (int)$query['size'] > 0 ? (int)$query['size'] : null;

		if (!$this->access->object($collection, $id)) {
			throw new HttpForbiddenException($request, 'You may not see this object\'s history.');
		}

		$type = FileBackupStore::pictureType($name);
		$path = $this->files->picture($collection, $id, $this->text($query['property'] ?? ''), $this->text($query['path'] ?? ''), $name, $size);
		if ($type === null || $path === null) {
			throw new HttpNotFoundException($request, 'No such picture.');
		}

		// The admin sends everything `no-store`, so no cache keeps a copy.
		return ActiveContentHeaders::apply($response, $type)
			->withHeader('Content-Type', $type)
			->withHeader('Content-Length', (string)$this->filesystem->fileSize($path))
			->withBody(new Stream($this->filesystem->readStream($path)));
	}

	private function text(mixed $value): string
	{
		return is_string($value) ? trim($value) : '';
	}
}
