<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

use TotalCMS\Domain\Property\Data\DateData;
use TotalCMS\Domain\Property\Data\PasswordData;
use TotalCMS\Domain\Property\Service\PropertyFactory;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Builds a collection's table layout from its schema.
 */
final class TableLayoutFactory
{
	/**
	 * Layouts already built, by what they were built from. A layout is asked
	 * for on every save and every listing, and a schema rarely changes.
	 *
	 * @var array<string,TableLayout>
	 */
	private array $built = [];

	public function __construct(
		private readonly SchemaFetcher $schemaFetcher,
		private readonly PropertyFactory $propertyFactory,
	) {
	}

	public function forCollection(string $collection): TableLayout
	{
		return $this->forSchema($this->schemaFetcher->fetchSchemaForCollection($collection));
	}

	/**
	 * @throws \UnexpectedValueException for a property of an unknown type
	 */
	public function forSchema(SchemaData $schema): TableLayout
	{
		$key = md5(serialize([$schema->properties, $schema->index]));

		return $this->built[$key] ??= $this->build($schema);
	}

	private function build(SchemaData $schema): TableLayout
	{
		$columns = [];
		$secret  = [];
		$empty   = [];
		$dates   = [];

		foreach ($schema->properties as $name => $definition) {
			$name = (string)$name;
			if ($name === TableLayout::ID) {
				continue;
			}

			$property       = PropertyDefinition::fromArray($definition);
			$class          = $this->propertyFactory->propertyClass($property, $name);
			$columns[$name] = ColumnKind::ofClass($class);
			$empty[$name]   = $this->emptyValue($property, $name);

			if (is_a($class, PasswordData::class, true)) {
				$secret[] = $name;
			}
			if (is_a($class, DateData::class, true) && $columns[$name] === ColumnKind::Text) {
				$dates[] = $name;
			}
		}

		$renamed = $this->renamedColumns(array_keys($columns));

		// The names a listing may hold: the schema's list, less what is not a
		// column and less every password.
		$named = array_values(array_filter(
			array_unique($schema->index),
			static fn (string $name): bool => isset($columns[$name]) && !in_array($name, $secret, true),
		));

		// An empty list means every property. A list of only `id` is not
		// empty: it means only ids, as it always has.
		$listed = $schema->index === []
			? array_values(array_diff(array_keys($columns), $secret))
			: $named;

		$indexed = array_values(array_filter($named, static fn (string $name): bool => $columns[$name] !== ColumnKind::Json));

		return new TableLayout($columns, [TableLayout::ID, ...$listed], $indexed, $secret, $empty, $renamed, $dates);
	}

	/**
	 * What an object has for a property its stored copy does not hold: the
	 * value the factory builds from nothing, with the schema's default.
	 * Null when the property cannot be built (a card whose own schema is
	 * missing): the column then stays empty, which is what it would be.
	 */
	private function emptyValue(PropertyDefinition $property, string $name): mixed
	{
		try {
			return $this->propertyFactory->generateProperty($property, null, $name)->transform();
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * The property names that differ only by case from one before them, or
	 * from `id`. Empty for every schema saved by this version.
	 *
	 * @param array<int|string> $names property names, in the schema's order
	 *
	 * @return list<string>
	 */
	public static function caseClashes(array $names): array
	{
		$taken   = [strtolower(TableLayout::ID) => true];
		$clashes = [];

		foreach ($names as $name) {
			$name = (string)$name;
			if ($name === TableLayout::ID) {
				continue;
			}

			$key = strtolower($name);
			if (isset($taken[$key])) {
				$clashes[] = $name;

				continue;
			}
			$taken[$key] = true;
		}

		return $clashes;
	}

	/**
	 * SQLite column names ignore case, so `Title` and `title` would be one
	 * column holding two properties. A new schema cannot be saved that way
	 * (SchemaSaver refuses it), but an older version allowed it, and a site
	 * that has such a schema must keep working after the update. So the
	 * first of the pair keeps its name as its column, and each later one gets
	 * a column name of its own.
	 *
	 * @param list<string> $names
	 *
	 * @return array<string,string> property => column, only for the properties that needed one
	 */
	private function renamedColumns(array $names): array
	{
		$clashes = self::caseClashes($names);
		$taken   = [strtolower(TableLayout::ID) => true];
		foreach (array_diff($names, $clashes) as $name) {
			$taken[strtolower($name)] = true;
		}

		$renamed = [];
		foreach ($clashes as $name) {
			$suffix = 2;
			do {
				$column = $name . '~' . $suffix++;
			} while (isset($taken[strtolower($column)]));

			$taken[strtolower($column)] = true;
			$renamed[$name]             = $column;
		}

		return $renamed;
	}
}
