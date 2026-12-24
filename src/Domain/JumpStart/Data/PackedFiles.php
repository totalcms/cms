<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Data;

/**
 * The images and files that went into a JumpStart zip, and the ones that
 * did not.
 */
final readonly class PackedFiles
{
	/**
	 * @param list<array<string,mixed>> $entries the definition's `files` list
	 * @param int                       $bytes   what the files add up to
	 * @param int                       $missing files an object names that are not on disk
	 * @param int                       $refused files of a kind the site would not take as an upload
	 */
	public function __construct(
		public array $entries = [],
		public int $bytes = 0,
		public int $missing = 0,
		public int $refused = 0,
	) {
	}

	/** @return list<string> what was left out, in sentences */
	public function notes(): array
	{
		$notes = [];
		if ($this->missing > 0) {
			$notes[] = sprintf('%s not on disk and left out.', self::countOf($this->missing, 'file was', 'files were'));
		}
		if ($this->refused > 0) {
			$notes[] = sprintf('%s left out: a JumpStart cannot carry scripts or programs.', self::countOf($this->refused, 'file was', 'files were'));
		}

		return $notes;
	}

	public static function countOf(int $count, string $one, string $many): string
	{
		return number_format($count) . ' ' . ($count === 1 ? $one : $many);
	}
}
