<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service\Import;

use TotalCMS\Domain\JumpStart\Data\FileEntry;

/**
 * The files of a JumpStart package zip. Nothing is unpacked: an entry is
 * streamed out by name, one at a time, to the path the importer chooses, so
 * an entry's own name never decides where anything is written.
 *
 * `$prefix` is the folder inside the zip that holds `jumpstart.json`
 * (`''` at the root, `kit/` when the package was zipped as a folder).
 */
final class ZipFileSource implements FileSource
{
	private ?\ZipArchive $zip = null;

	public function __construct(
		private readonly string $zipPath,
		private readonly string $prefix = '',
	) {
	}

	public function __destruct()
	{
		$this->zip?->close();
	}

	#[\Override]
	public function size(string $path): ?int
	{
		if (!FileEntry::isSafePath($path)) {
			return null;
		}

		$stat = $this->zip()?->statName($this->prefix . $path);
		if (!is_array($stat) || str_ends_with((string)$stat['name'], '/')) {
			return null;
		}

		return (int)$stat['size'];
	}

	#[\Override]
	public function copyTo(string $path, string $target): bool
	{
		$size = $this->size($path);
		if ($size === null) {
			return false;
		}

		$in  = $this->zip()?->getStream($this->prefix . $path);
		$out = is_resource($in) ? fopen($target, 'wb') : false;
		if (!is_resource($in) || !is_resource($out)) {
			return false;
		}

		// One byte past the size the zip declared: an entry that unpacks to
		// more than it said is a damaged or a crafted zip, and is refused.
		$written = stream_copy_to_stream($in, $out, $size + 1);
		fclose($in);
		fclose($out);

		if ($written !== $size) {
			@unlink($target);

			return false;
		}

		return true;
	}

	private function zip(): ?\ZipArchive
	{
		if ($this->zip instanceof \ZipArchive) {
			return $this->zip;
		}

		$zip = new \ZipArchive();
		if ($zip->open($this->zipPath, \ZipArchive::RDONLY) !== true) {
			return null;
		}

		return $this->zip = $zip;
	}
}
