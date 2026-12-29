<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Export\Data;

/**
 * An export that was built: the file, and what went into it.
 */
final readonly class ExportResult
{
	/**
	 * @param string             $path     the file, in the temp folder; the caller sends or keeps it
	 * @param array<string,int>  $counts   what went in, by label, in the order to show it
	 * @param list<string>       $notes    what was left out, in sentences
	 * @param bool               $share    whether the file is a package anyone can install
	 */
	public function __construct(
		public string $path,
		public string $filename,
		public array $counts,
		public int $bytes,
		public array $notes = [],
		public bool $share = false,
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'file'   => $this->filename,
			'counts' => $this->counts,
			'bytes'  => $this->bytes,
			'notes'  => $this->notes,
			'share'  => $this->share,
		];
	}
}
