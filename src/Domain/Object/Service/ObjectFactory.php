<?php

namespace TotalCMS\Domain\Object\Service;

use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Property\Data\SlugData;
use TotalCMS\Domain\Property\Service\PropertyFactory;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Service.
 */
readonly class ObjectFactory
{
	public function __construct(
		private SchemaFetcher $schemaFetcher,
		private PropertyFactory $propertyFactory,
		private AutogenIdService $autogenIdService,
		private AutogenService $autogenService,
		private CalcService $calcService,
	) {
	}

	/**
	 * create a schema object.
	 *
	 * @param array<string,mixed> $objectData
	 *
	 * @throws \UnexpectedValueException
	 */
	public function generateObject(string $collection, array $objectData): ObjectData
	{
		$schema = $this->schemaFetcher->fetchSchemaForCollection($collection);

		// Handle ID generation if not provided
		if (!array_key_exists('id', $objectData) || empty($objectData['id'])) {
			$objectData['id'] = $this->generateIdIfNeeded($collection, $objectData, $schema);

			if (empty($objectData['id'])) {
				throw new \UnexpectedValueException('Object data must contain an ID or schema must have autogen settings for ID field.');
			}
		}

		// Ensure ID is properly slugified (handles CSV imports with non-slug IDs).
		// Schemas can opt into underscore separators by setting `id.settings.snakeCase: true`
		// (matches MCP convention + deck-key requirements — e.g. mcp-prompt).
		$idSlug = SlugData::slugify($objectData['id']);
		if (($schema->properties['id']['settings']['snakeCase'] ?? false) === true) {
			$idSlug = str_replace('-', '_', $idSlug);
		}
		// The slug type allows an empty value (an optional slug property may
		// be left empty), so this is what refuses an id that slugs to nothing.
		if ($idSlug === '') {
			throw new \UnexpectedValueException('Object ID has no characters an ID can hold.');
		}
		$objectData['id'] = $idSlug;

		$properties = $this->generateProperties($collection, $objectData, $schema);

		// Dynamically load object data based on the schema type
		// Not sure if this is really needed but it's a good idea to have it.
		$className = 'TotalCMS\\Domain\\Object\\Data\\' . ucfirst($schema->id) . 'Data';
		if (!class_exists($className)) {
			$className = ObjectData::class;
		}
		$object = new $className($objectData['id'], $properties);

		if (!$object instanceof ObjectData) {
			throw new \DomainException('Unknown error creating object.');
		}

		return $object;
	}

	/**
	 * @param array<string,mixed> $objectData
	 *
	 * @return array<string,mixed>
	 */
	private function generateProperties(string $collection, array $objectData, SchemaData $schema): array
	{
		// Apply autogen for non-ID fields before generating properties
		$objectData = $this->applyAutogenFields($collection, $objectData, $schema);

		// Apply calc fields (computed values from other fields)
		$objectData = $this->applyCalcFields($objectData, $schema);

		$properties = [];

		// Loop through the schema properties and add them to the object properties.
		foreach ($schema->properties as $property => $propertySchema) {
			if ($property === 'id') {
				// No use storing the ID a second time in the object properties.
				continue;
			}
			if (!array_key_exists($property, $objectData)) {
				// Set missing properties to null - PropertyFactory will handle them gracefully
				// This allows objects to be loaded for indexing even if they're missing
				// fields that were added later to the schema. Validation happens during
				// save/update, not during read/index operations.
				$objectData[$property] = null;
			}

			$value = $objectData[$property];

			$properties[$property] = $this->propertyFactory->generateProperty(PropertyDefinition::fromArray($propertySchema), $value, $property);
		}

		return $properties;
	}

	/**
	 * Apply autogen patterns to non-ID fields that have empty values.
	 *
	 * @param array<string,mixed> $objectData
	 *
	 * @return array<string,mixed>
	 */
	private function applyAutogenFields(string $collection, array $objectData, SchemaData $schema): array
	{
		foreach ($schema->properties as $property => $propertySchema) {
			if ($property === 'id') {
				continue; // ID autogen is handled separately
			}

			$autogenPattern = $propertySchema['settings']['autogen'] ?? null;
			if (empty($autogenPattern)) {
				continue;
			}

			// Only autogen if the field is empty or not provided
			if (!empty($objectData[$property])) {
				continue;
			}

			$objectData[$property] = $this->autogenService->generate($autogenPattern, $collection, $objectData);
		}

		return $objectData;
	}

	/**
	 * Apply calc expressions to computed fields.
	 * Processes deck item calcs first so that object-level aggregations
	 * (e.g., sum of deck item totals) use already-computed values.
	 *
	 * @param array<string,mixed> $objectData
	 *
	 * @return array<string,mixed>
	 */
	private function applyCalcFields(array $objectData, SchemaData $schema): array
	{
		// Phase 1: Compute calc fields within deck items
		$objectData = $this->applyDeckItemCalcFields($objectData, $schema);

		// Phase 2: Compute object-level calc fields (can aggregate deck values)
		foreach ($schema->properties as $property => $propertySchema) {
			$calcExpression = $propertySchema['settings']['calc'] ?? null;
			if (empty($calcExpression)) {
				continue;
			}

			try {
				$result                = $this->calcService->evaluate($calcExpression, $objectData);
				$objectData[$property] = $this->calcService->clampValue($result, $propertySchema['settings'] ?? []);
			} catch (\RuntimeException) {
				// Leave value as-is if calc expression fails
			}
		}

		return $objectData;
	}

	/**
	 * Apply calc fields within each item of every deck property.
	 *
	 * @param array<string,mixed> $objectData
	 *
	 * @return array<string,mixed>
	 */
	private function applyDeckItemCalcFields(array $objectData, SchemaData $schema): array
	{
		foreach ($schema->properties as $property => $propertySchema) {
			$schemaref = PropertyDefinition::extractSchemaRef($propertySchema);
			if ($schemaref === null) {
				continue;
			}

			$items = $objectData[$property] ?? null;
			if (!is_array($items) || $items === []) {
				continue;
			}

			// Fetch the deck schema to find calc fields
			$deckSchemaId = SchemaFetcher::extractSchemaId($schemaref);

			try {
				$deckSchema = $this->schemaFetcher->fetchSchema($deckSchemaId);
			} catch (\Exception) {
				continue;
			}

			// Find calc fields in the deck schema
			$calcFields = [];
			foreach ($deckSchema->properties as $fieldName => $fieldSchema) {
				$calcExpression = $fieldSchema['settings']['calc'] ?? null;
				if (!empty($calcExpression)) {
					$calcFields[$fieldName] = $calcExpression;
				}
			}

			if ($calcFields === []) {
				continue;
			}

			// Apply calc to each item
			foreach ($items as $itemId => $itemData) {
				if (!is_array($itemData)) {
					continue;
				}
				foreach ($calcFields as $fieldName => $expression) {
					try {
						$result                = $this->calcService->evaluate($expression, $itemData);
						$settings              = $deckSchema->properties[$fieldName]['settings'] ?? [];
						$itemData[$fieldName]  = $this->calcService->clampValue($result, $settings);
					} catch (\RuntimeException) {
						// Leave value as-is
					}
				}
				$objectData[$property][$itemId] = $itemData;
			}
		}

		return $objectData;
	}

	/**
	 * Generate ID using autogen settings if configured.
	 *
	 * @param array<string,mixed> $objectData
	 */
	private function generateIdIfNeeded(string $collection, array $objectData, SchemaData $schema): string
	{
		// Check if ID field has autogen settings
		$idProperty     = $schema->properties['id'] ?? [];
		$autogenPattern = $idProperty['settings']['autogen'] ?? null;

		if (!empty($autogenPattern)) {
			return $this->autogenIdService->generateId($autogenPattern, $collection, $objectData);
		}

		return '';
	}
}
