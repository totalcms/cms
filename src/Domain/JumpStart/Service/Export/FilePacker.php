<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service\Export;

use TotalCMS\Domain\Export\Service\ZipBuilder;
use TotalCMS\Domain\JumpStart\Data\ExportFile;
use TotalCMS\Domain\JumpStart\Data\PackedFiles;
use TotalCMS\Domain\JumpStart\Service\Import\FileSection;
use TotalCMS\Domain\Security\Upload\FileUploadValidator;
use TotalCMS\Support\Config;

/**
 * Put the images and files of an export in its zip, under `files/`, and
 * build the `files` list that puts each back on its field.
 *
 * A file an object names but the disk does not have is left out and
 * counted, and so is one of a kind the site refuses as an upload: the
 * import would refuse it too.
 */
final readonly class FilePacker
{
	public function __construct(
		private FileUploadValidator $validator,
		private Config $config,
	) {
	}

	/** What a limited zip may hold, in words: "2,000 files, 500 MB". */
	public static function limits(): string
	{
		return sprintf('%s files, %d MB', number_format(FileSection::MAX_FILES), intdiv(FileSection::MAX_BYTES, 1024 * 1024));
	}

	/**
	 * @param list<ExportFile> $files
	 * @param bool             $limited hold the files to what an import in the admin accepts
	 *                                  ({@see FileSection}); the command line imports without that limit
	 *
	 * @throws FileLimitException when `$limited` and the files are more, or larger, than that
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") The limit is the caller's one choice here.
	 */
	public function pack(array $files, ZipBuilder $zip, bool $limited = true): PackedFiles
	{
		$entries = [];
		$seen    = [];
		$bytes   = 0;
		$missing = 0;
		$refused = 0;

		foreach ($files as $file) {
			$source = rtrim($this->config->datadir, '/') . '/' . $file->source;
			$path   = $file->path();
			if (isset($seen[$path])) {
				continue;
			}
			if (!is_file($source)) {
				$missing++;

				continue;
			}
			if (!$this->validator->validateFilename($file->name)['valid']) {
				$refused++;

				continue;
			}

			$bytes += (int)filesize($source);
			if ($limited && (count($entries) >= FileSection::MAX_FILES || $bytes > FileSection::MAX_BYTES)) {
				throw new FileLimitException('more than ' . self::limits());
			}

			$seen[$path] = true;
			$zip->addFile($source, $path);
			$entries[] = $file->toEntry();
		}

		return new PackedFiles($entries, $bytes, $missing, $refused);
	}
}
