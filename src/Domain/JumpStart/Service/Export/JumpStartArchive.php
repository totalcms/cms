<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service\Export;

use TotalCMS\Domain\Export\Service\ZipBuilder;
use TotalCMS\Domain\JumpStart\Data\JumpStartData;
use TotalCMS\Domain\JumpStart\Data\JumpStartZip;
use TotalCMS\Domain\JumpStart\Data\PackedFiles;
use TotalCMS\Domain\JumpStart\Service\Import\JumpStartFile;

/**
 * Write a JumpStart export as a zip: `jumpstart.json`, and under `files/`
 * the images and files of its objects. It is the file a JumpStart import
 * and the Packages page both read.
 *
 * The export has to have been run with files
 * ({@see \TotalCMS\Domain\JumpStart\Data\JumpStartExportOptions::$files}):
 * the files an object owns are found while it is exported.
 */
final readonly class JumpStartArchive
{
	public function __construct(
		private FilePacker $packer,
	) {
	}

	/**
	 * @param bool $limited hold the files to what an import in the admin accepts
	 *
	 * @throws FileLimitException when `$limited` and the files are more, or larger, than that
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") The limit is the caller's one choice here.
	 */
	public function write(JumpStartData $data, bool $limited = true): JumpStartZip
	{
		$zip  = ZipBuilder::temp('jumpstart');
		$json = $zip->path() . '.json';

		try {
			$packed      = $this->packer->pack($data->media, $zip, $limited);
			$data->files = $packed->entries;

			// Streamed to a file of its own: a site's worth of objects is
			// not held in memory twice, and the zip reads it when it closes.
			$handle = fopen($json, 'wb');
			if ($handle === false) {
				throw new \RuntimeException('The temp folder cannot be written.');
			}
			$data->streamJsonToFile($handle);
			fclose($handle);

			$zip->addFile($json, JumpStartFile::DEFINITION);
			$path = $zip->close();
		} catch (\Throwable $e) {
			$zip->discard();

			throw $e;
		} finally {
			if (is_file($json)) {
				unlink($json);
			}
		}

		$notes = $packed->notes();
		if ($data->protectedMedia > 0) {
			$notes[] = sprintf('%s left out: a password cannot travel, and without it the file would arrive unlocked.', PackedFiles::countOf($data->protectedMedia, 'password-protected file was', 'password-protected files were'));
		}

		return new JumpStartZip($path, count($packed->entries), $packed->bytes, $notes);
	}
}
