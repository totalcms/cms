<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service\Export;

use TotalCMS\Domain\JumpStart\Data\ExportFile;
use TotalCMS\Domain\Property\Service\MediaMetaPolicy;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Sync\Data\SyncableCollections;
use TotalCMS\Infrastructure\Filesystem\PathUtils;

/**
 * Turn one stored object into what a JumpStart carries: its data without
 * passwords, secrets and file references, and the list of its images and
 * files. A JumpStart export and a share both go through here.
 *
 * Passwords and secrets are taken out at every depth, inside cards and decks
 * too. A file field's value is taken out as well, because the receiving site
 * builds its own when the file is stored there; the file itself is listed, so
 * a zip can bring it. A file or a depot with a password on it is left out and
 * counted: the password cannot travel, and without it the file would arrive
 * unlocked.
 */
final readonly class ObjectContent
{
	/** Image keys that describe the picture. `exif` is read again from the file where it lands. */
	private const array NOT_DESCRIPTIVE = ['exif'];

	/** The focal point of an image nobody has set one on. */
	private const array CENTER = ['x' => 50, 'y' => 50];

	/** Composites nest (a deck item can hold a card); stop well before a cyclic schemaref could loop. */
	private const int MAX_DEPTH = 4;

	public function __construct(
		private SchemaFetcher $schemas,
	) {
	}

	/**
	 * @param array<string,mixed> $data the stored object
	 *
	 * @return array{data: array<mixed>, files: list<ExportFile>, protected: int}
	 */
	public function of(string $collection, string $id, SchemaData $schema, array $data): array
	{
		$files     = [];
		$protected = 0;
		$data      = $this->clean($schema, $data, [$collection, $id], '', '', 1, $files, $protected);

		unset($data['id']);
		foreach (SyncableCollections::siteLocalFields($collection) as $field) {
			unset($data[$field]);
		}

		return ['data' => $data, 'files' => $files, 'protected' => $protected];
	}

	/**
	 * @param array<mixed>                $data
	 * @param array{0: string, 1: string} $object collection and id
	 * @param string                      $parent the top-level card or deck this level sits in; empty at the top
	 * @param string                      $path   the way from that card or deck to this level (`item-id/`)
	 * @param list<ExportFile>             $files
	 *
	 * @return array<mixed>
	 */
	private function clean(SchemaData $schema, array $data, array $object, string $parent, string $path, int $depth, array &$files, int &$protected): array
	{
		foreach ($schema->properties as $name => $property) {
			$name = (string)$name;
			$type = (string)($property['field'] ?? $property['type'] ?? '');

			if (in_array($type, SchemaData::SENSITIVE_FIELD_TYPES, true)) {
				unset($data[$name]);

				continue;
			}

			$value = $data[$name] ?? null;
			if (in_array($type, ['image', 'file', 'gallery', 'depot'], true)) {
				unset($data[$name]);
				if (is_array($value)) {
					$this->collect($type, $value, $object, $parent === '' ? $name : $parent, $parent === '' ? '' : $path . $name, $files, $protected);
				}

				continue;
			}

			if (in_array($type, ['card', 'deck'], true) && is_array($value)) {
				$data[$name] = $this->composite($type, $property, $value, $object, $parent === '' ? $name : $parent, $parent === '' ? '' : $path . $name . '/', $depth, $files, $protected);
			}
		}

		return $data;
	}

	/**
	 * @param array<string,mixed>         $property
	 * @param array<mixed>                $value
	 * @param array{0: string, 1: string} $object
	 * @param list<ExportFile>             $files
	 *
	 * @return array<mixed>
	 */
	private function composite(string $type, array $property, array $value, array $object, string $parent, string $path, int $depth, array &$files, int &$protected): array
	{
		if ($depth >= self::MAX_DEPTH) {
			return [];
		}

		$child = $this->childSchema($property);
		if (!$child instanceof SchemaData) {
			// No schema says what is inside, so there is nothing to take out.
			return $value;
		}

		if ($type === 'card') {
			return $this->clean($child, $value, $object, $parent, $path, $depth + 1, $files, $protected);
		}

		foreach ($value as $itemId => $item) {
			if (is_array($item)) {
				$value[$itemId] = $this->clean($child, $item, $object, $parent, $path . $itemId . '/', $depth + 1, $files, $protected);
			}
		}

		return $value;
	}

	/**
	 * List the files of one field.
	 *
	 * Inside a card or a deck item only an image or a file can be put back
	 * (`child` names it); a gallery or a depot in there is left behind.
	 *
	 * @param array<mixed>                $value
	 * @param array{0: string, 1: string} $object
	 * @param list<ExportFile>             $files
	 */
	private function collect(string $type, array $value, array $object, string $property, string $child, array &$files, int &$protected): void
	{
		if ($child !== '' && !in_array($type, ['image', 'file'], true)) {
			return;
		}

		if ($type === 'depot') {
			$this->depot($value, $object, $property, $files, $protected);

			return;
		}

		// A gallery is a list of images; an image or a file is one.
		foreach ($type === 'gallery' ? $value : [$value] as $one) {
			if (is_array($one)) {
				$this->add($type, $one, $object, $property, '', $child, $files, $protected);
			}
		}
	}

	/**
	 * @param array<mixed>                $depot
	 * @param array{0: string, 1: string} $object
	 * @param list<ExportFile>             $files
	 */
	private function depot(array $depot, array $object, string $property, array &$files, int &$protected): void
	{
		$entries = $this->depotFiles(is_array($depot['files'] ?? null) ? $depot['files'] : [], '');
		if ($this->hasPassword($depot)) {
			$protected += count($entries);

			return;
		}

		foreach ($entries as [$file, $folder]) {
			$this->add('depot', $file, $object, $property, $folder, '', $files, $protected);
		}
	}

	/**
	 * @param array<mixed> $entries
	 *
	 * @return list<array{0: array<mixed>, 1: string}> each file with the folder it is in
	 */
	private function depotFiles(array $entries, string $folder): array
	{
		$found = [];
		foreach ($entries as $entry) {
			if (!is_array($entry) || !is_string($entry['name'] ?? null)) {
				continue;
			}
			if (($entry['mime'] ?? '') !== 'folder') {
				$found[] = [$entry, $folder];

				continue;
			}

			$inside = trim($entry['name']) === '' ? $folder : trim($folder . '/' . $entry['name'], '/');
			array_push($found, ...$this->depotFiles(is_array($entry['files'] ?? null) ? $entry['files'] : [], $inside));
		}

		return $found;
	}

	/**
	 * @param array<mixed>                $value  the stored image or file
	 * @param array{0: string, 1: string} $object
	 * @param list<ExportFile>             $files
	 */
	private function add(string $type, array $value, array $object, string $property, string $folder, string $child, array &$files, int &$protected): void
	{
		$name = is_string($value['name'] ?? null) ? $value['name'] : '';
		if ($name === '') {
			return;
		}
		if ($this->hasPassword($value)) {
			$protected++;

			return;
		}

		[$collection, $id] = $object;
		try {
			$source = PathUtils::buildPath($collection, $id, $property, $name, $child !== '' ? $child : $folder);
		} catch (\Throwable) {
			return;
		}

		$files[] = new ExportFile($source, $collection, $id, $property, $name, $folder, $child, $this->meta($type, $value));
	}

	/**
	 * Whether somebody put a password on the file or the depot. `protected`
	 * is not that: it is on by default and means downloads follow the
	 * collection's access rules.
	 *
	 * @param array<mixed> $value
	 */
	private function hasPassword(array $value): bool
	{
		$password = $value['password'] ?? '';

		return $password !== '' && $password !== [];
	}

	/**
	 * The descriptive keys an edit in the admin could set, and only those
	 * that say something.
	 *
	 * @param array<mixed> $value
	 *
	 * @return array<string,mixed>
	 */
	private function meta(string $type, array $value): array
	{
		$meta = [];
		foreach (array_diff(MediaMetaPolicy::editableKeys($type), self::NOT_DESCRIPTIVE) as $key) {
			$kept = $value[$key] ?? null;
			// What every file has until somebody changes it says nothing.
			if (($key === 'download' && $kept === ($value['name'] ?? null)) || ($key === 'focalpoint' && $kept === self::CENTER)) {
				continue;
			}
			if (is_array($kept)) {
				$kept = array_filter($kept, static fn (mixed $part): bool => $part !== null && $part !== '' && $part !== []);
			}
			if ($kept !== null && $kept !== '' && $kept !== [] && $kept !== false) {
				$meta[$key] = $kept;
			}
		}

		return $meta;
	}

	/** @param array<string,mixed> $property */
	private function childSchema(array $property): ?SchemaData
	{
		$ref = PropertyDefinition::extractSchemaRef($property);
		if ($ref === null) {
			return null;
		}

		try {
			return $this->schemas->fetchSchema(SchemaFetcher::extractSchemaId($ref));
		} catch (\Throwable) {
			return null;
		}
	}
}
