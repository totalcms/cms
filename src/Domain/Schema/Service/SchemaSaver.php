<?php

namespace TotalCMS\Domain\Schema\Service;

use TotalCMS\Domain\Admin\TotalForm;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Payload\SchemaEventPayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Property\Data\DateData;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Repository\SchemaRepository;
use TotalCMS\Domain\Twig\Extension\TotalCMSTwigPatterns;

readonly class SchemaSaver
{
	public function __construct(
		private SchemaRepository $storage,
		private SchemaFactory $factory,
		private SchemaValidator $validator,
		private SchemaFetcher $schemaFetcher,
		private EventDispatcher $eventDispatcher,
	) {
	}

	/**
	 * @param array<string,mixed> $schemaData
	 *
	 * @throws \InvalidArgumentException When the schema shape is invalid (delegates to saveSchema)
	 * @throws \UnexpectedValueException When the id doesn't match, the schema doesn't exist, or saveSchema rejects the data
	 */
	public function updateSchema(string $schemaId, array $schemaData): SchemaData
	{
		if ($schemaId !== $schemaData['id']) {
			throw new \UnexpectedValueException('Schema ID does not match');
		}

		// Make sure the schema exists
		$this->storage->getSchema($schemaId);

		return $this->saveSchema($schemaData);
	}

	/**
	 * A schema made only of parts has no properties of its own: give it an
	 * empty set rather than refuse it for having no `properties` key.
	 *
	 * @param array<string,mixed> $schemaData
	 *
	 * @return array<string,mixed>
	 */
	private function withPartsOnlyProperties(array $schemaData): array
	{
		if (!isset($schemaData['properties']) && is_array($schemaData['inheritFrom'] ?? null) && $schemaData['inheritFrom'] !== []) {
			$schemaData['properties'] = [];
		}

		return $schemaData;
	}

	/**
	 * Whether the schema is system-only once this save is written.
	 *
	 * A save that does not mention `systemOnly` keeps what the stored schema
	 * says. The admin's schema form does not carry the flag, and a collection
	 * must not open to every writer because someone edited a help text. Only
	 * an explicit `"systemOnly": false` takes it off.
	 *
	 * @param array<string,mixed> $schemaData the save as it was sent
	 */
	private function systemOnlyAfterSave(array $schemaData, SchemaData $schema): bool
	{
		if (array_key_exists('systemOnly', $schemaData)) {
			return $schema->systemOnly;
		}

		return $this->schemaFetcher->schemaExists($schema->id)
			&& $this->schemaFetcher->fetchRawSchema($schema->id)->systemOnly;
	}

	/**
	 * Save a schema.
	 *
	 * @param array<string,mixed> $schemaData
	 * @param bool                $preserveDates Keep an authored `updated` timestamp
	 *                                           instead of restamping. Used by imports:
	 *                                           the incoming schema's timestamp is the
	 *                                           history of its source, and restamping
	 *                                           would make a synced copy read as newer
	 *                                           than the original. A schema arriving
	 *                                           without a timestamp still stamps normally.
	 *
	 * @throws \InvalidArgumentException
	 * @throws \UnexpectedValueException
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public function saveSchema(array $schemaData, bool $preserveDates = false): SchemaData
	{
		// Check for reserved schema names early, before processing
		$reservedIds = $this->storage->reservedSchemasIds();
		if (isset($schemaData['id']) && (in_array($schemaData['id'], $reservedIds) || in_array($schemaData['id'], SchemaData::RESERVED_NAMES))) {
			throw new \UnexpectedValueException("Schema type ({$schemaData['id']}) is reserved", 1);
		}

		$schemaData = $this->withPartsOnlyProperties($schemaData);

		// Validate required input structure
		if (!isset($schemaData['properties'])) {
			throw new \InvalidArgumentException('Schema data must contain a "properties" key');
		}

		if (!is_array($schemaData['properties'])) {
			throw new \InvalidArgumentException('Schema "properties" must be an array');
		}

		$schemaData['properties'] = self::applyDefaultTypes($schemaData['properties']);
		$schemaData['properties'] = self::expandPatternAliases($schemaData['properties']);
		$schemaData['properties'] = self::propertyTypeToRef($schemaData['properties']);
		$schemaData['properties'] = self::normalizeDefaultValues($schemaData['properties']);
		$schemaData['properties'] = self::markServerOwned($schemaData['properties']);
		$inheritedProperties      = $this->getInheritedPropertyNames($schemaData);
		self::refuseCaseClash(array_map(strval(...), array_keys($schemaData['properties'])), $inheritedProperties);
		$schemaData               = self::sanitizeRequiredAndIndex($schemaData, $inheritedProperties);
		$schema                   = $this->factory->generateSchema($schemaData);

		if ($schema->id === '') {
			throw new \UnexpectedValueException('Schema ID is required: ' . json_encode($schemaData), 1);
		}

		$schema->systemOnly = $this->systemOnlyAfterSave($schemaData, $schema);

		// Ensure that the ID is required
		if (!in_array('id', $schema->required)) {
			$schema->required[] = 'id';
		}
		// The index list is what a listing returns. Empty means every
		// property, and stays empty. A list that names properties always
		// includes the id; a list of only `id` means only ids.
		if ($schema->index !== [] && !in_array('id', $schema->index)) {
			$schema->index[] = 'id';
		}

		// Stamp the save time so schema freshness can be compared across
		// environments (sync dry-run). An import preserves the incoming
		// timestamp — it is the source's history, not a new edit.
		if (!$preserveDates || $schema->updated === '') {
			$schema->updated = DateData::cleanDate();
		}

		// This is not in Repository in order to prevent circular dependency
		if ($this->validator->validateSchema($schema->toArray()) === false) {
			throw new \UnexpectedValueException('Invalid Schema data provided');
		}

		$this->storage->saveSchema($schema);

		$this->eventDispatcher->dispatch(CoreEvent::SCHEMA_SAVED, new SchemaEventPayload($schema->id));

		return $schema;
	}

	/**
	 * Flag every rating and comments property `"serverOnly": true` when its
	 * author left the key out. The site keeps these values from the reviews
	 * and comments; nobody types them. A key that is there stays as written,
	 * and the guard holds the value by type either way.
	 *
	 * @param array<int|string,mixed> $properties
	 *
	 * @return array<int|string,mixed>
	 */
	private static function markServerOwned(array $properties): array
	{
		foreach ($properties as $name => $property) {
			if (is_array($property) && !array_key_exists('serverOnly', $property) && in_array($property['field'] ?? '', SchemaData::SERVER_OWNED_FIELDS, true)) {
				$properties[$name]['serverOnly'] = true;
			}
		}

		return $properties;
	}

	/**
	 * Refuse two properties that differ only by case. A collection's table
	 * has a column per property, and SQLite column names ignore case: `Title`
	 * and `title` would be one column holding two properties.
	 *
	 * @param list<string>  $own       this schema's property names
	 * @param array<string> $inherited property names from inherited schemas
	 *
	 * @throws \UnexpectedValueException
	 */
	private static function refuseCaseClash(array $own, array $inherited): void
	{
		$seen = [];
		foreach ([...array_values($inherited), ...$own] as $name) {
			$key = strtolower((string)$name);
			if (isset($seen[$key]) && $seen[$key] !== $name) {
				throw new \UnexpectedValueException(sprintf("Properties '%s' and '%s' differ only by case. Rename one of them.", $seen[$key], $name), 1);
			}
			$seen[$key] = (string)$name;
		}
	}

	/**
	 * Sanitize required and index arrays to only contain existing properties,
	 * and keep password properties out of the index.
	 *
	 * @param array<string,mixed> $schemaData
	 * @param array<string> $inheritedProperties Property names from inherited schemas
	 *
	 * @return array<string,mixed>
	 */
	public static function sanitizeRequiredAndIndex(array $schemaData, array $inheritedProperties = []): array
	{
		if (!isset($schemaData['properties']) || !is_array($schemaData['properties'])) {
			return $schemaData;
		}

		$validProperties = array_merge(array_keys($schemaData['properties']), $inheritedProperties);

		// Sanitize required array
		if (isset($schemaData['required']) && is_array($schemaData['required'])) {
			$schemaData['required'] = array_values(array_filter(
				$schemaData['required'],
				fn ($prop): bool => in_array($prop, $validProperties, true)
			));
		}

		// Sanitize index array. Password properties come out too: the list is
		// what the public /index and query endpoints return, so a hash must
		// never be in it. A listing leaves passwords out regardless (see
		// TableLayoutFactory) — this keeps the saved schema from claiming an
		// entry that is never returned. Inherited properties are known here
		// only by name; the layout covers those.
		if (isset($schemaData['index']) && is_array($schemaData['index'])) {
			$passwords = array_keys(array_filter(
				$schemaData['properties'],
				fn (mixed $property): bool => is_array($property) && PropertyDefinition::fromArray($property)->isPassword()
			));
			$named               = $schemaData['index'] !== [];
			$schemaData['index'] = array_values(array_filter(
				$schemaData['index'],
				fn ($prop): bool => in_array($prop, $validProperties, true) && !in_array($prop, $passwords, true)
			));

			// A list that named something and now names nothing (its
			// properties are gone) must not turn into "every property": an
			// empty list means that. It was a narrow list, so it stays one.
			if ($named && $schemaData['index'] === []) {
				$schemaData['index'] = ['id'];
			}
		}

		return $schemaData;
	}

	/**
	 * Fill in a default `type` for properties that omit one (or leave it blank),
	 * resolved from the property's `field` via TotalForm::getDefaultTypeForField().
	 * An explicit type set by the user is always preserved.
	 *
	 * @param array<string,array<string,mixed>> $properties
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function applyDefaultTypes(array $properties): array
	{
		foreach ($properties as $key => $options) {
			// Don't touch properties that already have a $ref (legacy/inherited) or a non-empty type.
			if (isset($options['$ref'])) {
				continue;
			}
			if (isset($options['type']) && $options['type'] !== '') {
				continue;
			}

			$field = isset($options['field']) ? (string)$options['field'] : '';
			if ($field === '') {
				continue;
			}

			$properties[$key]['type'] = TotalForm::getDefaultTypeForField($field);
		}

		return $properties;
	}

	/** Prefix marking a `pattern` value as a reference to the shared registry. */
	public const PATTERN_ALIAS_PREFIX = 'patterns.';

	/**
	 * Expand `patterns.*` aliases in property definitions into real regexes.
	 *
	 * Operators reference the shared registry by the same name they already use
	 * in Twig — `{"pattern": "patterns.version"}` — instead of pasting a literal
	 * regex into Extra Schema Definitions. It is shorter, it keeps one source of
	 * truth for both surfaces, and it has no backslashes to escape.
	 *
	 * Expansion happens here, once, at save: the stored schema is then real
	 * JSON Schema, so the validator, MCP schema exposure and exports all see a
	 * genuine regex rather than a name only this code understands.
	 *
	 * The result is anchored. The registry stores patterns bare because an HTML
	 * `pattern` attribute is anchored by the browser; JSON Schema's `pattern` is
	 * a substring match, so an unexpanded `\d+\.\d+\.\d+` would happily accept
	 * "junk-3.5.0-junk". Anchoring also keeps server-side validation in step
	 * with the form field sharing the same pattern.
	 *
	 * A literal regex is passed through untouched — that is the escape hatch for
	 * anyone who wants unanchored behaviour.
	 *
	 * @param array<string,array<string,mixed>> $properties
	 *
	 * @throws \UnexpectedValueException when an alias names no known pattern
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function expandPatternAliases(array $properties): array
	{
		$registry = null;

		foreach ($properties as $key => $options) {
			$pattern = $options['pattern'] ?? null;
			if (!is_string($pattern) || !str_starts_with($pattern, self::PATTERN_ALIAS_PREFIX)) {
				continue;
			}

			$registry ??= new TotalCMSTwigPatterns();
			$properties[$key]['pattern'] = '^' . self::resolvePatternAlias($pattern, $registry) . '$';
		}

		return $properties;
	}

	/**
	 * Resolve `patterns.version` or `patterns.postCode.usa` against the registry.
	 *
	 * An unknown alias throws rather than falling through as a literal regex:
	 * `patterns.verison` compiles fine and matches nothing, so passing it along
	 * would reject every value with no indication why. Failing here surfaces the
	 * typo while the operator is still in the schema editor.
	 *
	 * @throws \UnexpectedValueException
	 */
	private static function resolvePatternAlias(string $alias, TotalCMSTwigPatterns $registry): string
	{
		$path = explode('.', substr($alias, strlen(self::PATTERN_ALIAS_PREFIX)));
		$name = array_shift($path);

		// get_object_vars() from outside the class yields only public properties,
		// which is exactly the documented surface — and keeps this free of dynamic
		// property access. Dynamic patterns like passwordMinLength() are methods,
		// so they are correctly not addressable as aliases.
		$value = get_object_vars($registry)[$name] ?? null;

		foreach ($path as $segment) {
			$value = is_array($value) ? ($value[$segment] ?? null) : null;
		}

		if (!is_string($value)) {
			throw new \UnexpectedValueException("Unknown validation pattern: {$alias}");
		}

		return $value;
	}

	/**
	 * @param array<string,array<string,mixed>> $properties
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function propertyTypeToRef(array $properties): array
	{
		// Convert property types to $ref when possible
		foreach ($properties as $key => $options) {
			// `type` is a string for T3 property types, but JSON Schema also
			// allows a list (`"type": ["string", "null"]`). Only a string can
			// name one of our refs — anything else passes through untouched
			// instead of blowing up array_key_exists() with a non-scalar key.
			$type = $options['type'] ?? null;
			if (is_string($type) && array_key_exists($type, SchemaData::PROPERTY_TYPE_TO_REF)) {
				$properties[$key]['$ref'] = SchemaData::PROPERTY_TYPE_TO_REF[$type];
				unset($properties[$key]['type']);
			}
		}

		return $properties;
	}

	/**
	 * Normalize default values - convert string booleans to actual booleans.
	 *
	 * @param array<string,array<string,mixed>> $properties
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function normalizeDefaultValues(array $properties): array
	{
		foreach ($properties as $key => $options) {
			// Check if this property has a default value
			if (!isset($options['default'])) {
				continue;
			}

			// Check if this is a boolean field type
			$isBooleanField = false;

			// Check by type
			if (isset($options['type']) && $options['type'] === 'boolean') {
				$isBooleanField = true;
			}

			// Check by field type (toggle, checkbox)
			if (isset($options['field']) && in_array($options['field'], ['toggle', 'checkbox'], true)) {
				$isBooleanField = true;
			}

			// Convert string "true"/"false" to boolean for boolean fields
			if ($isBooleanField && is_string($options['default'])) {
				$default = strtolower($options['default']);
				if ($default === 'true' || $default === '1') {
					$properties[$key]['default'] = true;
				} elseif ($default === 'false' || $default === '0') {
					$properties[$key]['default'] = false;
				}
			}
		}

		return $properties;
	}

	/**
	 * Extract property type from a property definition.
	 * Delegates to PropertyDefinition::resolveType().
	 *
	 * @param array<string,mixed> $propertyDef
	 */
	public static function extractPropertyType(array $propertyDef): string
	{
		return PropertyDefinition::fromArray($propertyDef)->resolveType();
	}

	/**
	 * Get property names from inherited schemas.
	 *
	 * @param array<string,mixed> $schemaData
	 *
	 * @return array<string>
	 */
	private function getInheritedPropertyNames(array $schemaData): array
	{
		$inheritFrom = $schemaData['inheritFrom'] ?? [];

		if (!is_array($inheritFrom) || $inheritFrom === []) {
			return [];
		}

		$inherited = [];

		foreach ($inheritFrom as $parentId) {
			try {
				$parentSchema = $this->schemaFetcher->fetchSchema((string)$parentId);
				$inherited    = array_merge($inherited, array_keys($parentSchema->properties));
			} catch (\Exception) {
				continue;
			}
		}

		return array_unique($inherited);
	}
}
