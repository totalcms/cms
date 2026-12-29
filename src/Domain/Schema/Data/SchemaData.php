<?php

namespace TotalCMS\Domain\Schema\Data;

use TotalCMS\Domain\Schema\Service\SchemaTransformer;
use TotalCMS\Domain\Storage\SerializerFactory;

/**
 * Schema Data object.
 */
class SchemaData
{
	public const SCHEMA_PREFIX        = 'https://www.totalcms.co/schemas/';
	public const SCHEMA_CUSTOM_PREFIX = 'https://www.totalcms.co/schemas/custom/';
	public const SCHEMA_VERSION       = 'https://json-schema.org/draft/2020-12/schema';

	/** How many levels of parents `inheritFrom` follows, everywhere it is walked. */
	public const MAX_INHERIT_DEPTH = 5;

	/**
	 * Bumped when the flattened shape changes, so a cache written by an older
	 * version is never read back after an update.
	 */
	private const string FLATTENED_CACHE_VERSION = 'v3';
	public const RESERVED_NAMES                  = [
		'collection',
		'jumpstart',
		'new', // not allowed for /admin url routes
		'schema',
		'template',
	];
	public const RESERVED_SCHEMAS = [
		'auth',
		'automation-trigger',
		'automations',
		'blog-legacy',
		'blog',
		'blogdown',
		'code',
		'color',
		'comments',
		'commerce-address',
		'commerce-cart',
		'commerce-collections',
		'commerce-discount',
		'commerce-line-item',
		'commerce-order',
		'commerce-product',
		'commerce-product-base',
		'commerce-product-digital',
		'commerce-product-inventory',
		'commerce-product-subscription',
		'commerce-product-variants',
		'commerce-shipping-zone',
		'commerce-subscription',
		'commerce-tax-rate',
		'commerce-transaction',
		'commerce-variant',
		'date',
		'dataviews',
		'depot',
		'email',
		'feed',
		'feed-collection',
		'file',
		'gallery',
		'image',
		'mailer',
		'mcp-collection',
		'mcp-prompt',
		'mcp-prompt-arg',
		'mcp-property',
		'mcp-tool',
		'number',
		'builder-page',
		'playground',
		'postal-address',
		'preset-item',
		'reviews',
		'seo',
		'seo-collection',
		'seo-site',
		'sitemap-meta',
		'styledtext',
		'svg',
		'text',
		'toggle',
		'totalcms',
		'totalcms-item',
		'url',
		'video',
	];

	/**
	 * The schemas Commerce ships. Their collections are created by
	 * `tcms commerce:install`, not by Setup Default Collections.
	 *
	 * @var list<string>
	 */
	public const COMMERCE_SCHEMAS = [
		'commerce-product', 'commerce-variant', 'commerce-order', 'commerce-line-item', 'commerce-address',
		'commerce-transaction', 'commerce-cart', 'commerce-discount', 'commerce-subscription',
	];

	/**
	 * The parts of Settings → Commerce: schemas a deck or a card there is made of.
	 *
	 * @var list<string>
	 */
	public const COMMERCE_SETTINGS_SCHEMAS = ['commerce-tax-rate', 'commerce-shipping-zone', 'commerce-collections'];

	/**
	 * The parts commerce-product inherits, in the order it inherits them. A
	 * product schema of a site's own can inherit only the parts it needs.
	 * Not collections: nothing is stored on them.
	 *
	 * @var list<string>
	 */
	public const COMMERCE_PRODUCT_PARTS = [
		'commerce-product-base', 'commerce-product-subscription', 'commerce-product-inventory', 'commerce-product-variants', 'commerce-product-digital',
	];

	/**
	 * Written only by the commerce engine: nobody writes these through the
	 * ordinary API or admin, and the public never reads them.
	 *
	 * @var list<string>
	 */
	public const COMMERCE_PRIVATE_SCHEMAS = ['commerce-order', 'commerce-transaction', 'commerce-cart', 'commerce-subscription'];

	/**
	 * Staff write these like any collection, but the public never reads them:
	 * a readable discounts collection would list every code.
	 *
	 * @var list<string>
	 */
	public const COMMERCE_SECRET_SCHEMAS = ['commerce-discount'];

	/**
	 * Reserved schemas that "Setup Default Collections" provisions a collection
	 * for. An explicit list, NOT every reserved schema.
	 *
	 * Many reserved schemas exist only to be embedded in another schema via
	 * `schemaref` — automation triggers, the MCP sub-objects, sitemap meta — and
	 * provisioning a top-level collection for those produces junk collections
	 * the operator never asked for. An embedded schema is structurally identical
	 * to a standalone one (both declare id/type/properties/index), so there is
	 * nothing to detect; membership has to be declared.
	 *
	 * `builder-page` is absent on purpose: BuilderInstaller provisions it as
	 * `builder-pages`, under a collection id that differs from the schema id.
	 *
	 * Excluding a schema here does NOT stop anyone creating that collection by
	 * hand — this governs only what the setup action provisions up front.
	 *
	 * tests/Unit/Schema/DefaultCollectionsTest.php fails if a newly added
	 * reserved schema is left unclassified.
	 *
	 * @var list<string>
	 */
	public const DEFAULT_COLLECTIONS = [
		'auth',
		'automations',
		'blog',
		'code',
		'color',
		'date',
		'dataviews',
		'depot',
		'email',
		'feed',
		'file',
		'gallery',
		'image',
		'mailer',
		'mcp-prompt',
		'number',
		'playground',
		'seo-site',
		'styledtext',
		'svg',
		'text',
		'toggle',
		'url',
		'video',
	];

	/**
	 * Reserved collections that are provisioned with `singleton` on, so their
	 * one record sits at the collection id.
	 *
	 * @var list<string>
	 */
	public const SINGLETON_COLLECTIONS = [
		'seo-site',
	];

	/**
	 * Reserved schemas that exist purely as reference/example definitions.
	 * They are registered and URL-resolvable (so schema tooling, the schema
	 * editor, and `schemaref` can see them) but can NEVER back a collection —
	 * every collection-creation path rejects them.
	 *
	 * @var list<string>
	 */
	public const REFERENCE_SCHEMAS = [
		'totalcms',
		'totalcms-item',
	];

	public static function isReferenceSchema(string $schemaId): bool
	{
		return in_array($schemaId, self::REFERENCE_SCHEMAS, true);
	}

	/**
	 * The cache key of a schema's flattened (inheritance resolved) form. The
	 * one place it is built, so the fetcher that writes it and everything that
	 * clears it cannot drift apart.
	 */
	public static function flattenedCacheKey(string $schemaId): string
	{
		return 'schema_flattened:' . self::FLATTENED_CACHE_VERSION . ':' . $schemaId;
	}

	/**
	 * Reserved collections that can execute code or carry security-sensitive
	 * config, and are therefore writable through the generic object API only by
	 * a super-admin (their admin UI is already AdminOnly-gated). `automations`
	 * ships an `external mode:php` handler field — a direct RCE vector.
	 *
	 * @var list<string>
	 */
	public const SYSTEM_COLLECTIONS = [
		'automations',
	];

	/**
	 * Whether the given collection id is a code-executing / security-sensitive
	 * system collection. Writes to these require a super-admin (see
	 * SystemCollectionGuardMiddleware and JumpStartImporter).
	 */
	public static function isSystemCollection(string $id): bool
	{
		return in_array($id, self::SYSTEM_COLLECTIONS, true);
	}

	/**
	 * Whether the schema is part of Commerce. A site without the Commerce
	 * add-on is not shown these (see SchemaLister).
	 */
	public static function isCommerceSchema(string $schema): bool
	{
		return in_array($schema, self::COMMERCE_SCHEMAS, true)
			|| in_array($schema, self::COMMERCE_SETTINGS_SCHEMAS, true)
			|| in_array($schema, self::COMMERCE_PRODUCT_PARTS, true);
	}

	/**
	 * Whether $schema is one of the store's own record schemas: orders,
	 * transactions, carts and subscriptions. By id, for code that has no
	 * schema in hand; whether a collection is written by the site alone is
	 * {@see self::ownedBySystem()}.
	 */
	public static function isSystemOnly(string $schema): bool
	{
		return in_array($schema, self::COMMERCE_PRIVATE_SCHEMAS, true);
	}

	/**
	 * Whether only the site itself writes objects on this schema: one of the
	 * store's record schemas, or a schema flagged `"systemOnly": true`. Ask it
	 * of a schema with its inheritance resolved. The one definition: the
	 * access guard refuses every other writer by it, and the listeners that
	 * report content changes leave these writes alone by it.
	 */
	public function ownedBySystem(): bool
	{
		return $this->systemOnly || self::isSystemOnly($this->id);
	}

	/**
	 * Whether objects on this schema are left out of object backups. A
	 * store's cart is saved on every change a signed-in customer makes to
	 * it, and is priced again from the catalog each time it is read: an old
	 * copy of one is of no use, and keeping them only fills the disk.
	 */
	public static function keepsNoHistory(string $schema): bool
	{
		return $schema === 'commerce-cart';
	}

	public const PROPERTY_TYPES = [
		'array',
		'boolean',
		'card',
		'code',
		'color',
		'comments',
		'date',
		'deck',
		'depot',
		'email',
		'file',
		'gallery',
		'image',
		'integer',
		'json',
		'list',
		'localizedtext',
		'number',
		'password',
		'phone',
		'rating',
		'slug',
		'string',
		'svg',
		'time',
		'url',
		'video',
	];

	/**
	 * Form-field types (the `field` key in property definitions) that have a
	 * meaningful include/exclude filter semantics. The truth is editorial —
	 * `ObjectFilter` can technically match a string against any scalar, but
	 * filtering on a styledtext blob or a media field by string equality is
	 * never useful. Container/blob fields (`card`, `deck`, `image`, `gallery`,
	 * `depot`, `file`, `svg`, `json`) are deliberately excluded.
	 *
	 * Consumed via `ObjectFilter::isFilterableType()`. Per-property operator
	 * overrides (e.g. `mcp.filterable: false`) win at the McpSchemaResolver
	 * layer; this constant only describes the default when none is set.
	 */
	public const FILTERABLE_FIELD_TYPES = [
		'text', 'textarea', 'styledtext', 'select', 'toggle', 'checkbox', 'time',
		'number', 'range', 'date', 'datetime', 'slug', 'string', 'id', 'email', 'url', 'phone',
	];

	/**
	 * Form-field types with a well-defined sort order. Strictly numeric and
	 * temporal types plus `id` (the slug-like primary key — `sort=id:asc` is
	 * the natural deterministic fallback when no other sortable column exists).
	 *
	 * Text-shaped types are intentionally absent: lexicographic sorting of
	 * styledtext / textarea bodies is rarely what callers want. Operators can
	 * still opt in per-property via `mcp.sortable: true`.
	 *
	 * Consumed via `CollectionSorter::isSortableType()`.
	 */
	public const SORTABLE_FIELD_TYPES = [
		'number', 'range', 'date', 'datetime', 'id',
	];

	/**
	 * Form-field types that hold credential / secret values. Properties using
	 * these types default to `mcp.expose: false` — they never appear in MCP
	 * responses unless the operator explicitly sets `mcp.expose: true`.
	 *
	 * The defensive default catches the common case (password hashes, API
	 * keys, OAuth tokens stored in plain text via SecretField) without
	 * requiring every operator to remember to opt out per-schema.
	 *
	 * Consumed via `McpSchemaResolver::isPropertyExposed()`.
	 */
	public const SENSITIVE_FIELD_TYPES = [
		'password',
		'secret',
	];
	public const PROPERTY_TYPE_TO_REF = [
		'card'          => 'https://www.totalcms.co/schemas/properties/card.json',
		'code'          => 'https://www.totalcms.co/schemas/properties/code.json',
		'color'         => 'https://www.totalcms.co/schemas/properties/color.json',
		'comments'      => 'https://www.totalcms.co/schemas/properties/comments.json',
		'date'          => 'https://www.totalcms.co/schemas/properties/date.json',
		'deck'          => 'https://www.totalcms.co/schemas/properties/deck.json',
		'depot'         => 'https://www.totalcms.co/schemas/properties/depot.json',
		'email'         => 'https://www.totalcms.co/schemas/properties/email.json',
		'file'          => 'https://www.totalcms.co/schemas/properties/file.json',
		'gallery'       => 'https://www.totalcms.co/schemas/properties/gallery.json',
		'image'         => 'https://www.totalcms.co/schemas/properties/image.json',
		'json'          => 'https://www.totalcms.co/schemas/properties/json.json',
		'list'          => 'https://www.totalcms.co/schemas/properties/list.json',
		'localizedtext' => 'https://www.totalcms.co/schemas/properties/localizedtext.json',
		'password'      => 'https://www.totalcms.co/schemas/properties/password.json',
		'phone'         => 'https://www.totalcms.co/schemas/properties/phone.json',
		'rating'        => 'https://www.totalcms.co/schemas/properties/rating.json',
		'slug'          => 'https://www.totalcms.co/schemas/properties/slug.json',
		'svg'           => 'https://www.totalcms.co/schemas/properties/svg.json',
		'time'          => 'https://www.totalcms.co/schemas/properties/time.json',
		'url'           => 'https://www.totalcms.co/schemas/properties/url.json',
		'video'         => 'https://www.totalcms.co/schemas/properties/video.json',
	];

	/**
	 * Field types whose value only the site writes, whether or not the
	 * property says `"serverOnly": true`: the aggregates kept from an
	 * object's reviews and comments. SchemaSaver writes the flag into a
	 * schema it saves; AccessGuard holds the value for a schema file that
	 * never passed the saver (a reserved schema, one an extension ships).
	 *
	 * @var list<string>
	 */
	public const SERVER_OWNED_FIELDS = ['comments', 'like', 'rating', 'reviews'];

	public string $id          = '';
	public string $formgrid    = '';
	public string $description = '';
	public string $category    = '';
	/** ISO-8601 timestamp of the last save, maintained by SchemaSaver. */
	public string $updated = '';
	/**
	 * `"systemOnly": true` in the schema file: only the site's own code (the
	 * system actor) writes objects in a collection on this schema. Every
	 * other writer is refused, an admin and an API key included. For an
	 * extension's own records, which it changes through its own actions.
	 * A schema that inherits from a system-only schema is system-only too,
	 * and a save that does not mention the flag keeps it ({@see SchemaSaver}).
	 */
	public bool $systemOnly = false;
	/** @var array<string,mixed> */
	public array $properties = [];
	/** @var array<string> */
	public array $required = [];
	/** @var array<string> */
	public array $index = [];
	/** @var array<string> */
	public array $inheritFrom = [];

	/**
	 * The properties a listing of a collection returns: the id, then the
	 * index list, or every property when the list is empty. Never a password.
	 *
	 * Ask this, not `$index`, whenever the question is "is this property in
	 * a listing?" (can it be filtered, sorted, shown as a table column, used
	 * in a URL). An empty `$index` means every property, not none.
	 *
	 * @return list<string>
	 */
	public function listed(): array
	{
		$names = $this->index === [] ? array_map(strval(...), array_keys($this->properties)) : $this->index;

		$listed = ['id'];
		foreach ($names as $name) {
			$definition = $this->properties[$name] ?? null;
			if ($name === 'id' || (is_array($definition) && PropertyDefinition::fromArray($definition)->isPassword())) {
				continue;
			}
			$listed[] = $name;
		}

		return array_values(array_unique($listed));
	}

	public function lists(string $property): bool
	{
		return in_array($property, $this->listed(), true);
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		// Use custom prefix for non-reserved schemas, default prefix for reserved schemas
		$prefix = in_array($this->id, self::RESERVED_SCHEMAS, true)
			? self::SCHEMA_PREFIX
			: self::SCHEMA_CUSTOM_PREFIX;

		$array = [
			'$schema'     => self::SCHEMA_VERSION,
			'$id'         => $prefix . $this->id . '.json',
			'type'        => 'object',
			'id'          => $this->id,
			'description' => $this->description,
			'properties'  => $this->properties,
			'required'    => $this->required,
			'index'       => $this->index,
		];

		// Only include formgrid if it's not empty
		if ($this->formgrid !== '') {
			$array['formgrid'] = $this->formgrid;
		}

		// Only include updated if it has been stamped — pre-existing schema
		// files without one round-trip unchanged.
		if ($this->updated !== '') {
			$array['updated'] = $this->updated;
		}

		// Only written when set, so every other schema file stays as it is.
		if ($this->systemOnly) {
			$array['systemOnly'] = true;
		}

		// Only include category if it's not empty
		if ($this->category !== '') {
			$array['category'] = $this->category;
		}

		// Only include inheritFrom if it's not empty
		if ($this->inheritFrom !== []) {
			$array['inheritFrom'] = $this->inheritFrom;
		}

		// Apply schema transformations to expand simplified deck syntax
		$transformer = new SchemaTransformer();

		return $transformer->transformSchema($array);
	}

	public function toJson(): string
	{
		return SerializerFactory::json()->serialize($this->toArray(), 'json', ['json_encode_options' => JSON_PRETTY_PRINT]);
	}
}
