<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Schema\Service;

use TotalCMS\Domain\Admin\Form\Layout\FormGridBuilder;
use TotalCMS\Domain\Admin\TotalForm;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Data\RatingFieldType;
use TotalCMS\Domain\Engagement\Service\EngagementCollections;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;
use TotalCMS\Domain\Schema\Data\SchemaData;

/**
 * Lints a stored schema and reports problems without saving anything.
 *
 * schema:import validates on the way in, but agents and operators edit schema
 * JSON in place — those files are never re-validated until something breaks at
 * runtime. The linter runs the same structural checks (plus a few save-time
 * normalizations silently paper over) against schemas already on disk.
 *
 * Errors are structural problems that will break at runtime; warnings are
 * agent-legibility gaps (property help text feeds the MCP tool catalog — it is
 * the only documentation an AI agent has for the content model).
 */
readonly class SchemaLinter
{
	public function __construct(
		private SchemaFetcher $schemaFetcher,
		private SchemaValidator $schemaValidator,
		private DeckCompatibilityChecker $deckChecker,
		private EngagementCollections $engagementCollections,
	) {
	}

	/**
	 * Lint one schema by id.
	 *
	 * @return array{errors: list<string>, warnings: list<string>}
	 */
	public function lint(string $schemaId): array
	{
		$errors   = [];
		$warnings = [];

		try {
			$raw = $this->schemaFetcher->fetchRawSchema($schemaId);
		} catch (\Throwable $e) {
			return ['errors' => ["Schema cannot be loaded: {$e->getMessage()}"], 'warnings' => []];
		}

		// A schema made only of parts defines none of its own.
		if ($raw->properties === [] && $raw->inheritFrom === []) {
			$errors[] = 'Schema defines no properties.';
		}

		// Missing parents are silently skipped when inheritance is resolved at
		// runtime, so a typo in inheritFrom loses every inherited property
		// without an error anywhere — surface it here.
		foreach ($raw->inheritFrom as $parentId) {
			if (!$this->schemaFetcher->schemaExists((string)$parentId)) {
				$errors[] = "inheritFrom references missing schema '{$parentId}'.";
			}
		}

		$flattened = $this->schemaFetcher->fetchSchema($schemaId);
		$defined   = array_keys($flattened->properties);

		// Save-time code auto-adds `id` to required/index but nothing ever
		// checks the property itself exists — object generation assumes it.
		if (!in_array('id', $defined, true)) {
			$errors[] = "No 'id' property is defined (own or inherited). Every schema needs one.";
		}

		foreach ($raw->required as $name) {
			if (!in_array($name, $defined, true)) {
				$errors[] = "required lists '{$name}', which is not a defined property.";
			}
		}
		foreach ($raw->index as $name) {
			if (!in_array($name, $defined, true)) {
				$errors[] = "index lists '{$name}', which is not a defined property.";

				continue;
			}

			// Saving the schema now drops it, but a schema saved before that, or
			// edited on disk, can still list one. IndexBuilder never indexes a
			// password, so the entry is dead — say so rather than let it look live.
			$property = $flattened->properties[$name];
			if (is_array($property) && PropertyDefinition::fromArray($property)->isPassword()) {
				$warnings[] = "index lists password property '{$name}'. Password hashes are never indexed — remove it from index.";
			}
		}

		foreach ($raw->properties as $name => $property) {
			if (!is_array($property)) {
				$errors[] = "Property '{$name}' is not an object.";
				continue;
			}
			array_push($errors, ...$this->lintSchemaRef($name, $property));
			array_push($errors, ...$this->lintProtected($name, $property));
			array_push($errors, ...$this->lintServerOnly((string)$name, $property, $raw->required));
			array_push($warnings, ...$this->lintFieldType($name, $property));
			$engagement = $this->lintEngagementField((string)$name, $property, $flattened);
			array_push($errors, ...$engagement['errors']);
			array_push($warnings, ...$engagement['warnings']);
			if (trim((string)($property['help'] ?? '')) === '') {
				$warnings[] = "Property '{$name}' has no help text — help feeds the MCP tool catalog AI agents read.";
			}
		}

		array_push($errors, ...$this->lintEngagementTargets($flattened));

		foreach (new FormGridBuilder($raw->formgrid)->unevenRows() as $row) {
			$errors[] = "formgrid row '{$row}' has a different number of names than the widest row. Every row needs the same count (pad with '.' or repeat a name), or the admin drops the form's layout.";
		}
		array_push($errors, ...$this->lintJoinedLayout($raw, $flattened));

		if (trim($raw->description) === '') {
			$warnings[] = 'Schema has no description.';
		}

		array_push($errors, ...$this->metaValidate($raw, $flattened));

		return ['errors' => $errors, 'warnings' => $warnings];
	}

	/**
	 * With no layout of its own, a schema's form uses the one joined from its
	 * parents, which can still be uneven when they cannot be scaled to one width.
	 *
	 * @return list<string>
	 */
	private function lintJoinedLayout(SchemaData $raw, SchemaData $flattened): array
	{
		if (trim($raw->formgrid) !== '' || $raw->inheritFrom === []) {
			return [];
		}

		$errors = [];
		foreach (new FormGridBuilder($flattened->formgrid)->unevenRows() as $row) {
			$errors[] = "The formgrid joined from the parents has row '{$row}' with a different number of names than the widest row, so the admin drops the form's layout. Give this schema a formgrid of its own.";
		}

		return $errors;
	}

	/**
	 * A field type the admin cannot render, or one that stores a different
	 * shape than its `$ref`. Both save cleanly and fail later: the form shows
	 * the wrong editor, and the next save from it can overwrite the type.
	 *
	 * @param array<string,mixed> $property
	 *
	 * @return list<string>
	 */
	private function lintFieldType(string $name, array $property): array
	{
		$field = TotalForm::canonicalFieldType((string)($property['field'] ?? ''));
		if ($field === '') {
			return [];
		}

		if (TotalForm::waitsForFieldType($property)) {
			// Meant for sites with the extension that adds the type; forms leave it out here.
			return [];
		}

		if (!TotalForm::isKnownFieldType($field)) {
			return ["Property '{$name}' uses field type '{$field}', which neither core nor an enabled extension provides. The admin cannot render it; enable the extension that adds it, or change the field."];
		}

		if (!isset($property['$ref']) || isset($property['type'])) {
			return [];
		}

		$refType   = PropertyDefinition::fromArray($property)->effectiveJsonType();
		$fieldType = PropertyDefinition::jsonTypeFor(TotalForm::getDefaultTypeForField($field));
		if ($refType === null || $refType === $fieldType) {
			return [];
		}

		return ["Property '{$name}' uses field '{$field}', which stores {$fieldType}, but its \$ref stores {$refType}. Pick the field that matches the \$ref."];
	}

	/**
	 * Deck/card properties point at a child schema via `schemaref` — the meta
	 * validator does not resolve those, so a deleted or misspelled child schema
	 * only fails when an editor opens the form.
	 *
	 * @param array<string,mixed> $property
	 *
	 * @return list<string>
	 */
	private function lintSchemaRef(string $name, array $property): array
	{
		$ref = (string)($property['$ref'] ?? '');
		if (!str_ends_with($ref, '/deck.json') && !str_ends_with($ref, '/card.json')) {
			return [];
		}

		$schemaRef = (string)($property['schemaref'] ?? '');
		if ($schemaRef === '') {
			return ["Property '{$name}' is a " . basename($ref, '.json') . ' but has no schemaref.'];
		}

		$childId = SchemaFetcher::extractSchemaId($schemaRef);
		if (!$this->schemaFetcher->schemaExists($childId)) {
			return ["Property '{$name}' references missing schema '{$childId}'."];
		}

		// Fetch the child ourselves and use the array-based checks: the
		// container builds DeckCompatibilityChecker without a SchemaFetcher
		// (optional ctor param), so its by-name methods always report
		// incompatible regardless of the schema.
		if (str_ends_with($ref, '/deck.json')) {
			$child = $this->schemaFetcher->fetchSchema($childId)->toArray();
			if (!$this->deckChecker->isCompatible($child)) {
				$bad = implode(', ', $this->deckChecker->getIncompatibleProperties($child));

				return ["Deck property '{$name}' uses schema '{$childId}' which contains deck-incompatible properties: {$bad}."];
			}
		}

		return [];
	}

	/**
	 * A `like`, `rating`, `reviews` or `comments` field keeps an aggregate of the reviews or comments in
	 * the collection its settings name. A wrong setting saves cleanly and
	 * then switches the field off: the routes answer 403, the helpers render
	 * nothing, the aggregator skips it. This is where the author is told why.
	 *
	 * A setting the schema leaves out may come from each collection, so its
	 * absence is a warning; a setting that is there and wrong is an error.
	 *
	 * @param array<string,mixed> $property
	 *
	 * @return array{errors: list<string>, warnings: list<string>}
	 */
	private function lintEngagementField(string $name, array $property, SchemaData $flattened): array
	{
		$kind = EngagementKind::ofField((string)($property['field'] ?? ''));
		if (!$kind instanceof EngagementKind) {
			return ['errors' => [], 'warnings' => []];
		}

		$errors   = [];
		$warnings = [];
		$settings = is_array($property['settings'] ?? null) ? $property['settings'] : [];
		$unset    = 'Every collection that uses this schema has to set it, or the field stays off there.';

		// A like has no scale to set: it is always 1.
		if ($kind === EngagementKind::Review && ($property['field'] ?? '') !== RatingFieldType::Like->value) {
			if (!array_key_exists('max', $settings)) {
				$warnings[] = "Property '{$name}' sets no max. {$unset}";
			} elseif (!is_int($settings['max']) || $settings['max'] < 1) {
				$errors[] = "Property '{$name}' has a max that is not a whole number of 1 or more.";
			}
		}

		$collection = $settings[$kind->settingKey()] ?? '';
		if (!is_string($collection) || $collection === '') {
			$warnings[] = "Property '{$name}' names no {$kind->value} collection. {$unset}";
		} else {
			array_push($errors, ...$this->lintEngagementCollection($name, $collection, $kind));
		}

		$closed = $settings['closedProperty'] ?? '';
		if ($kind === EngagementKind::Comment && is_string($closed) && $closed !== '') {
			$definition = $flattened->properties[$closed] ?? null;
			if (!is_array($definition)) {
				$errors[] = "Property '{$name}' has closedProperty '{$closed}', which is not a property of this schema.";
			} elseif (PropertyDefinition::fromArray($definition)->effectiveJsonType() !== 'boolean') {
				$errors[] = "Property '{$name}' has closedProperty '{$closed}', which is not a boolean property.";
			}
		}

		if ($flattened->index !== [] && !in_array($name, $flattened->index, true)) {
			$warnings[] = "Property '{$name}' is not in the index, so a query cannot sort or filter by it.";
		}

		return ['errors' => $errors, 'warnings' => $warnings];
	}

	/**
	 * The collection a field names has to be there, and hold the right kind
	 * of engagement.
	 *
	 * @return list<string>
	 */
	private function lintEngagementCollection(string $name, string $collection, EngagementKind $kind): array
	{
		if (!$this->engagementCollections->exists($collection)) {
			return ["Property '{$name}' names the collection '{$collection}', which does not exist."];
		}

		if ($this->engagementCollections->kindOf($collection) !== $kind) {
			return ["Property '{$name}' names the collection '{$collection}', whose schema is not '{$kind->value}' and does not inherit it."];
		}

		return [];
	}

	/**
	 * Two fields of one schema kept from the same collection: a review
	 * names its object, not the field, so the routes could not tell which
	 * of the two to count it in.
	 *
	 * @return list<string>
	 */
	private function lintEngagementTargets(SchemaData $flattened): array
	{
		$errors = [];
		$seen   = [];
		foreach ($flattened->properties as $name => $property) {
			$kind = is_array($property) ? EngagementKind::ofField((string)($property['field'] ?? '')) : null;
			if (!$kind instanceof EngagementKind) {
				continue;
			}

			$collection = $property['settings'][$kind->settingKey()] ?? '';
			if (!is_string($collection) || $collection === '') {
				continue;
			}

			$key = $kind->value . "\0" . $collection;
			if (isset($seen[$key])) {
				$errors[] = "Properties '{$seen[$key]}' and '{$name}' are both kept from the collection '{$collection}'. One collection can feed one {$property['field']} property of a schema.";

				continue;
			}
			$seen[$key] = (string)$name;
		}

		return $errors;
	}

	/**
	 * `protected` is read by AccessGuard on every non-trusted write: `true`
	 * makes the property admin-only, `{"value": X}` also forces X. The policy
	 * ignores any other shape rather than failing writes, so this is the only
	 * place a misspelt flag is ever reported.
	 *
	 * @param array<string,mixed> $property
	 *
	 * @return list<string>
	 */
	private function lintProtected(string $name, array $property): array
	{
		if (!array_key_exists('protected', $property)) {
			return [];
		}

		$flag = $property['protected'];
		if ($flag === true || (is_array($flag) && array_key_exists('value', $flag))) {
			return [];
		}

		return ["Property '{$name}' has an invalid protected value. Use true, or an object with a value key."];
	}

	/**
	 * `serverOnly` is a boolean, and a server-only property cannot be
	 * required: everyone but the system has the value dropped before
	 * validation, so each of their saves would fail.
	 *
	 * @param array<string,mixed> $property
	 * @param array<string>       $required
	 *
	 * @return list<string>
	 */
	private function lintServerOnly(string $name, array $property, array $required): array
	{
		if (!array_key_exists('serverOnly', $property)) {
			return [];
		}

		if (!is_bool($property['serverOnly'])) {
			return ["Property '{$name}' has an invalid serverOnly value. Use true or false."];
		}

		if ($property['serverOnly'] && in_array($name, $required, true)) {
			return ["Property '{$name}' is serverOnly and required. Only the site writes it, so every other save would fail validation — remove it from required."];
		}

		return [];
	}

	/**
	 * Run the same JSON-Schema meta validation a save would, after the same
	 * normalizations a save would apply — so the linter measures what
	 * schema:import would accept, not the un-normalized file bytes.
	 *
	 * @return list<string>
	 */
	private function metaValidate(SchemaData $raw, SchemaData $flattened): array
	{
		$data = $raw->toArray();
		if ($raw->inheritFrom !== []) {
			// What a schema made only of parts requires and indexes is what its parts do.
			$data['required'] = $raw->required === [] ? $flattened->required : $raw->required;
			$data['index']    = $raw->index === [] ? $flattened->index : $raw->index;
		}
		$data['properties'] = SchemaSaver::applyDefaultTypes((array)($data['properties'] ?? []));
		$data['properties'] = SchemaSaver::propertyTypeToRef($data['properties']);
		$data['properties'] = SchemaSaver::normalizeDefaultValues($data['properties']);

		try {
			$this->schemaValidator->validateSchema($data);
		} catch (\Throwable $e) {
			return [$e->getMessage()];
		}

		return [];
	}
}
