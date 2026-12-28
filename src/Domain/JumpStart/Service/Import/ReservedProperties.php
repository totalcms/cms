<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service\Import;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Settings\Services\SettingsSaver;

/**
 * The `properties` of a starter's entry for a reserved collection, merged
 * into what the collection already has.
 *
 * A kit sets one thing on one field (`comments.settings.collection`), so the
 * merge is per property and per setting: the site's other properties and its
 * other settings on the same property stay. A list is replaced as a whole. A
 * collection's property must name its `field`, which a kit need not write:
 * it comes from the collection's own property, or from the schema's.
 */
final readonly class ReservedProperties
{
	public function __construct(private SchemaFetcher $schemas)
	{
	}

	/**
	 * @param mixed $incoming the entry's `properties`
	 *
	 * @return array{properties: array<string,mixed>, problems: list<string>} the collection's properties
	 *                                                                        after the merge, and what
	 *                                                                        could not be applied
	 */
	public function merge(CollectionData $collection, mixed $incoming): array
	{
		$properties = $collection->properties;
		if (!is_array($incoming) || ($incoming !== [] && array_is_list($incoming))) {
			return ['properties' => $properties, 'problems' => ['properties must be an object of property names']];
		}

		$schema   = $this->schemas->fetchSchema($collection->schema)->properties;
		$problems = [];
		foreach ($incoming as $name => $override) {
			$name  = (string)$name;
			$own   = is_array($properties[$name] ?? null) ? $properties[$name] : [];
			$field = $own['field'] ?? $schema[$name]['field'] ?? null;

			if (!is_array($override)) {
				$problems[] = "property {$name} must be an object";

				continue;
			}
			if (!is_string($field) && !is_string($override['field'] ?? null)) {
				$problems[] = "property {$name} is not in the {$collection->schema} schema";

				continue;
			}

			$properties[$name] = SettingsSaver::deepMergeArrays(['field' => $field] + $own, $override);
		}

		return ['properties' => $properties, 'problems' => $problems];
	}
}
