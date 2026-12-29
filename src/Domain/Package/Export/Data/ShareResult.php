<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Export\Data;

use TotalCMS\Domain\Package\Install\Data\PackageManifest;

/**
 * A share that was built: the package file, and what went into it.
 */
final readonly class ShareResult
{
	/**
	 * @param string       $path     the package zip, in the temp folder; the caller sends it and deletes it
	 * @param list<string> $schemas  the schemas that followed the collections
	 * @param list<string> $notes    what was left out, in sentences
	 */
	public function __construct(
		public string $path,
		public string $filename,
		public PackageManifest $manifest,
		public array $schemas,
		public int $collections,
		public int $objects,
		public int $files,
		public int $bytes,
		public array $notes = [],
		public int $samples = 0,
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'file'        => $this->filename,
			'package'     => $this->manifest->toArray(),
			'schemas'     => $this->schemas,
			'collections' => $this->collections,
			'objects'     => $this->objects,
			'files'       => $this->files,
			'bytes'       => $this->bytes,
			'notes'       => $this->notes,
		];
	}
}
