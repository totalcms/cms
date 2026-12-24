<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Data;

/**
 * A JumpStart written as a zip: the definition, and the images and files of
 * its objects beside it.
 */
final readonly class JumpStartZip
{
	/**
	 * @param string       $path  the zip, in the temp folder; the caller sends or moves it
	 * @param list<string> $notes what was left out, in sentences
	 */
	public function __construct(
		public string $path,
		public int $files,
		public int $bytes,
		public array $notes = [],
	) {
	}
}
