<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin\Utils;

use Psr\Http\Message\UploadedFileInterface;
use TotalCMS\Domain\Extension\Service\Install\UploadLimit;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Repository\PackageStaging;

/**
 * Takes the file a review form uploaded and puts it where it waits for its
 * review. The JumpStart page and the Package Installer both start here.
 */
final readonly class UploadedPackage
{
	public function __construct(private PackageStaging $staging)
	{
	}

	/**
	 * @param string $command the command that takes a file too big to upload, e.g. `tcms package:install`
	 *
	 * @throws PackageException
	 *
	 * @return string where the file now is
	 */
	public function receive(UploadedFileInterface $file, string $command): string
	{
		if ($file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE) {
			$limit = UploadLimit::describe();

			throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf(
				'The file exceeds this server\'s upload limit%s. Copy it to the server and run "%s" there, which has no limit.',
				$limit !== '' ? " of {$limit}" : '',
				$command,
			));
		}
		if ($file->getError() !== UPLOAD_ERR_OK) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf('The upload failed. Try again, or use "%s".', $command));
		}

		$path = $this->staging->incomingPath();
		$file->moveTo($path);

		return $path;
	}

	public static function sent(?UploadedFileInterface $file): bool
	{
		return $file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE;
	}
}
