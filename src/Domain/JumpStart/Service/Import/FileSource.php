<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service\Import;

/**
 * Where the files named in a JumpStart's `files` list are read from: the zip
 * the definition came in, or the folder it sits in. A definition that
 * arrives on its own (a JSON upload, a sync push) has no source, and its
 * list is reported and skipped.
 *
 * Paths are the list's own: relative to the folder holding `jumpstart.json`
 * and under `files/` ({@see \TotalCMS\Domain\JumpStart\Data\FileEntry::isSafePath()}).
 * A source answers for nothing else.
 */
interface FileSource
{
	/** The file's size in bytes, or null when the source has no such file. */
	public function size(string $path): ?int;

	/** Write a copy of the file to `$target`. False when it is not there or cannot be read. */
	public function copyTo(string $path, string $target): bool;
}
