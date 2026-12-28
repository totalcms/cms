<?php

namespace TotalCMS\Domain\Collection\Data;

use TotalCMS\Domain\Storage\SerializerFactory;

/**
 * Data object.
 *
 * @SuppressWarnings("PHPMD.ExcessivePublicCount") Every public property is a collection setting stored in .meta.json; splitting them up would split the settings file's shape.
 */
class CollectionData
{
	// Reserved names that cannot be used for collections
	public const RESERVED_NAMES = [
		'extensions',
		'templates',
		'logs',
		'.schemas',
		'schemas',
		// Reserved for the MCP DataView URI namespace (tcms://view/{id}).
		// Without these reservations a customer could create a collection
		// named `view` or `views` whose objects would collide with the
		// per-view resource URIs registered by DataViewResourceRegistrar.
		'view',
		'views',
	];

	public string $id;                        // collection id
	public string $name;                      // collection name
	public string $schema;                    // schema name
	public string $category               = '';             // collection category for grouping in the admin
	public string $url                    = '';                  // collection url to object page minus the slug
	public string $description            = '';          // collection description
	public string $labelPlural            = '';          // custom plural label for collection items
	public string $labelSingular          = '';        // custom singular label for collection items
	public string $sortBy                 = 'id';             // the admin table's default sort, in the query's sort syntax (`-date,title`)
	public bool $queueRebuildOnSave       = false;  // queue a rebuild of the collection
	public bool $prettyUrl                = false;           // use pretty URLs for the collection
	public bool $singleton                = false;           // collection holds exactly one object, edited directly (object id == collection id)
	/**
	 * How objects are stored: `json` (`{id}.json`), `markdown` (`{id}.md`, YAML
	 * frontmatter + `content` body) or `sqlite` (rows of the collection's table,
	 * with no object files). Creation-only; see CollectionFormatConverter.
	 */
	public string $format = self::FORMAT_JSON;

	/** Settings naming the site's own auth pages. */
	public const array AUTH_PAGES = ['loginPage', 'forgotPasswordPage', 'resetPasswordPage'];

	/**
	 * Settings only super admins (and API keys) may change: registration can
	 * hand out access groups, and an auth page decides where people type
	 * their passwords.
	 */
	public const array ADMIN_ONLY_SETTINGS = ['publicRegistration', 'registrationGroups', ...self::AUTH_PAGES];

	public const FORMAT_JSON     = 'json';
	public const FORMAT_MARKDOWN = 'markdown';
	public const FORMAT_SQLITE   = 'sqlite';
	/** @var list<string> */
	public const FORMATS                  = [self::FORMAT_JSON, self::FORMAT_MARKDOWN, self::FORMAT_SQLITE];
	/** Visitors may register through POST /admin/register/{collection}. Counts only on a collection whose schema is `auth` or inherits it; OR-ed with the `auth.publicRegistration` config list; see RegistrationCollections. */
	public bool $publicRegistration       = false;
	public bool $requireEmailVerification = false;     // when true, public registration creates inactive users + sends a verification email
	/**
	 * Access groups given to every registrant, in addition to the global `auth.publicRegistrationGroup`. Submitted `groups` are always ignored.
	 *
	 * @var list<string>
	 */
	public array $registrationGroups = [];
	/** Property holding the owning user's id. Non-empty makes this an owned collection: non-super-admins are scoped to the objects they own and the server stamps their id on create. See OwnerPropertyResolver. */
	public string $ownerProperty          = '';
	/** Auth collection whose members may own objects here. Empty means any auth collection (the owner value is a bare user id, so ids must then be unique across auth collections). See OwnerPropertyResolver::ownerCollection(). */
	public string $ownerCollection        = '';
	/** Auth collection a signed-out visitor signs in to when they open one of this collection's protected files. Empty means the default login. Site Builder pages carry their own. See LoginUrl. */
	public string $accessCollection        = '';
	/** On an auth collection: pages of this site that stand in for the built-in login, forgot password and reset password pages. Empty means the built-in one. See AuthPages. */
	public string $loginPage               = '';
	public string $forgotPasswordPage      = '';
	public string $resetPasswordPage       = '';
	public int $count                      = 0;                    // total number of objects created in this collection
	public int $totalObjects               = -1;                // current number of objects (-1 = not calculated yet)
	/** Set when CollectionRepository recounted totalObjects from disk on this read (a stored 0); never stored. */
	public bool $totalObjectsRecounted     = false;
	public string $lastUpdated             = '';                // ISO 8601 datetime of last object modification (CONTENT timestamp — bumps on every object write)
	public string $updated                 = '';                // ISO 8601 datetime of last SETTINGS change (config timestamp — delta-stamped by CollectionSaver, never moved by content writes; sync diffs on it)

	/** @var array<string> */
	public array $groups = [];        // access groups that can access this collection

	/** @var array<string> */
	public array $publicOperations = [];  // operations allowed publicly (create, read, update, delete)

	/** Public registrations and public creates must pass the form's bot check (honeypot + signed time trap); a body without it is turned away. See BotSubmissionGate. */
	public bool $requireBotProtection = false;

	/** @var array<string,array<string,mixed>> */
	public array $properties = [];        // Rules for fields defined in schemaToMetaProps

	/** @var array<string,array<string,mixed>> */
	public array $customProperties = [];  // Custom properties for specific objects

	/** @var array<string,mixed> */
	public array $formSettings = [];  // Custom settings for the object creation/edit forms

	/** @var array<string,array<string>> */
	public array $manualSort = [];  // Manual sort orders keyed by property name

	/** @var array<string,mixed> */
	public array $sitemap = [];  // Sitemap card settings (enabled, date, frequency, priority, include, exclude)

	/** @var array<string,mixed> */
	public array $feed = [];  // RSS Feed card settings (enabled, name, description, filters, limit, hidden field, field mapping) — see RssBuilder

	/** @var array<string,mixed> */
	public array $mcp = [];  // MCP card settings (access, description, resource). All editions; writes need Pro — see EditionFeature::MCP_SERVER.

	/** @var array<string,mixed> */
	public array $seo = [];  // SEO card settings (type, title, description, image — the JSON-LD type and which properties supply the title/description/image)

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		if (!$this->isValid()) {
			throw new \RuntimeException('CollectionData is not valid.');
		}
		$defaultDescription = "A collection of {$this->id} objects that conform to the {$this->schema} schema.";

		// Get default labels for the schema if not explicitly set
		$defaultLabels = self::getDefaultLabelsForSchema($this->schema);

		$description   = $this->description === '' ? $defaultDescription : $this->description;
		$labelPlural   = $this->labelPlural === '' ? $defaultLabels['labelPlural'] : $this->labelPlural;
		$labelSingular = $this->labelSingular === '' ? $defaultLabels['labelSingular'] : $this->labelSingular;

		/** @phpstan-ignore nullCoalesce.property */
		$collection         = [
			'id'                        => $this->id,
			'schema'                    => $this->schema,
			'name'                      => $this->name ?? ucfirst($this->id),
			'description'               => $description,
			'url'                       => $this->url,
			'category'                  => $this->category,
			'labelPlural'               => $labelPlural,
			'labelSingular'             => $labelSingular,
			'groups'                    => $this->groups,
			'publicOperations'          => $this->publicOperations,
			'requireBotProtection'      => $this->requireBotProtection,
			'sortBy'                    => $this->sortBy,
			'prettyUrl'                 => $this->prettyUrl,
			'singleton'                 => $this->singleton,
			'format'                    => $this->format,
			'publicRegistration'        => $this->publicRegistration,
			'requireEmailVerification'  => $this->requireEmailVerification,
			'registrationGroups'        => $this->registrationGroups,
			'ownerProperty'             => $this->ownerProperty,
			'ownerCollection'           => $this->ownerCollection,
			'accessCollection'          => $this->accessCollection,
			'queueRebuildOnSave'        => $this->queueRebuildOnSave,
			'count'                     => $this->count,
			'totalObjects'              => max($this->totalObjects, 0),
			'lastUpdated'               => $this->lastUpdated,
		];

		// Only include updated once stamped — pre-existing meta files without
		// one round-trip unchanged (same contract as SchemaData::updated).
		if ($this->updated !== '') {
			$collection['updated'] = $this->updated;
		}

		foreach (self::AUTH_PAGES as $key) {
			if ($this->{$key} !== '') {
				$collection[$key] = $this->{$key};
			}
		}

		if ($this->properties !== []) {
			$collection['properties'] = $this->properties;
		}

		if ($this->customProperties !== []) {
			$collection['customProperties'] = $this->customProperties;
		}

		if ($this->formSettings !== []) {
			$collection['formSettings'] = $this->formSettings;
		}

		if ($this->manualSort !== []) {
			$collection['manualSort'] = $this->manualSort;
		}

		if ($this->sitemap !== []) {
			$collection['sitemap'] = $this->sitemap;
		}

		if ($this->feed !== []) {
			$collection['feed'] = $this->feed;
		}

		if ($this->mcp !== []) {
			$collection['mcp'] = $this->mcp;
		}

		if ($this->seo !== []) {
			$collection['seo'] = $this->seo;
		}

		return $collection;
	}

	public function isValid(): bool
	{
		return isset($this->id) && isset($this->schema);
	}

	public function isMarkdown(): bool
	{
		return $this->format === self::FORMAT_MARKDOWN;
	}

	/**
	 * The collection's table is its data: there are no object files, and the
	 * table can never be rebuilt from anything else.
	 */
	public function isSqlite(): bool
	{
		return $this->format === self::FORMAT_SQLITE;
	}

	public function toJson(): string
	{
		return SerializerFactory::json()->serialize($this->toArray(), 'json', ['json_encode_options' => JSON_PRETTY_PRINT]);
	}

	/**
	 * @param array<string,array<string,mixed>> $schema
	 *
	 * @return array<string,mixed>
	 */
	public static function schemaToMetaProps(array $schema): array
	{
		$metaProps = ['label', 'help', 'placeholder', 'field', 'options', 'settings'];

		foreach ($schema as $key => $prop) {
			// Only keep the meta properties that we need from the schema
			$schema[$key] = array_filter($prop, fn ($key): bool => in_array($key, $metaProps), ARRAY_FILTER_USE_KEY);
		}

		return $schema;
	}

	public static function objectUrl(CollectionData $collectionData, string $id): string
	{
		if ($collectionData->url === '') {
			return '';
		}

		if ($collectionData->prettyUrl) {
			return sprintf('%s/%s', self::prettyUrlBase($collectionData->url), $id);
		}

		return sprintf('%s?id=%s', $collectionData->url, $id);
	}

	/**
	 * Base path for pretty object URLs. A collection URL pointing at the page
	 * file (`/blog/post.php`) would otherwise produce PATH_INFO-style links
	 * (`/blog/post.php/my-slug`) that the rewrite rules from Utilities → Rewrite Rules
	 * never match — the rules anchor at the folder and only use the `.php`
	 * path as the rewrite target. Pretty links anchor at the folder too.
	 * Query-string URLs keep the filename; only pretty generation strips it.
	 */
	public static function prettyUrlBase(string $url): string
	{
		$url = rtrim($url, '/');

		if (str_ends_with(strtolower($url), '.php')) {
			return rtrim(dirname($url), '/');
		}

		return $url;
	}

	/**
	 * @return array{labelPlural: string, labelSingular: string, name?: string}
	 */
	public static function getDefaultLabelsForSchema(string $schemaId): array
	{
		$defaults = [
			'auth'         => ['labelPlural' => 'Users', 'labelSingular' => 'User'],
			'automations'  => ['labelPlural' => 'Automations', 'labelSingular' => 'Automation'],
			'blog'         => ['labelPlural' => 'Posts', 'labelSingular' => 'Post'],
			'blogdown'     => ['labelPlural' => 'Posts', 'labelSingular' => 'Post'],
			'code'         => ['labelPlural' => 'Snippets', 'labelSingular' => 'Snippet'],
			'playground'   => ['labelPlural' => 'Snippets', 'labelSingular' => 'Snippet'],
			'mailer'       => ['labelPlural' => 'Emails', 'labelSingular' => 'Email'],
			'mcp-prompt'   => ['labelPlural' => 'Prompts', 'labelSingular' => 'Prompt', 'name' => 'MCP Prompts'],
			'color'        => ['labelPlural' => 'Colors', 'labelSingular' => 'Color'],
			'comments'     => ['labelPlural' => 'Comments', 'labelSingular' => 'Comment'],
			'date'         => ['labelPlural' => 'Dates', 'labelSingular' => 'Date'],
			'depot'        => ['labelPlural' => 'Depots', 'labelSingular' => 'Depot'],
			'email'        => ['labelPlural' => 'Emails', 'labelSingular' => 'Email'],
			'feed'         => ['labelPlural' => 'Posts', 'labelSingular' => 'Post'],
			'file'         => ['labelPlural' => 'Files', 'labelSingular' => 'File'],
			'gallery'      => ['labelPlural' => 'Galleries', 'labelSingular' => 'Gallery'],
			'image'        => ['labelPlural' => 'Images', 'labelSingular' => 'Image'],
			'number'       => ['labelPlural' => 'Numbers', 'labelSingular' => 'Number'],
			'reviews'      => ['labelPlural' => 'Reviews', 'labelSingular' => 'Review'],
			'builder-page' => ['labelPlural' => 'Pages', 'labelSingular' => 'Page'],
			'seo-site'     => ['labelPlural' => 'Site SEO', 'labelSingular' => 'Site SEO', 'name' => 'Site SEO'],
			'styledtext'   => ['labelPlural' => 'Content', 'labelSingular' => 'Styled Text'],
			'svg'          => ['labelPlural' => 'SVGs', 'labelSingular' => 'SVG'],
			'text'         => ['labelPlural' => 'Content', 'labelSingular' => 'Text'],
			'toggle'       => ['labelPlural' => 'Toggles', 'labelSingular' => 'Toggle'],
			'url'          => ['labelPlural' => 'URLs', 'labelSingular' => 'URL'],
			'video'        => ['labelPlural' => 'Videos', 'labelSingular' => 'Video'],
		];

		return $defaults[$schemaId] ?? ['labelPlural' => '', 'labelSingular' => ''];
	}

	/**
	 * The stored form of a submitted `publicRegistration`: true only for
	 * true, 1, "1", "true", "on" and "yes"; anything else is false. The
	 * serializer would cast "false" to true, so CollectionSaver applies this
	 * before storing, and CollectionMetaAccessMiddleware compares with it, so
	 * the gate and storage can never disagree.
	 */
	public static function normalizePublicRegistration(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}

		if (!is_int($value) && !is_string($value)) {
			return false;
		}

		return filter_var($value, FILTER_VALIDATE_BOOLEAN);
	}

	/**
	 * The stored form of a submitted `registrationGroups`: trimmed, non-empty,
	 * deduplicated strings in submitted order. Anything that is not an array
	 * is [] and non-string items are dropped. Shared with
	 * CollectionMetaAccessMiddleware for the same reason as above.
	 *
	 * @return list<string>
	 */
	public static function normalizeRegistrationGroups(mixed $value): array
	{
		if (!is_array($value)) {
			return [];
		}

		$groups = [];
		foreach ($value as $item) {
			if (is_string($item) && trim($item) !== '') {
				$groups[] = trim($item);
			}
		}

		return array_values(array_unique($groups));
	}

	/**
	 * The stored form of a submitted auth page: a path on this site, so a
	 * full address pasted from one environment works on the others. Shared
	 * with CollectionMetaAccessMiddleware for the same reason as above.
	 */
	public static function normalizeAuthPage(mixed $value): string
	{
		return is_string($value) ? self::normalizeUrlToPath(trim($value)) : '';
	}

	/**
	 * Normalize a URL to just the path component.
	 * Strips the scheme and domain if present.
	 *
	 * Examples:
	 *   https://example.com/page/ => /page/
	 *   /page/ => /page/
	 *   page/ => /page/
	 */
	public static function normalizeUrlToPath(string $url): string
	{
		if ($url === '') {
			return '';
		}

		// Parse the URL to extract just the path
		$parsed = parse_url($url);

		// If it has a host, it's a full URL - extract just the path
		if (isset($parsed['host'])) {
			$path = $parsed['path'] ?? '/';
		} else {
			// No host means it's already a path (or relative)
			$path = $url;
		}

		// Ensure path starts with /
		if ($path !== '' && $path[0] !== '/') {
			return '/' . $path;
		}

		return $path;
	}
}
