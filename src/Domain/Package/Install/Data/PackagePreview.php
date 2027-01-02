<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Install\Data;

/**
 * What installing a package would do, worked out without writing anything.
 * The command line prints it and the admin shows it before either asks for a
 * yes.
 *
 * `items` is one line per thing the package brings: `state` is `new` (it will
 * be created), `exists` (the site has one and keeps its own), `update` (an
 * installed extension or theme is replaced) or `refused` (the package may not bring it).
 * `trust` lists what in the package runs as code on this site or decides who
 * gets in. A JumpStart or a theme that has any is installed only after a
 * separate yes.
 *
 * A row the operator may leave out also has a `key`, whether it is
 * `selected`, the keys of the rows it `needs`, and, when one of those is
 * left out, the key that `blocked` it.
 *
 * `existing` names the files of a theme the site already has, and
 * `replacesFiles` says whether the install takes the theme's in their place.
 * The install works from the same lists.
 *
 * @phpstan-type PreviewItem array{type: string, id: string, state: string, note: string, key?: string, selected?: bool, needs?: list<string>, blocked?: string}
 */
final readonly class PackagePreview
{
	public const string STATE_NEW     = 'new';
	public const string STATE_EXISTS  = 'exists';
	public const string STATE_UPDATE  = 'update';
	public const string STATE_REFUSED = 'refused';

	/**
	 * @param list<PreviewItem> $items
	 * @param list<string>      $trust
	 * @param list<string>      $warnings
	 * @param array{templates: list<string>, assets: list<string>} $existing
	 */
	public function __construct(
		public PackageManifest $manifest,
		public array $items = [],
		public array $trust = [],
		public array $warnings = [],
		public array $existing = ['templates' => [], 'assets' => []],
		public bool $replacesFiles = false,
	) {
	}

	/**
	 * Whether installing needs the separate yes. An extension is code by
	 * nature and is reviewed before it is enabled. A theme always needs it:
	 * its templates and scripts are code.
	 */
	public function needsTrust(): bool
	{
		return $this->manifest->kind !== PackageKind::Extension && $this->trust !== [];
	}

	/** @return array<string,int> how many items are in each state */
	public function counts(): array
	{
		$counts = [];
		foreach ($this->items as $item) {
			$counts[$item['state']] = ($counts[$item['state']] ?? 0) + 1;
		}

		return $counts;
	}

	/** Whether any row can be left out, which is what the review step's tick boxes are for. */
	public function hasChoices(): bool
	{
		return array_any($this->items, static fn (array $item): bool => isset($item['key']));
	}

	/** Whether the site already has any of the theme's templates or assets. */
	public function hasExistingFiles(): bool
	{
		return $this->existing['templates'] !== [] || $this->existing['assets'] !== [];
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'package'       => $this->manifest->toArray(),
			'items'         => $this->items,
			'trust'         => $this->trust,
			'needsTrust'    => $this->needsTrust(),
			'warnings'      => $this->warnings,
			'existing'      => $this->existing,
			'replacesFiles' => $this->replacesFiles,
		];
	}
}
