<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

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
	 * @throws \DomainException          when two properties differ only by case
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
		}

		$this->refuseCaseClash(array_keys($columns));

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

		return new TableLayout($columns, [TableLayout::ID, ...$listed], $indexed, $secret, $empty);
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
	 * SQLite column names ignore case, so `Title` and `title` would be one
	 * column holding two properties.
	 *
	 * @param list<string> $names
	 */
	private function refuseCaseClash(array $names): void
	{
		$seen = [strtolower(TableLayout::ID) => TableLayout::ID];

		foreach ($names as $name) {
			$key = strtolower($name);
			if (isset($seen[$key])) {
				throw new \DomainException(sprintf("Properties '%s' and '%s' differ only by case. Rename one of them.", $seen[$key], $name));
			}
			$seen[$key] = $name;
		}
	}
}
