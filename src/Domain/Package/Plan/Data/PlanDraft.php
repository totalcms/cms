<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Plan\Data;

use TotalCMS\Domain\Package\Install\Data\PackagePreview;

/**
 * A preview while it is being worked out: the rows, what needs trust, the
 * warnings, and which rows are left out.
 *
 * A row the operator can leave out has a `key` (`schema:menu`,
 * `objects:menu`) and says whether it is `selected`. A row is left out when
 * its tick was taken off, or when something it `needs` is left out: a
 * collection without its schema cannot be created, so it goes too, and the
 * preview says why.
 *
 * @phpstan-import-type PreviewItem from PackagePreview
 */
final class PlanDraft
{
	/** @var list<PreviewItem> */
	public array $items = [];

	/** @var list<string> */
	public array $trust = [];

	/** @var list<string> */
	public array $warnings = [];

	/** @var list<string> collections the file adds that people sign in to */
	public array $authIds = [];

	/** @var array<string,true> ids of the schemas the file brings and the site lacks */
	public array $newSchemas = [];

	/** @var array<string,true> ids of the collections the file brings and the site lacks */
	public array $newCollections = [];

	/** @var array<string,true> keys of rows that are not installed */
	private array $dropped = [];

	/**
	 * @param bool $own the operator chose this file and was offered the choices; false for a
	 *                  package from a link, which is always held to a package's rules
	 */
	public function __construct(
		public readonly ImportChoices $choices,
		public readonly bool $own = false,
	) {
	}

	/** A row that is only told: something kept, or something refused. */
	public function note(string $type, string $id, string $state, string $note = ''): void
	{
		$this->items[] = ['type' => $type, 'id' => $id, 'state' => $state, 'note' => $note];
	}

	/**
	 * A row the operator can leave out.
	 *
	 * @param list<string> $needs keys of the rows this one cannot be installed without
	 *
	 * @return bool whether it is installed
	 */
	public function offer(string $type, string $id, string $state, string $note, string $key, array $needs = []): bool
	{
		$missing  = array_values(array_filter($needs, $this->isDropped(...)));
		$selected = $missing === [] && !$this->choices->skips($key);
		if (!$selected) {
			$this->dropped[$key] = true;
		}

		$item = ['type' => $type, 'id' => $id, 'state' => $state, 'note' => $note, 'key' => $key, 'selected' => $selected, 'needs' => $needs];
		if ($missing !== []) {
			$item['blocked'] = $missing[0];
		}
		$this->items[] = $item;

		return $selected;
	}

	/** Mark a row as left out before it is offered: what needs it is then left out too. */
	public function drop(string $key): void
	{
		$this->dropped[$key] = true;
	}

	public function isDropped(string $key): bool
	{
		return isset($this->dropped[$key]);
	}

	public function trust(string $line): void
	{
		$this->trust[] = $line;
	}

	/**
	 * A section of a definition as a list of its entries; whatever in it is
	 * not an array, or the whole section when it is not a list, is dropped.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function entries(mixed $value): array
	{
		return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
	}
}
