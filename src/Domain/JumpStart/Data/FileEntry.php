<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Data;

use TotalCMS\Infrastructure\Filesystem\PathUtils;

/**
 * One line of a JumpStart's `files` list: a file that travels beside the
 * definition, and the image, file, gallery or depot field it belongs on.
 *
 *     {"collection": "drinks", "id": "latte", "property": "image",
 *      "file": "files/drinks/latte.jpg", "meta": {"alt": "A latte"}}
 *
 * `file` is where the file sits, counted from the folder that holds
 * `jumpstart.json`, and always under `files/`: nothing else beside the
 * definition can be named, so a list cannot reach a file it was not given.
 * `folder` puts a depot's file in a folder. `child` names the field inside a
 * card (`image`) or a deck item (`item-id/image`) when `property` is the card
 * or the deck. `meta` holds the descriptive keys an edit in the admin could
 * set: alt text, a credit, tags.
 */
final readonly class FileEntry
{
	public const string FOLDER = 'files/';

	/** @param array<string,mixed> $meta */
	private function __construct(
		public string $collection,
		public string $id,
		public string $property,
		public string $file,
		public ?string $subpath,
		public array $meta,
	) {
	}

	/**
	 * @param array<mixed> $entry
	 *
	 * @throws \InvalidArgumentException naming what is wrong with the entry
	 */
	public static function fromArray(array $entry): self
	{
		$text = static fn (string $key): string => is_string($entry[$key] ?? null) ? trim($entry[$key]) : '';

		$collection = $text('collection');
		$id         = $text('id');
		$property   = $text('property');
		$file       = $text('file');
		if ($collection === '' || $id === '' || $property === '') {
			throw new \InvalidArgumentException('a file needs a collection, an id and a property');
		}
		if (!self::isSafePath($file)) {
			throw new \InvalidArgumentException(sprintf('"%s" is not a file under %s', $file, self::FOLDER));
		}

		$subpath = $text('folder') !== '' ? $text('folder') : $text('child');
		$subpath = PathUtils::sanitizeSubpath($subpath);
		$meta    = $entry['meta'] ?? [];

		/** @var array<string,mixed> $meta */
		$meta = is_array($meta) && !array_is_list($meta) ? $meta : [];

		return new self($collection, $id, $property, $file, $subpath === '' ? null : $subpath, $meta);
	}

	/**
	 * A path under `files/` that stays there: forward slashes only, no `..`,
	 * no empty segment, and a file name at the end.
	 */
	public static function isSafePath(string $path): bool
	{
		if (!str_starts_with($path, self::FOLDER) || str_ends_with($path, '/') || str_contains($path, '\\') || str_contains($path, "\0")) {
			return false;
		}

		foreach (explode('/', $path) as $segment) {
			if ($segment === '' || $segment === '.' || $segment === '..') {
				return false;
			}
		}

		return true;
	}

	/** The file's own name, as it will be stored (after the usual cleaning). */
	public function name(): string
	{
		return basename($this->file);
	}

	/** `collection/id/property`, for a report line. */
	public function label(): string
	{
		return $this->collection . '/' . $this->id . '/' . $this->property;
	}

	public function objectKey(): string
	{
		return $this->collection . '/' . $this->id;
	}
}
