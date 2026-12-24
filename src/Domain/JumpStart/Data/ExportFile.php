<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Data;

/**
 * One image or file a JumpStart zip would carry: where it is stored on this
 * site, and the line of the JumpStart's `files` list that puts it back.
 */
final readonly class ExportFile
{
	/**
	 * @param string              $source   the stored file, counted from the data folder
	 * @param string              $property the field it is on; the card or deck when it sits inside one
	 * @param string              $folder   a depot's folder
	 * @param string              $child    the field inside a card (`image`) or a deck item (`item-id/image`)
	 * @param array<string,mixed> $meta     alt text, tags, a credit
	 */
	public function __construct(
		public string $source,
		public string $collection,
		public string $id,
		public string $property,
		public string $name,
		public string $folder = '',
		public string $child = '',
		public array $meta = [],
	) {
	}

	/** Where the file sits in the zip: a path of its own under `files/`. */
	public function path(): string
	{
		$parts = array_filter([$this->collection, $this->id, $this->property, $this->child, $this->folder], static fn (string $part): bool => $part !== '');

		return 'files/' . implode('/', $parts) . '/' . $this->name;
	}

	/** @return array<string,mixed> the entry of the `files` list */
	public function toEntry(): array
	{
		$entry = [
			'collection' => $this->collection,
			'id'         => $this->id,
			'property'   => $this->property,
			'file'       => $this->path(),
		];
		if ($this->folder !== '') {
			$entry['folder'] = $this->folder;
		}
		if ($this->child !== '') {
			$entry['child'] = $this->child;
		}
		if ($this->meta !== []) {
			$entry['meta'] = $this->meta;
		}

		return $entry;
	}
}
