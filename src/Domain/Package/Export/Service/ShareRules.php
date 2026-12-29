<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Export\Service;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Playground\Data\PlaygroundData;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * What may leave a site in a share, and what never does.
 *
 * A share is a JumpStart package somebody hands to a stranger, so the rules
 * are a list of what is allowed, not of what is forbidden: a collection
 * setting or a kind of collection added later stays home until it is named
 * here.
 */
final readonly class ShareRules
{
	/**
	 * The settings of a collection that describe it. Who may reach it (access
	 * groups, public writing, registration, ownership), how it is stored, and
	 * what it publishes (feed, sitemap, SEO, MCP) are the receiving site's to
	 * decide, so they do not travel.
	 *
	 * @var list<string>
	 */
	public const array COLLECTION_SETTINGS = [
		'id', 'schema', 'name', 'description', 'url', 'category', 'labelPlural', 'labelSingular',
		'sortBy', 'prettyUrl', 'singleton', 'properties', 'customProperties', 'formSettings',
	];

	/** The one thing the public may do in a shared collection: read it, when the owner's does. */
	public const string PUBLIC_READ = 'read';

	private const string AUTH_SCHEMA = 'auth';

	private const string PAGE_SCHEMA = 'builder-page';

	/**
	 * Collections that are how a site runs, by their schema: mail templates,
	 * prompts, data views, automations and the site's own settings.
	 *
	 * @var list<string>
	 */
	private const array MACHINERY_SCHEMAS = [
		'mailer', 'mcp-prompt', 'mcp-collection', 'mcp-tool', 'dataviews', 'automations',
		'seo-site', 'playground', 'totalcms',
	];

	public function __construct(
		private SchemaFetcher $schemas,
	) {
	}

	/**
	 * Why this collection cannot be shared, in a sentence. Empty when it can.
	 */
	public function against(CollectionData $collection): string
	{
		$schema = $collection->schema;

		if ($this->schemas->inheritsAny($schema, [self::AUTH_SCHEMA])) {
			return 'It holds user accounts.';
		}
		if (SchemaData::isCommerceSchema($schema) || $this->schemas->inheritsAny($schema, SchemaData::COMMERCE_SCHEMAS)) {
			return 'It belongs to Commerce. Orders, customers and products stay on this site.';
		}
		if ($this->schemas->inheritsAny($schema, [self::PAGE_SCHEMA])) {
			return 'Pages need their templates, and templates are code. Pages travel in a theme.';
		}
		if ($collection->id === PlaygroundData::COLLECTION_ID || $this->schemas->inheritsAny($schema, self::MACHINERY_SCHEMAS)) {
			return 'It is part of how this site runs, not content.';
		}
		if (!$this->schemas->isCustomSchema($schema) && !in_array($schema, SchemaData::RESERVED_SCHEMAS, true)) {
			return 'Its schema comes from an extension, which the other site would need first.';
		}

		return '';
	}

	/**
	 * The collection's settings as they travel: only the keys that describe
	 * it, and public reading when the owner's collection has it. Public
	 * creating, updating and deleting never travel: a share must not open a
	 * stranger's site to writing.
	 *
	 * @return array<string,mixed>
	 */
	public function settings(CollectionData $collection): array
	{
		$settings = array_intersect_key($collection->toArray(), array_flip(self::COLLECTION_SETTINGS));

		if (in_array(self::PUBLIC_READ, array_map(strtolower(...), $collection->publicOperations), true)) {
			$settings['publicOperations'] = [self::PUBLIC_READ];
		}

		return $settings;
	}

	/**
	 * The schemas that follow the chosen collections: each collection's own,
	 * the ones it inherits from, and the ones its cards and decks are made
	 * of. Parents and parts come first, so each is there when the next needs
	 * it. Only schemas made on this site travel: every site has the built-in
	 * ones.
	 *
	 * @param list<string> $schemaIds
	 *
	 * @return list<string>
	 */
	public function schemasBehind(array $schemaIds): array
	{
		$found = [];
		$seen  = [];
		foreach ($schemaIds as $schemaId) {
			$this->follow($schemaId, $found, $seen);
		}

		return $found;
	}

	/**
	 * @param list<string>       $found
	 * @param array<string,true> $seen  every schema looked at, so two that name each other end
	 */
	private function follow(string $schemaId, array &$found, array &$seen): void
	{
		if (isset($seen[$schemaId]) || !$this->schemas->isCustomSchema($schemaId)) {
			return;
		}
		$seen[$schemaId] = true;

		try {
			$schema = $this->schemas->fetchRawSchema($schemaId);
		} catch (\Throwable) {
			return;
		}

		foreach ($schema->inheritFrom as $parent) {
			$this->follow((string)$parent, $found, $seen);
		}
		foreach ($schema->properties as $property) {
			$ref = is_array($property) ? PropertyDefinition::extractSchemaRef($property) : null;
			if ($ref !== null) {
				$this->follow(SchemaFetcher::extractSchemaId($ref), $found, $seen);
			}
		}

		$found[] = $schemaId;
	}
}
