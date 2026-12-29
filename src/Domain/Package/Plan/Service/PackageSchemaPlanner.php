<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Plan\Service;

use TotalCMS\Domain\Package\Export\Service\ShareRules;
use TotalCMS\Domain\Package\Install\Data\PackagePreview;
use TotalCMS\Domain\Package\Plan\Data\PlanDraft;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * The schemas a JumpStart brings: which are new, which the site keeps its
 * own of, which replace the site's when the operator asked for that, and
 * which are left out because a schema they rest on is.
 */
readonly class PackageSchemaPlanner
{
	public function __construct(private SchemaFetcher $schemas)
	{
	}

	/**
	 * @param array<string,mixed>               $definition
	 * @param array<string,array<string,mixed>> $packageSchemas
	 *
	 * @return array<string,mixed>
	 */
	public function plan(array $definition, array $packageSchemas, PlanDraft $draft): array
	{
		foreach ($packageSchemas as $id => $schema) {
			if (!in_array($id, SchemaData::RESERVED_SCHEMAS, true) && !$this->schemas->schemaExists($id)) {
				$draft->newSchemas[$id] = true;
			}
		}
		$this->dropSchemasLeftOut($packageSchemas, $draft);

		$kept = [];
		foreach (PlanDraft::entries($definition['schemas'] ?? null) as $schema) {
			$id = (string)($schema['id'] ?? '');
			if ($id !== '' && $this->offerSchema($id, $schema, $draft)) {
				$kept[] = $schema;
			}
		}

		if (array_key_exists('schemas', $definition)) {
			$definition['schemas'] = $kept;
		}

		return $definition;
	}

	/**
	 * Before any row is offered, work out which new schemas are left out: the
	 * unticked ones, and every schema that inherits from one or uses one for
	 * a card or a deck. A file may list a schema before the one it needs, so
	 * this cannot be done row by row.
	 *
	 * @param array<string,array<string,mixed>> $packageSchemas
	 */
	private function dropSchemasLeftOut(array $packageSchemas, PlanDraft $draft): void
	{
		do {
			$changed = false;
			foreach (array_keys($draft->newSchemas) as $id) {
				$key = "schema:{$id}";
				if ($draft->isDropped($key)) {
					continue;
				}
				if ($draft->choices->skips($key) || array_any($this->schemaNeeds($packageSchemas[$id], $draft), $draft->isDropped(...))) {
					$draft->drop($key);
					$changed = true;
				}
			}
		} while ($changed);
	}

	/**
	 * @param array<string,mixed> $schema
	 *
	 * @return bool whether the schema is installed
	 */
	private function offerSchema(string $id, array $schema, PlanDraft $draft): bool
	{
		if (in_array($id, SchemaData::RESERVED_SCHEMAS, true)) {
			$draft->note('schema', $id, PackagePreview::STATE_REFUSED, 'A built-in schema cannot be replaced.');

			return false;
		}

		$key = "schema:{$id}";
		if ($this->schemas->schemaExists($id)) {
			if (!$draft->choices->replace) {
				$draft->note('schema', $id, PackagePreview::STATE_EXISTS, 'Your schema is kept as it is.');

				return false;
			}

			$installed = $draft->offer('schema', $id, PackagePreview::STATE_UPDATE, 'Replaces your schema. Objects saved with it are not changed.', $key);
		} else {
			$installed = $draft->offer('schema', $id, PackagePreview::STATE_NEW, '', $key, $this->schemaNeeds($schema, $draft));
		}

		if ($installed && SchemaData::isSystemCollection($id)) {
			$draft->trust(sprintf('The schema "%s" belongs to a collection that runs code.', $id));
		}

		return $installed;
	}

	/**
	 * The new schemas this one cannot work without: its parents, and the
	 * schemas of its cards and decks.
	 *
	 * @param array<string,mixed> $schema
	 *
	 * @return list<string> row keys
	 */
	private function schemaNeeds(array $schema, PlanDraft $draft): array
	{
		$ids = is_array($schema['inheritFrom'] ?? null) ? $schema['inheritFrom'] : [];
		foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $property) {
			// Read as the export reads it ({@see ShareRules}), so a schema the export followed is a need here.
			$ref = is_array($property) ? PropertyDefinition::extractSchemaRef($property) : null;
			if ($ref !== null) {
				$ids[] = SchemaFetcher::extractSchemaId($ref);
			}
		}

		$needs = [];
		foreach ($ids as $id) {
			if (is_string($id) && isset($draft->newSchemas[$id]) && $id !== ($schema['id'] ?? null)) {
				$needs[] = "schema:{$id}";
			}
		}

		return array_values(array_unique($needs));
	}
}
