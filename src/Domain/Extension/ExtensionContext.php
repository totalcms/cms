<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension;

use Mcp\Schema\Content\PromptMessage;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Enum\Role;
use Mcp\Schema\Prompt;
use Mcp\Schema\ToolAnnotations;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use TotalCMS\Domain\Automation\Service\AutomationQueue;
use TotalCMS\Domain\Builder\PageMiddleware\PageMiddlewareInterface;
use TotalCMS\Domain\Commerce\Contract\CheckoutValidator;
use TotalCMS\Domain\Commerce\Contract\DownloadSource;
use TotalCMS\Domain\Commerce\Contract\PaymentProvider;
use TotalCMS\Domain\Commerce\Contract\PriceResolver;
use TotalCMS\Domain\Extension\Data\AdminNavItem;
use TotalCMS\Domain\Extension\Data\CollectionInstall;
use TotalCMS\Domain\Extension\Data\DashboardWidget;
use TotalCMS\Domain\Extension\Data\ExtensionManifest;
use TotalCMS\Domain\Extension\Service\ExtensionCollectionInstaller;
use TotalCMS\Domain\Extension\Service\ExtensionSettingsManager;
use TotalCMS\Domain\ImageWorks\Contract\ImageFilter;
use TotalCMS\Domain\License\Data\Edition;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\License\Service\ExtensionLicense;
use TotalCMS\Domain\Mcp\Resource\Data\McpResourceDefinition;
use TotalCMS\Domain\Mcp\Resource\Data\McpResourceTemplateDefinition;
use TotalCMS\Domain\Mcp\Tool\Data\McpToolDefinition;
use TotalCMS\Domain\Schema\Repository\SchemaRepository;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Search\Service\SearchProvider;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Support\Config;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The stable API surface for extensions.
 *
 * Extensions interact with Total CMS exclusively through this object.
 * It wraps the DI container and provides curated, versionable methods
 * so that internal changes don't break third-party extensions.
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") one add/get pair per
 *                                                extension point: the class
 *                                                is as long as that list
 */
final class ExtensionContext
{
	/** @var list<TwigFunction> */
	private array $twigFunctions = [];

	/** @var list<TwigFilter> */
	private array $twigFilters = [];

	/** @var array<string,mixed> */
	private array $twigGlobals = [];

	/** @var list<Command> */
	private array $commands = [];

	/** @var list<callable> */
	private array $routes = [];

	/** @var list<callable> */
	private array $publicRoutes = [];

	/** @var list<callable> */
	private array $adminRoutes = [];

	/** @var list<AdminNavItem> */
	private array $adminNavItems = [];

	/** @var list<DashboardWidget> */
	private array $dashboardWidgets = [];

	/** @var array<string,class-string> */
	private array $fieldTypes = [];

	/** @var array<string,string> Field name => default schema property type */
	private array $fieldDefaultTypes = [];

	/** @var list<array{type: string, path: string, position: ?string, module: bool, preload: bool, version: ?string, attributes: array<string,string>}> */
	private array $adminAssets = [];

	/** @var list<array{type: string, path: string, position: ?string, module: bool, preload: bool, version: ?string, attributes: array<string,string>}> */
	private array $frontendAssets = [];

	/** @var array<string,list<array{callable, int}>> */
	private array $eventListeners = [];

	/** @var list<Data\AutomationDefinition> */
	private array $automations = [];

	/** @var array<string,callable> */
	private array $containerDefinitions = [];

	/** @var array<string,string> page-middleware name => container service ID */
	private array $pageMiddleware = [];

	/** @var array<string, Data\FormAction> */
	private array $formActions = [];

	/** @var list<array{name:string, filter:array<string,mixed>|ImageFilter, group:string}> */
	private array $imageFilters = [];

	/** @var list<McpToolDefinition> Tools registered for the MCP server */
	private array $mcpTools = [];

	/** @var list<McpResourceDefinition> Concrete MCP resources */
	private array $mcpResources = [];

	/** @var list<McpResourceTemplateDefinition> MCP resource templates (URI patterns with {placeholder} segments) */
	private array $mcpResourceTemplates = [];

	/** @var list<SearchProvider> */
	private array $searchProviders = [];

	/** @var list<array{resolver: PriceResolver, priority: int}> */
	private array $priceResolvers = [];

	/** @var list<PaymentProvider> */
	private array $paymentProviders = [];

	/** @var list<array{listener: callable, priority: int}> */
	private array $orderBuildingListeners = [];

	/** @var list<CheckoutValidator> */
	private array $checkoutValidators = [];

	/** @var list<DownloadSource> */
	private array $downloadSources = [];

	/** @var list<array{prompt: Prompt, handler: callable, access: string}> Code-defined MCP prompts registered by this extension */
	private array $registeredMcpPrompts = [];

	public function __construct(
		private readonly ExtensionManifest $manifest,
		private readonly string $extensionPath,
		private readonly ContainerInterface $container,
		private readonly ExtensionSettingsManager $settingsManager,
		private readonly LoggerInterface $logger,
	) {
	}

	// -------------------------------------------------------------------------
	// Identity
	// -------------------------------------------------------------------------

	public function extensionId(): string
	{
		return $this->manifest->id;
	}

	/**
	 * Whether the site is licensed for this extension: the edition its
	 * manifest asks for (`min_edition`), and the paid product it names
	 * (`entitlement`), when it names one. Safe to call inside `register()`,
	 * so a paid extension can register nothing on a site that has not bought
	 * it.
	 */
	public function licensed(): bool
	{
		return $this->container->get(ExtensionLicense::class)->allows($this->manifest);
	}

	public function extensionPath(): string
	{
		return $this->extensionPath;
	}

	public function manifest(): ExtensionManifest
	{
		return $this->manifest;
	}

	// -------------------------------------------------------------------------
	// Settings (per-extension config stored in tcms-data)
	// -------------------------------------------------------------------------

	/**
	 * The extension's settings: what the admin saved, over the defaults its
	 * settings schema declares. A setting nobody has saved yet reads as its
	 * schema default, which is what the settings form shows for it.
	 *
	 * @return array<string,mixed>
	 */
	public function settings(): array
	{
		return $this->settingsManager->getSettings($this->manifest->id) + $this->settingDefaults();
	}

	/**
	 * One setting: the saved value, else the default in the settings schema,
	 * else $default.
	 */
	public function setting(string $key, mixed $default = null): mixed
	{
		return $this->settingsManager->getSetting($this->manifest->id, $key) ?? $this->settingDefaults()[$key] ?? $default;
	}

	/**
	 * The defaults the extension's settings schema declares, or none when it
	 * has no schema.
	 *
	 * @return array<string,mixed>
	 */
	private function settingDefaults(): array
	{
		return $this->manifest->settingsSchema === null
			? []
			: $this->settingsManager->schemaDefaults($this->extensionPath . '/' . $this->manifest->settingsSchema);
	}

	// -------------------------------------------------------------------------
	// File storage (per-extension, survives application updates)
	// -------------------------------------------------------------------------

	/**
	 * Per-extension file storage rooted at
	 * `<datadir>/.system/extension-data/{vendor}/{name}/`.
	 *
	 * The sanctioned place to persist files (generated secrets, caches,
	 * state). Prefer this over raw file functions — writes land in a
	 * protected, update-safe location, and your source stays clean on the
	 * pre-enable scan (which flags raw `file_put_contents` as worth a look).
	 */
	public function storage(): ExtensionStorage
	{
		return new ExtensionStorage(
			$this->container->get(StorageAdapterInterface::class),
			(string)$this->container->get(Config::class)->datadir,
			'.system/extension-data/' . $this->manifest->vendor() . '/' . $this->manifest->shortName(),
		);
	}

	// -------------------------------------------------------------------------
	// Logging
	// -------------------------------------------------------------------------

	/**
	 * Get the shared extensions logger.
	 *
	 * Writes to tcms-data/logs/extensions.log on the 'extensions' channel.
	 * Prefix messages with the extension id (or your own tag) so multi-extension
	 * logs remain readable.
	 */
	public function logger(): LoggerInterface
	{
		return $this->logger;
	}

	// -------------------------------------------------------------------------
	// Service resolution (boot phase only)
	// -------------------------------------------------------------------------

	public function get(string $serviceId): mixed
	{
		return $this->container->get($serviceId);
	}

	public function has(string $serviceId): bool
	{
		return $this->container->has($serviceId);
	}

	/**
	 * Install a user-editable schema into tcms-data/.schemas/.
	 *
	 * Use this for schemas the user should be able to customize.
	 * For read-only schemas managed by the extension, place them in the
	 * extension's schemas/ directory instead.
	 *
	 * Only works on Pro edition or higher. Skips silently if schema already exists.
	 *
	 * @param array<string,mixed> $schemaData Schema data with at least 'id' and 'properties'
	 */
	public function installSchema(array $schemaData): void
	{
		if (!$this->container->has(SchemaSaver::class)) {
			return;
		}

		$id = (string)($schemaData['id'] ?? '');
		if ($id === '') {
			return;
		}

		// Extension schemas require Pro edition or higher
		if ($this->container->has(EditionFeatureService::class)) {
			$editionService = $this->container->get(EditionFeatureService::class);
			if ($editionService->getEdition()->level() < Edition::PRO->level()) {
				return;
			}
		}

		$schemaRepo = $this->container->get(SchemaRepository::class);

		// Don't overwrite existing schemas
		if ($schemaRepo->schemaExists($id)) {
			return;
		}

		try {
			$schemaSaver = $this->container->get(SchemaSaver::class);
			$schemaSaver->saveSchema($schemaData);
		} catch (\Throwable $e) {
			$this->logger->error("installSchema failed for '{$id}': " . $e->getMessage());
		}
	}

	/**
	 * Create a collection the extension keeps its records in, unless it is
	 * already there. Call it from boot(), or from a command of your own: it
	 * is safe to run on every request.
	 *
	 * A collection of that id on the same schema is left as it is, whatever
	 * its other settings: once created it is the site owner's to change. On a
	 * site that cannot have the schema (installSchema() skipped it, or the
	 * edition lacks it) nothing is created.
	 *
	 * @param array<string,mixed> $collectionData Collection settings with at least 'id' and 'schema'
	 *
	 * @throws \InvalidArgumentException when 'id' or 'schema' is missing
	 * @throws \DomainException          when a collection of that id exists on another schema, or in another format than a 'format' you name, or the settings are refused
	 *
	 * @return CollectionInstall Created, Existing (it was there, and is left as it is) or Skipped (this site cannot have it)
	 */
	public function installCollection(array $collectionData): CollectionInstall
	{
		return $this->container->get(ExtensionCollectionInstaller::class)->install($this->manifest->id, $collectionData, $this->logger);
	}

	// -------------------------------------------------------------------------
	// Registration methods (register phase)
	// -------------------------------------------------------------------------

	public function addTwigFunction(TwigFunction $function): void
	{
		$this->twigFunctions[] = $function;
	}

	public function addTwigFilter(TwigFilter $filter): void
	{
		$this->twigFilters[] = $filter;
	}

	public function addTwigGlobal(string $name, mixed $value): void
	{
		$this->twigGlobals[$name] = $value;
	}

	public function addCommand(Command $command): void
	{
		$this->commands[] = $command;
	}

	/**
	 * Register an MCP tool exposed at /mcp.
	 *
	 * Strict-deny collision policy: a tool whose name conflicts with a core
	 * tool or another extension's tool is logged and skipped. Pick a vendor-
	 * prefixed name (`acme_search_invoices`) to avoid collisions.
	 *
	 * The `handler` closure is invoked by the SDK using PHP reflection on its
	 * named parameters — define typed string/int/bool/array params that map
	 * one-to-one with your `inputSchema` properties.
	 *
	 * @param string                   $name        Tool name (snake_case)
	 * @param string                   $description Description AI agents read
	 * @param string                   $access      'admin' (visible only to the ADMIN persona), 'public' (visible to
	 *                                              everyone, including unauthenticated MCP callers), or 'authenticated'
	 *                                              (visible to any OAuth-authenticated caller plus admin, but not
	 *                                              unauthenticated/PUBLIC_ callers). An unrecognised value matches none
	 *                                              of these and fails closed to admin-only visibility — see
	 *                                              McpToolDefinition::isVisibleTo().
	 * @param \Closure                 $handler     Invoked with named params from MCP call
	 * @param array<string,mixed>|null $inputSchema JSON Schema for the handler's inputs
	 * @param ToolAnnotations|null     $annotations Read/write/destructive hints — mandatory before Anthropic Directory submission
	 * @param array<string,mixed>|null $outputSchema JSON Schema describing the handler's return shape. Optional but
	 *                                                recommended — lets SDK-aware hosts pre-validate results. Appended
	 *                                                as the last parameter (after $annotations) for backwards
	 *                                                compatibility with existing positional callers.
	 */
	public function registerMcpTool(
		string $name,
		string $description,
		string $access,
		\Closure $handler,
		?array $inputSchema = null,
		?ToolAnnotations $annotations = null,
		?array $outputSchema = null,
	): void {
		$this->mcpTools[] = new McpToolDefinition(
			name: $name,
			description: $description,
			access: $access,
			handler: $handler,
			inputSchema: $inputSchema,
			annotations: $annotations,
			outputSchema: $outputSchema,
		);
	}

	/**
	 * Register an MCP resource — a concrete `tcms://...` or extension-scheme URI
	 * (e.g. `acme://invoices/all`) that the agent can fetch via `resources/read`
	 * or the `get_resource` tool. The handler is invoked with no arguments; its
	 * return value goes through the SDK's ResourceResultFormatter. Return one of:
	 *
	 *   - a string                                → text content (declared mimeType)
	 *   - ['text' => '...', 'mimeType' => '...']  → text content
	 *   - ['blob' => $binary, 'mimeType' => ...]  → binary content
	 *   - any other array                         → JSON-encoded; for JSON
	 *     resources simply return the data array and keep the default
	 *     'application/json' mimeType
	 *
	 * Do NOT return a `['contents' => [...]]` envelope — the formatter treats it
	 * as plain data and JSON-encodes it wholesale, so clients receive your
	 * payload double-wrapped as JSON-in-text instead of the declared mimeType.
	 *
	 * Collision policy: strict deny. An extension URI that collides with a core
	 * resource OR another extension's resource is logged and skipped by
	 * McpExtensionRegistrar — there is no last-wins fallback. Pick a vendor-
	 * prefixed scheme (`acme://...`) to avoid colliding with `tcms://`.
	 *
	 * @param string   $uri         Concrete URI
	 * @param string   $description Description AI agents read
	 * @param \Closure $handler     Invoked with no args; return shapes documented above
	 * @param string   $access      'admin', 'public', or 'authenticated' (default 'public')
	 * @param string   $name        Slug-form identifier shown in resources/list — must match `[A-Za-z0-9_-]+`
	 *                              per MCP SDK validation (no spaces). Defaults to the URI when empty.
	 * @param string   $mimeType    Content type the handler will produce
	 */
	public function registerMcpResource(
		string $uri,
		string $description,
		\Closure $handler,
		string $access = 'public',
		string $name = '',
		string $mimeType = 'application/json',
	): void {
		$this->mcpResources[] = new McpResourceDefinition(
			uri: $uri,
			name: $name !== '' ? $name : $uri,
			description: $description,
			mimeType: $mimeType,
			access: $access,
			handler: $handler,
		);
	}

	/**
	 * Register an MCP resource template — a URI pattern with `{name}` placeholders
	 * (e.g. `acme://invoices/{id}`) that AI agents fill in to construct concrete
	 * resource URIs. Handler receives the substituted segment values as named
	 * arguments matching the template's placeholders.
	 *
	 * Use this when the resource set is unbounded — enumerating thousands of
	 * objects into `resources/list` is impractical, but a single template tells
	 * AI agents the URI shape exists.
	 *
	 * Same collision policy and handler return shapes as registerMcpResource():
	 * strict deny; return a string / ['text' => ...] / data array — never a
	 * ['contents' => [...]] envelope. Note the SDK binds template variables by
	 * REFLECTING the handler's named parameters, and each `{var}` matches a
	 * single path segment (`[^/]+`) — multi-segment values need one placeholder
	 * per segment.
	 *
	 * @param string   $uriTemplate URI template with `{name}` placeholders
	 * @param string   $description Description AI agents read
	 * @param \Closure $handler     Invoked with named args matching template variables; return shapes as registerMcpResource()
	 * @param string   $access      'admin', 'public', or 'authenticated' (default 'public')
	 * @param string   $name        Slug-form identifier — must match `[A-Za-z0-9_-]+` per MCP SDK validation
	 *                              (no spaces). Defaults to the template when empty.
	 * @param string   $mimeType    Content type the handler will produce
	 */
	public function registerMcpResourceTemplate(
		string $uriTemplate,
		string $description,
		\Closure $handler,
		string $access = 'public',
		string $name = '',
		string $mimeType = 'application/json',
	): void {
		$this->mcpResourceTemplates[] = new McpResourceTemplateDefinition(
			uriTemplate: $uriTemplate,
			name: $name !== '' ? $name : $uriTemplate,
			description: $description,
			mimeType: $mimeType,
			access: $access,
			handler: $handler,
		);
	}

	/**
	 * Register a search provider. The extension is responsible for the provider's
	 * full lifecycle (index, query, delete) and any external dependencies (API
	 * clients, vector stores, etc.). Provider ids must be unique across all
	 * extensions + the built-in 'text' provider; the registrar logs + skips on
	 * collisions during boot.
	 *
	 * Typical use: a Pro-edition-gated provider extension calls this from its
	 * `register()` lifecycle method:
	 *
	 *   public function register(ExtensionContext $context): void {
	 *       if (!$context->get(EditionFeatureService::class)->can(EditionFeature::ALGOLIA_SEARCH)) return;
	 *       $context->registerSearchProvider(new AlgoliaSearchProvider(
	 *           $context->setting('appId', ''),
	 *           // ...
	 *       ));
	 *   }
	 */
	public function registerSearchProvider(SearchProvider $provider): void
	{
		$this->searchProviders[] = $provider;
	}

	/**
	 * @return list<SearchProvider>
	 */
	public function getRegisteredSearchProviders(): array
	{
		return $this->searchProviders;
	}

	/**
	 * Set a price that depends on who is buying: an upgrade price, a
	 * member's price, a volume price. The resolver is asked for every cart
	 * line and again at checkout, so what the buyer saw is what is charged.
	 *
	 * @param int $priority lower is asked first; the first resolver to name a price sets it
	 */
	public function addPriceResolver(PriceResolver $resolver, int $priority = 0): void
	{
		$this->priceResolvers[] = ['resolver' => $resolver, 'priority' => $priority];
	}

	/**
	 * @return list<array{resolver: PriceResolver, priority: int}>
	 */
	public function getRegisteredPriceResolvers(): array
	{
		return $this->priceResolvers;
	}

	/**
	 * Write metadata on an order while it is being built: who sold a line,
	 * which campaign the order came from. The listener is given an
	 * `OrderDraftMetadata` to write to and the priced `OrderDraft` to read;
	 * it cannot change a price. If it throws, the checkout stops.
	 *
	 * @param callable $listener callable(OrderDraftMetadata $meta, OrderDraft $draft): void
	 * @param int      $priority lower runs first
	 */
	public function addOrderBuildingListener(callable $listener, int $priority = 0): void
	{
		$this->orderBuildingListeners[] = ['listener' => $listener, 'priority' => $priority];
	}

	/**
	 * @return list<array{listener: callable, priority: int}>
	 */
	public function getRegisteredOrderBuildingListeners(): array
	{
		return $this->orderBuildingListeners;
	}

	/**
	 * Refuse a checkout the store should not take: a license key that does
	 * not match, a product this buyer may not have. The validator sees the
	 * order the server built, before any payment is asked for, and returns
	 * the reason to show the buyer, or null to allow it. It cannot change
	 * the order. If it throws, the checkout is refused.
	 */
	public function addCheckoutValidator(CheckoutValidator $validator): void
	{
		$this->checkoutValidators[] = $validator;
	}

	/**
	 * @return list<CheckoutValidator>
	 */
	public function getRegisteredCheckoutValidators(): array
	{
		return $this->checkoutValidators;
	}

	/**
	 * Add a place a product's download can be kept: a bucket, a media
	 * host. The store asks it for each digital product, after the product's
	 * own file and before its link, and the first with something delivers.
	 * The store still checks the buyer's link and counts the download; the
	 * source only says what there is and hands it over.
	 */
	public function addDownloadSource(DownloadSource $source): void
	{
		$this->downloadSources[] = $source;
	}

	/**
	 * @return list<DownloadSource>
	 */
	public function getRegisteredDownloadSources(): array
	{
		return $this->downloadSources;
	}

	/**
	 * Add a way to pay. The store's owner switches it on in Settings →
	 * Commerce, and a buyer is offered it once it has its keys
	 * (`isConfigured()`). Nothing is registered on a site without Commerce.
	 */
	public function addPaymentProvider(PaymentProvider $provider): void
	{
		$this->paymentProviders[] = $provider;
	}

	/**
	 * @return list<PaymentProvider>
	 */
	public function getRegisteredPaymentProviders(): array
	{
		return $this->paymentProviders;
	}

	/**
	 * Register a code-defined MCP prompt. Use when the extension ships the prompt
	 * as PHP code rather than relying on operator-authored objects in the
	 * mcp-prompt collection. The prompt appears in `prompts/list` and is callable
	 * via `prompts/get` on the MCP server.
	 *
	 * Collision policy: soft-deny. If the prompt name collides with a
	 * collection-stored prompt, the extension's prompt is logged and skipped —
	 * collection-stored prompts always win.
	 *
	 * @param string $access  Access level: 'public', 'authenticated', or 'admin' (default).
	 *                        'admin'         — only visible to admin-persona callers (API key auth).
	 *                        'authenticated' — visible to OAuth/session-authenticated callers and admin.
	 *                        'public'        — visible to all callers including anonymous (use sparingly).
	 *                        Unrecognised values are treated as 'admin' (fails closed).
	 *
	 * Example:
	 *
	 *   $context->registerMcpPrompt(
	 *       new Prompt(name: 'audit_links', description: 'Audit broken links on any page.'),
	 *       handler: fn (array $arguments = []) => [
	 *           new PromptMessage(
	 *               Role::User,
	 *               new TextContent('Check all links on: ' . ($arguments['url'] ?? '')),
	 *           ),
	 *       ],
	 *       access: 'admin',
	 *   );
	 */
	public function registerMcpPrompt(Prompt $prompt, callable $handler, string $access = 'admin'): void
	{
		$this->registeredMcpPrompts[] = ['prompt' => $prompt, 'handler' => $handler, 'access' => $access];
	}

	/**
	 * @return list<array{prompt: Prompt, handler: callable, access: string}>
	 */
	public function getRegisteredMcpPrompts(): array
	{
		return $this->registeredMcpPrompts;
	}

	/**
	 * Register API routes under /ext/{vendor}/{name}/.
	 *
	 * These routes require authentication (session or API key).
	 *
	 * The registrar is called with a {@see Service\RouteCollector}, NOT a Slim
	 * RouteCollectorProxy — extension routes are captured and dispatched by
	 * core, never added to Slim directly. Type-hinting the Slim class throws.
	 *
	 * @param callable(Service\RouteCollector): void $registrar
	 */
	public function addRoutes(callable $registrar): void
	{
		$this->routes[] = $registrar;
	}

	/**
	 * Register public routes under /ext/{vendor}/{name}/.
	 *
	 * These routes have NO authentication — use for webhooks, embeds,
	 * and endpoints that must be accessible without credentials.
	 *
	 * The registrar is called with a {@see Service\RouteCollector}, NOT a Slim
	 * RouteCollectorProxy — extension routes are captured and dispatched by
	 * core, never added to Slim directly. Type-hinting the Slim class throws.
	 *
	 * @param callable(Service\RouteCollector): void $registrar
	 */
	public function addPublicRoutes(callable $registrar): void
	{
		$this->publicRoutes[] = $registrar;
	}

	/**
	 * Register admin routes under /admin/ext/{vendor}/{name}/.
	 *
	 * These routes are protected by admin auth middleware.
	 * Templates can extend admin-dashboard.twig for the admin layout.
	 *
	 * The registrar is called with a {@see Service\RouteCollector}, NOT a Slim
	 * RouteCollectorProxy — extension routes are captured and dispatched by
	 * core, never added to Slim directly. Type-hinting the Slim class throws.
	 *
	 * @param callable(Service\RouteCollector): void $registrar
	 */
	public function addAdminRoutes(callable $registrar): void
	{
		$this->adminRoutes[] = $registrar;
	}

	public function addAdminNavItem(AdminNavItem $item): void
	{
		$this->adminNavItems[] = $item;
	}

	public function addDashboardWidget(DashboardWidget $widget): void
	{
		$this->dashboardWidgets[] = $widget;
	}

	/**
	 * Register a CSS or JS asset to be loaded in the admin.
	 *
	 * Defaults: CSS → head, JS → body, JS modules → type="module", preload off,
	 * cache busting via file mtime.
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 *
	 * @param string             $type     'css' or 'js'
	 * @param string             $path     Path relative to the extension's assets/ directory
	 * @param 'head'|'body'|null $position Override default placement (CSS defaults to head, JS to body)
	 * @param bool               $module   JS only — load as ES module (default true)
	 * @param bool               $preload  Emit a paired <link rel="preload"> in head (default false)
	 * @param string|null        $version  Override cache-busting query string (default: file mtime)
	 */
	public function addAdminAsset(
		string $type,
		string $path,
		?string $position = null,
		bool $module   = true,
		bool $preload  = false,
		?string $version  = null,
	): void {
		$this->adminAssets[] = $this->assetRecord($type, $path, $position, $module, $preload, $version);
	}

	/**
	 * Register a CSS or JS asset to be loaded on public pages.
	 *
	 * Defaults: CSS → head, JS → body, JS modules → type="module", preload off,
	 * cache busting via file mtime.
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 *
	 * @param string             $type     'css' or 'js'
	 * @param string             $path     Path relative to the extension's assets/ directory
	 * @param 'head'|'body'|null $position Override default placement (CSS defaults to head, JS to body)
	 * @param bool               $module   JS only — load as ES module (default true)
	 * @param bool               $preload  Emit a paired <link rel="preload"> in head (default false)
	 * @param string|null        $version  Override cache-busting query string (default: file mtime)
	 */
	public function addFrontendAsset(
		string $type,
		string $path,
		?string $position = null,
		bool $module   = true,
		bool $preload  = false,
		?string $version  = null,
	): void {
		$this->frontendAssets[] = $this->assetRecord($type, $path, $position, $module, $preload, $version);
	}

	/**
	 * Register a <meta> tag for public pages, emitted by cms.assetsHead()
	 * before any stylesheet or script. Attributes are escaped; no raw HTML.
	 * Covered by the frontend:assets capability.
	 *
	 * @param array<string,string> $attributes e.g. ['http-equiv' => 'origin-trial', 'content' => $token]
	 */
	public function addFrontendMeta(array $attributes): void
	{
		$this->frontendAssets[] = $this->metaRecord($attributes);
	}

	/**
	 * The same for dashboard pages (cms.adminAssetsHead()). Covered by admin:assets.
	 *
	 * @param array<string,string> $attributes
	 */
	public function addAdminMeta(array $attributes): void
	{
		$this->adminAssets[] = $this->metaRecord($attributes);
	}

	/**
	 * One asset registration, the same shape for admin and frontend.
	 *
	 * @return array{type: string, path: string, position: string|null, module: bool, preload: bool, version: string|null, attributes: array<string,string>}
	 */
	private function assetRecord(string $type, string $path, ?string $position, bool $module, bool $preload, ?string $version): array
	{
		return [
			'type'       => $type,
			'path'       => $path,
			'position'   => $position,
			'module'     => $module,
			'preload'    => $preload,
			'version'    => $version,
			'attributes' => [],
		];
	}

	/**
	 * @param array<string,string> $attributes
	 *
	 * @return array{type: string, path: string, position: ?string, module: bool, preload: bool, version: ?string, attributes: array<string,string>}
	 */
	private function metaRecord(array $attributes): array
	{
		return ['type' => 'meta', 'path' => '', 'position' => 'head', 'module' => false, 'preload' => false, 'version' => null, 'attributes' => $attributes];
	}

	/**
	 * Register a custom field type.
	 *
	 * @param string $typeName    The field type name (used in schemas)
	 * @param class-string $fqcn  Fully qualified class name extending FormField
	 * @param string $defaultType The default schema property type used when a
	 *                            schema property omits an explicit `type`.
	 *                            Should be one of SchemaData::PROPERTY_TYPES.
	 */
	public function addFieldType(string $typeName, string $fqcn, string $defaultType = 'string'): void
	{
		$this->fieldTypes[$typeName]        = $fqcn;
		$this->fieldDefaultTypes[$typeName] = $defaultType;
	}

	/**
	 * Subscribe to a content event.
	 *
	 * @param string   $eventName e.g. 'object.created', 'schema.saved'
	 * @param callable $listener  Receives array $payload
	 * @param int      $priority  Lower = earlier (default 0)
	 */
	public function addEventListener(string $eventName, callable $listener, int $priority = 0): void
	{
		$this->eventListeners[$eventName][] = [$listener, $priority];
	}

	/**
	 * Contribute an automation (schedule / webhook / event) whose handler is a
	 * closure held in memory. Surfaced read-only in the automations admin — the
	 * operator can run/disable it but cannot edit the closure (it lives in the
	 * extension's code, not a sidecar file).
	 *
	 * @param string                    $id       Automation id (unique within the extension)
	 * @param string                    $label    Human label for the admin list
	 * @param list<array<string,mixed>> $triggers Trigger definitions, e.g. [['type' => 'schedule', 'cron' => '0 6 * * *']]
	 * @param \Closure                  $handler  fn(AutomationContext $ctx): mixed
	 */
	public function addAutomation(string $id, string $label, array $triggers, \Closure $handler): void
	{
		$this->automations[] = new Data\AutomationDefinition($id, $label, $triggers, $handler);
	}

	/** @return list<Data\AutomationDefinition> */
	public function getRegisteredAutomations(): array
	{
		return $this->automations;
	}

	/**
	 * Queue a run of one of this extension's own automations. It runs on the
	 * next automations tick (`tcms automations:process`, or the cron URL), not
	 * in this request: use it for a retry, or for work a command or a route
	 * starts and should not wait for.
	 *
	 * The handler gets `$ctx->args` and `$ctx->event` as given here, and a
	 * `$ctx->trigger` of `['type' => 'queued']`.
	 *
	 * @param string                   $id    the id given to {@see addAutomation()}
	 * @param array<string,mixed>      $args  inputs for the run
	 * @param array<string,mixed>|null $event an event payload to hand the run, if it has one
	 *
	 * @throws \InvalidArgumentException when this extension registered no automation with that id
	 *
	 * @return string the id of the queued run
	 */
	public function queueAutomation(string $id, array $args = [], ?array $event = null): string
	{
		$known = array_map(static fn (Data\AutomationDefinition $automation): string => $automation->id, $this->automations);
		if (!in_array($id, $known, true)) {
			throw new \InvalidArgumentException("Extension '{$this->manifest->id}' has no automation '{$id}'. Register it with addAutomation() first.");
		}

		return $this->container->get(AutomationQueue::class)->enqueue($this->manifest->id . ':' . $id, ['type' => 'queued'], $args, $event);
	}

	/**
	 * Register an additional container definition.
	 *
	 * @param string   $id      Service identifier (typically a class name)
	 * @param callable $factory Factory closure: fn(ContainerInterface) => object
	 */
	public function addContainerDefinition(string $id, callable $factory): void
	{
		$this->containerDefinitions[$id] = $factory;
	}

	/**
	 * Register a per-page middleware that builder pages can opt into via
	 * their `middleware` field. The class must implement
	 * {@see PageMiddlewareInterface}
	 * and be resolvable from the container — usually via an
	 * `addContainerDefinition()` call alongside this one.
	 *
	 * @param string $name     Lower-case kebab-case name (e.g. `geo-redirect`)
	 * @param string $serviceId Container service ID — typically the class FQN
	 */
	public function addPageMiddleware(string $name, string $serviceId): void
	{
		$this->pageMiddleware[$name] = $serviceId;
	}

	/**
	 * Register a form action type that the JS form processor can dispatch
	 * to an extension-owned API route. The route must be registered
	 * separately via addRoutes().
	 */
	public function addFormAction(string $name, Data\FormAction $action): void
	{
		$this->formActions[$name] = $action;
	}

	// -------------------------------------------------------------------------
	// Getters (used by ExtensionManager to collect registrations)
	// -------------------------------------------------------------------------

	/** @return list<TwigFunction> */
	public function getRegisteredTwigFunctions(): array
	{
		return $this->twigFunctions;
	}

	/** @return list<TwigFilter> */
	public function getRegisteredTwigFilters(): array
	{
		return $this->twigFilters;
	}

	/** @return array<string,mixed> */
	public function getRegisteredTwigGlobals(): array
	{
		return $this->twigGlobals;
	}

	/** @return list<Command> */
	public function getRegisteredCommands(): array
	{
		return $this->commands;
	}

	/** @return list<McpToolDefinition> */
	public function getRegisteredMcpTools(): array
	{
		return $this->mcpTools;
	}

	/** @return list<McpResourceDefinition> */
	public function getRegisteredMcpResources(): array
	{
		return $this->mcpResources;
	}

	/** @return list<McpResourceTemplateDefinition> */
	public function getRegisteredMcpResourceTemplates(): array
	{
		return $this->mcpResourceTemplates;
	}

	/** @return list<callable> */
	public function getRegisteredRoutes(): array
	{
		return $this->routes;
	}

	/** @return list<callable> */
	public function getRegisteredPublicRoutes(): array
	{
		return $this->publicRoutes;
	}

	/** @return list<callable> */
	public function getRegisteredAdminRoutes(): array
	{
		return $this->adminRoutes;
	}

	/** @return list<AdminNavItem> */
	public function getRegisteredAdminNavItems(): array
	{
		return $this->adminNavItems;
	}

	/** @return list<DashboardWidget> */
	public function getRegisteredDashboardWidgets(): array
	{
		return $this->dashboardWidgets;
	}

	/** @return list<array{type: string, path: string, position: ?string, module: bool, preload: bool, version: ?string, attributes: array<string,string>}> */
	public function getRegisteredAdminAssets(): array
	{
		return $this->adminAssets;
	}

	/** @return list<array{type: string, path: string, position: ?string, module: bool, preload: bool, version: ?string, attributes: array<string,string>}> */
	public function getRegisteredFrontendAssets(): array
	{
		return $this->frontendAssets;
	}

	/** @return array<string,class-string> */
	public function getRegisteredFieldTypes(): array
	{
		return $this->fieldTypes;
	}

	/** @return array<string,string> */
	public function getRegisteredFieldDefaultTypes(): array
	{
		return $this->fieldDefaultTypes;
	}

	/** @return array<string,list<array{callable, int}>> */
	public function getRegisteredEventListeners(): array
	{
		return $this->eventListeners;
	}

	/** @return array<string,callable> */
	public function getRegisteredContainerDefinitions(): array
	{
		return $this->containerDefinitions;
	}

	/** @return array<string,string> page-middleware name => container service ID */
	public function getRegisteredPageMiddleware(): array
	{
		return $this->pageMiddleware;
	}

	/**
	 * Register an ImageWorks filter, selected with `filt=<name>`.
	 *
	 * The name must start with this extension's vendor (`acme-noir` for
	 * `acme/photo-pack`). Validation (prefix, duplicates, recipe, group) happens
	 * in the ImageFilterRegistry at boot; a refused filter is logged only.
	 *
	 * @param array<string,mixed>|ImageFilter $filter A recipe array or an ImageFilter
	 * @param string                          $group  look, duotone or effect
	 */
	public function addImageFilter(string $name, array|ImageFilter $filter, string $group = 'look'): void
	{
		$this->imageFilters[] = ['name' => $name, 'filter' => $filter, 'group' => $group];
	}

	/** @return list<array{name:string, filter:array<string,mixed>|ImageFilter, group:string}> */
	public function getRegisteredImageFilters(): array
	{
		return $this->imageFilters;
	}

	/** @return array<string, Data\FormAction> */
	public function getRegisteredFormActions(): array
	{
		return $this->formActions;
	}

	// -------------------------------------------------------------------------
	// Capability detection
	// -------------------------------------------------------------------------

	/**
	 * Capabilities that are infrastructure rather than an independent feature
	 * surface — the extension's other capabilities (routes, page middleware,
	 * Twig functions, …) resolve against them. They're always applied for an
	 * enabled extension and shown read-only in the admin, never offered as a
	 * toggle: disabling one would leave the extension enabled-but-broken, which
	 * is strictly worse than just disabling the whole extension.
	 *
	 * @var list<string>
	 */
	public const array ALWAYS_ON_CAPABILITIES = ['container'];

	/**
	 * Capability keys and their human-readable labels.
	 *
	 * @return array<string,string>
	 */
	public static function capabilityLabels(): array
	{
		return [
			'twig:functions'     => 'Twig Functions',
			'twig:filters'       => 'Twig Filters',
			'twig:globals'       => 'Twig Globals',
			'routes:api'         => 'API Routes',
			'routes:public'      => 'Public Routes',
			'routes:admin'       => 'Admin Pages',
			'cli:commands'       => 'CLI Commands',
			'admin:nav'          => 'Admin Nav',
			'admin:widgets'      => 'Dash Widgets',
			'admin:assets'       => 'Admin Assets',
			'frontend:assets'    => 'Frontend Assets',
			'events:listen'      => 'Event Listeners',
			'automations'        => 'Automations',
			'fields'             => 'Custom Fields',
			'schemas'            => 'Schemas',
			'container'          => 'Container Defs',
			'page-middleware'    => 'Page Middleware',
			'form-actions'       => 'Form Actions',
			'imageworks:filters' => 'Image Filters',
			'mcp:tools'          => 'MCP Tools',
			'mcp:resources'      => 'MCP Resources',
			'mcp:search'         => 'Search Provider',
			'mcp:prompts'        => 'MCP Prompts',
			'commerce:pricing'   => 'Commerce Pricing',
			'commerce:payments'  => 'Payment Provider',
			'commerce:checkout'  => 'Checkout Validator',
			'commerce:downloads' => 'Download Source',
		];
	}

	/**
	 * Capability key => the registration list that proves it, in display
	 * order. `schemas` (a directory), `mcp:resources` and `commerce:pricing`
	 * (two lists each) are not a single property; they are handled by name.
	 *
	 * @var array<string,string|null>
	 */
	private const array CAPABILITY_SOURCES = [
		'twig:functions'     => 'twigFunctions',
		'twig:filters'       => 'twigFilters',
		'twig:globals'       => 'twigGlobals',
		'cli:commands'       => 'commands',
		'routes:api'         => 'routes',
		'routes:public'      => 'publicRoutes',
		'routes:admin'       => 'adminRoutes',
		'admin:nav'          => 'adminNavItems',
		'admin:widgets'      => 'dashboardWidgets',
		'admin:assets'       => 'adminAssets',
		'frontend:assets'    => 'frontendAssets',
		'events:listen'      => 'eventListeners',
		'automations'        => 'automations',
		'fields'             => 'fieldTypes',
		'container'          => 'containerDefinitions',
		'page-middleware'    => 'pageMiddleware',
		'form-actions'       => 'formActions',
		'imageworks:filters' => 'imageFilters',
		'schemas'            => null,
		'mcp:tools'          => 'mcpTools',
		'mcp:resources'      => null,
		'mcp:search'         => 'searchProviders',
		'mcp:prompts'        => 'registeredMcpPrompts',
		'commerce:pricing'   => 'priceResolvers',
		'commerce:payments'  => 'paymentProviders',
		'commerce:checkout'  => 'checkoutValidators',
		'commerce:downloads' => 'downloadSources',
	];

	/**
	 * Every capability key an extension can register, in display order.
	 * Matches the keys of {@see capabilityLabels()} — a test asserts it.
	 *
	 * @return list<string>
	 */
	public static function capabilityKeys(): array
	{
		return array_keys(self::CAPABILITY_SOURCES);
	}

	/**
	 * Detect which capabilities this extension actually registered — only
	 * those with at least one registration.
	 *
	 * @return array<string,bool> Capability key => true
	 */
	public function getCapabilities(): array
	{
		$caps = [];

		foreach (self::CAPABILITY_SOURCES as $cap => $property) {
			$present = match ($cap) {
				'schemas'          => is_dir($this->extensionPath . '/schemas'),
				'mcp:resources'    => $this->mcpResources !== [] || $this->mcpResourceTemplates !== [],
				'commerce:pricing' => $this->priceResolvers !== [] || $this->orderBuildingListeners !== [],
				default            => $this->{$property} !== [],
			};
			if ($present) {
				$caps[$cap] = true;
			}
		}

		return $caps;
	}
}
