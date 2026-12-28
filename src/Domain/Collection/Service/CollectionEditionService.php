<?php

namespace TotalCMS\Domain\Collection\Service;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\License\Data\Edition;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaLister;

/**
 * Service for checking collection accessibility based on license edition.
 *
 * - Blog, blog-legacy, depot schemas require Standard edition
 * - Reviews and comments schemas, and schemas inheriting them, require Standard edition
 * - Custom schemas require Pro edition
 * - All other reserved schemas are available to all editions
 */
readonly class CollectionEditionService
{
	/** Schemas that need the blog edition feature. */
	private const array BLOG_SCHEMAS = ['blog', 'blog-legacy', 'blogdown'];

	/** Schemas that hold reviews and comments; they need the ratings feature. */
	private const array RESPONSE_SCHEMAS = ['reviews', 'comments'];

	public function __construct(
		private EditionFeatureService $editionFeatures,
		private SchemaFetcher $schemaFetcher,
		private SchemaLister $schemaLister,
		private CollectionFetcher $collectionFetcher,
		private CollectionLister $collectionLister,
	) {
	}

	/**
	 * Check if a collection is accessible with current edition.
	 */
	public function isAccessible(string $collectionId): bool
	{
		$collection = $this->collectionFetcher->fetchCollection($collectionId);
		if (!$collection instanceof CollectionData) {
			// Collection doesn't exist - allow through so action can return proper 404
			return true;
		}

		return $this->isSchemaAccessible($collection->schema);
	}

	/**
	 * Check if a schema is accessible with current edition.
	 *
	 * - Blog/blog-legacy schemas require BLOG_SCHEMA feature (Standard+)
	 * - Depot schema requires DEPOT_SCHEMA feature (Standard+)
	 * - Reviews and comments schemas require RATINGS (Standard+); a custom
	 *   schema inheriting one needs CUSTOM_SCHEMAS as well
	 * - Custom schemas require CUSTOM_SCHEMAS feature (Pro)
	 * - All other reserved schemas are always accessible
	 */
	public function isSchemaAccessible(string $schemaId): bool
	{
		// Reviews and comments, before the custom check: an inheritor is
		// custom, and needs both features
		if ($this->schemaFetcher->inheritsAny($schemaId, self::RESPONSE_SCHEMAS)) {
			return $this->editionFeatures->can(EditionFeature::RATINGS)
				&& (!$this->schemaFetcher->isCustomSchema($schemaId) || $this->editionFeatures->can(EditionFeature::CUSTOM_SCHEMAS));
		}

		// Check blog schemas (Standard+)
		if (in_array($schemaId, self::BLOG_SCHEMAS, true)) {
			return $this->editionFeatures->can(EditionFeature::BLOG_SCHEMA);
		}

		// Check depot schema (Standard+)
		if ($schemaId === 'depot') {
			return $this->editionFeatures->can(EditionFeature::DEPOT_SCHEMA);
		}

		// Check custom schemas (Pro)
		if ($this->schemaFetcher->isCustomSchema($schemaId)) {
			return $this->editionFeatures->can(EditionFeature::CUSTOM_SCHEMAS);
		}

		// All other reserved schemas are always accessible
		return true;
	}

	/**
	 * Get list of inaccessible collections (for dashboard alert).
	 *
	 * @return array<CollectionData>
	 */
	public function getInaccessibleCollections(): array
	{
		$inaccessible = [];
		foreach ($this->collectionLister->listAllCollections() as $collection) {
			if (!$this->isSchemaAccessible($collection->schema)) {
				$inaccessible[] = $collection;
			}
		}

		return $inaccessible;
	}

	/**
	 * Check if there are any inaccessible collections.
	 */
	public function hasInaccessibleCollections(): bool
	{
		return count($this->getInaccessibleCollections()) > 0;
	}

	/**
	 * Get list of inaccessible schemas (for admin alerts).
	 *
	 * @return array<string> Schema IDs that are inaccessible
	 */
	public function getInaccessibleSchemas(): array
	{
		$inaccessible = [];

		// Check blog schemas
		foreach (self::BLOG_SCHEMAS as $schemaId) {
			if (!$this->isSchemaAccessible($schemaId)) {
				$inaccessible[] = $schemaId;
			}
		}

		// Check depot schema
		if (!$this->isSchemaAccessible('depot')) {
			$inaccessible[] = 'depot';
		}

		// Check the reviews and comments schemas
		foreach (self::RESPONSE_SCHEMAS as $schemaId) {
			if (!$this->isSchemaAccessible($schemaId)) {
				$inaccessible[] = $schemaId;
			}
		}

		// Check all custom schemas
		foreach ($this->schemaLister->listCustomSchemas() as $schema) {
			if (!$this->isSchemaAccessible($schema->id)) {
				$inaccessible[] = $schema->id;
			}
		}

		return $inaccessible;
	}

	/**
	 * Check if there are any inaccessible schemas.
	 */
	public function hasInaccessibleSchemas(): bool
	{
		return count($this->getInaccessibleSchemas()) > 0;
	}

	/**
	 * Get the required edition for a schema.
	 *
	 * @return Edition|null The required edition, or null if accessible to all editions
	 */
	public function getRequiredEditionForSchema(string $schemaId): ?Edition
	{
		// Blog schemas require Standard
		if (in_array($schemaId, self::BLOG_SCHEMAS, true)) {
			return Edition::STANDARD;
		}

		// Depot schema requires Standard
		if ($schemaId === 'depot') {
			return Edition::STANDARD;
		}

		// Custom schemas require Pro
		if ($this->schemaFetcher->isCustomSchema($schemaId)) {
			return Edition::PRO;
		}

		// Reviews and comments require Standard
		if (in_array($schemaId, self::RESPONSE_SCHEMAS, true)) {
			return Edition::STANDARD;
		}

		// Reserved schemas are available to all editions
		return null;
	}

	/**
	 * Get the required edition for a collection.
	 *
	 * @return Edition|null The required edition, or null if accessible to all editions
	 */
	public function getRequiredEditionForCollection(string $collectionId): ?Edition
	{
		$collection = $this->collectionFetcher->fetchCollection($collectionId);
		if (!$collection instanceof CollectionData) {
			return null;
		}

		return $this->getRequiredEditionForSchema($collection->schema);
	}
}
