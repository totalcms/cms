<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Install\Data;

use TotalCMS\Domain\Package\Exception\PackageException;

/**
 * What a package says about itself: the `manifest.json` beside its
 * `jumpstart.json`, the same file a Site Builder starter has.
 *
 *     {
 *       "format": 1,
 *       "id": "acme/coffee-shop",
 *       "name": "Coffee Shop",
 *       "version": "1.2.0",
 *       "description": "Menu, locations and opening hours.",
 *       "requires": ["commerce"]
 *     }
 *
 * `format` is the number of the package layout, so a later Total CMS can
 * change the layout and an earlier one can say "this needs a newer version"
 * instead of installing half of it. `id` is `vendor/name`, the package's name
 * in the store; a package without one is a file somebody shared, and installs
 * all the same. An extension's manifest is its own `extension.json`.
 */
final readonly class PackageManifest
{
	/** The newest package layout this version of Total CMS can install. */
	public const int FORMAT = 1;

	public const string FILE = 'manifest.json';

	/** What `requires` may name. Anything else is something this version cannot provide. */
	public const array KNOWN_REQUIREMENTS = ['commerce'];

	/** @param list<string> $requires */
	public function __construct(
		public PackageKind $kind,
		public string $name,
		public string $version = '',
		public string $description = '',
		public string $id = '',
		public array $requires = [],
		public int $format = self::FORMAT,
	) {
	}

	/**
	 * @param array<string,mixed> $data     the decoded manifest.json; empty when the package has none
	 * @param array<string,mixed> $fallback name, version and description to use for what the manifest leaves out
	 *
	 * @throws PackageException
	 */
	public static function fromArray(PackageKind $kind, array $data, array $fallback = []): self
	{
		$text = static function (string $key) use ($data, $fallback): string {
			$value = $data[$key] ?? $fallback[$key] ?? '';

			return is_scalar($value) ? trim((string)$value) : '';
		};

		$format = $data['format'] ?? self::FORMAT;
		if (!is_int($format) || $format < 1) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'manifest.json has a malformed field: format must be a whole number.');
		}
		if ($format > self::FORMAT) {
			throw PackageException::of(PackageException::UNSUPPORTED_FORMAT, 'This package was made for a newer version of Total CMS. Update Total CMS, then install it.');
		}

		$stated = $text('kind');
		if ($stated !== '' && $stated !== $kind->value) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf('manifest.json says this is a %s package, but its contents are a %s.', $stated, $kind->value));
		}

		$id = strtolower($text('id'));
		if ($id !== '' && preg_match('#^[a-z0-9][a-z0-9-]*/[a-z0-9][a-z0-9-]*$#', $id) !== 1) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'manifest.json has a malformed field: id must look like vendor/name.');
		}

		$requires = is_array($data['requires'] ?? null) ? array_values(array_filter($data['requires'], is_string(...))) : [];
		$name     = $text('name');

		return new self($kind, $name === '' ? 'Untitled ' . $kind->label() : $name, $text('version'), $text('description'), $id, $requires, $format);
	}

	/** @return list<string> the requirements this version of Total CMS has never heard of */
	public function unknownRequirements(): array
	{
		return array_values(array_diff($this->requires, self::KNOWN_REQUIREMENTS));
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'format'      => $this->format,
			'kind'        => $this->kind->value,
			'id'          => $this->id,
			'name'        => $this->name,
			'version'     => $this->version,
			'description' => $this->description,
			'requires'    => $this->requires,
		];
	}
}
