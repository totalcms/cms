<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service\Import;

use TotalCMS\Domain\JumpStart\Data\FileEntry;

/**
 * The files of a JumpStart that sits in a folder: `jumpstart.json` with a
 * `files/` folder beside it, as a starter or an unpacked theme has.
 *
 * Only a caller that knows the folder belongs to the JumpStart should build
 * one. A definition somebody downloaded into a folder of other things could
 * otherwise attach whatever lies in that folder's `files/` to an object the
 * public can read.
 */
final readonly class DirectoryFileSource implements FileSource
{
	public function __construct(private string $directory)
	{
	}

	#[\Override]
	public function size(string $path): ?int
	{
		$file = $this->resolve($path);
		$size = $file !== null ? filesize($file) : false;

		return $size === false ? null : $size;
	}

	#[\Override]
	public function copyTo(string $path, string $target): bool
	{
		$file = $this->resolve($path);

		return $file !== null && copy($file, $target);
	}

	/** The real path of a regular file inside the folder; null for a link, a folder, or anything that leads outside. */
	private function resolve(string $path): ?string
	{
		$base = realpath($this->directory);
		if ($base === false || !FileEntry::isSafePath($path)) {
			return null;
		}

		$file = $base . '/' . $path;
		if (is_link($file) || !is_file($file)) {
			return null;
		}

		$real = realpath($file);

		return $real !== false && str_starts_with($real, $base . '/') ? $real : null;
	}
}
