<?php

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use Mcp\Schema\MessageFactory as McpMessageFactory;
use Mcp\Server\Protocol as McpProtocol;
use Mcp\Server\Session\FileSessionStore as McpFileSessionStore;
use Mcp\Server\Session\SessionManager as McpSessionManager;
use Mcp\Server\Session\SessionStoreInterface as McpSessionStoreInterface;
use Mcp\Server\Subscription\NotificationBusInterface;
use Monolog\Level;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Interfaces\RouteParserInterface;
use Slim\Middleware\ErrorMiddleware;
use Slim\Views\PhpRenderer;
use TotalCMS\Action\Admin\Utils\AccessPageData;
use TotalCMS\Action\Admin\Utils\ActivityPageData;
use TotalCMS\Action\Admin\Utils\BackupsPageData;
use TotalCMS\Action\Admin\Utils\ImportPageData;
use TotalCMS\Action\Admin\Utils\JumpStartPageData;
use TotalCMS\Action\Admin\Utils\LicensePageData;
use TotalCMS\Action\Admin\Utils\OAuthPageData;
use TotalCMS\Action\Admin\Utils\RewriteRulesPageData;
use TotalCMS\Action\Admin\Utils\ServerCheckerPageData;
use TotalCMS\Action\Admin\Utils\ShareCardsPageData;
use TotalCMS\Action\Admin\Utils\SyncPageData;
use TotalCMS\Action\Admin\Utils\TwigDebuggerPageData;
use TotalCMS\Action\Admin\Utils\UpdatePageData;
use TotalCMS\Action\Admin\Utils\UtilsPageDataResolver;
use TotalCMS\Action\Admin\Utils\VisualizerPageData;
use TotalCMS\Domain\AccessGroup\Service\AccessGroupLister;
use TotalCMS\Domain\Activity\Listener\ActivityListener;
use TotalCMS\Domain\Activity\Repository\ActivityRepository;
use TotalCMS\Domain\Activity\Service\ActivityRecorder;
use TotalCMS\Domain\Activity\Service\McpToolActivity;
use TotalCMS\Domain\Admin\Form\FormServices;
use TotalCMS\Domain\Admin\Nav\AdminNavRegistry;
use TotalCMS\Domain\Admin\TotalFormFactory;
use TotalCMS\Domain\ApiKey\Repository\ApiKeyRepository;
use TotalCMS\Domain\ApiKey\Service\ApiKeyAuthenticator;
use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Account\Listener\PasswordChangeListener;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Auth\Login\Service\ImpersonationService;
use TotalCMS\Domain\Auth\Login\Service\ImpersonationServiceInterface;
use TotalCMS\Domain\Automation\Service\AutomationActivityLogger;
use TotalCMS\Domain\Automation\Service\AutomationEventSubscriber;
use TotalCMS\Domain\Automation\Service\AutomationRegistry;
use TotalCMS\Domain\Backup\Listener\ObjectBackupListener;
use TotalCMS\Domain\Builder\EventListener\ReloadPulseListener;
use TotalCMS\Domain\Builder\PageMiddleware\PageAuthMiddleware;
use TotalCMS\Domain\Builder\Repository\BuilderOrderRepository;
use TotalCMS\Domain\Builder\Service\BuilderConfigService;
use TotalCMS\Domain\Builder\Service\BuilderTemplatePaths;
use TotalCMS\Domain\Builder\Service\PageMiddlewareRegistry;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Cache\FragmentCache;
use TotalCMS\Domain\Cache\Service\DevModeManager;
use TotalCMS\Domain\Cache\Service\OPcacheService;
use TotalCMS\Domain\Collection\Repository\CollectionRepository;
use TotalCMS\Domain\Collection\Service\CollectionEditionService;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionFormatConverter;
use TotalCMS\Domain\Collection\Service\CollectionFormatGuard;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Commerce\Cart\Listener\CartLoginListener;
use TotalCMS\Domain\Commerce\Cart\Repository\CartStore;
use TotalCMS\Domain\Commerce\Cart\Service\AmountField;
use TotalCMS\Domain\Commerce\Cart\Service\CartService;
use TotalCMS\Domain\Commerce\Catalog\Service\ProductCatalog;
use TotalCMS\Domain\Commerce\Checkout\Service\AccountLink;
use TotalCMS\Domain\Commerce\Checkout\Service\CheckoutService;
use TotalCMS\Domain\Commerce\Checkout\Service\GuestAccounts;
use TotalCMS\Domain\Commerce\Contract\ShippingCalculator;
use TotalCMS\Domain\Commerce\Contract\TaxCalculator;
use TotalCMS\Domain\Commerce\Discount\Repository\DiscountRepository;
use TotalCMS\Domain\Commerce\Download\Service\DownloadGrantIssuer;
use TotalCMS\Domain\Commerce\Download\Service\DownloadLinks;
use TotalCMS\Domain\Commerce\Inventory\Service\StockInventoryApplier;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Order\Service\CustomerOrders;
use TotalCMS\Domain\Commerce\Order\Service\DownloadIssuer;
use TotalCMS\Domain\Commerce\Order\Service\InventoryApplier;
use TotalCMS\Domain\Commerce\Order\Service\OrderFulfillment;
use TotalCMS\Domain\Commerce\Order\Service\SideEffectRunner;
use TotalCMS\Domain\Commerce\Order\Service\TableShippingCalculator;
use TotalCMS\Domain\Commerce\Order\Service\TableTaxCalculator;
use TotalCMS\Domain\Commerce\Payment\Data\PaymentEvent;
use TotalCMS\Domain\Commerce\Payment\Data\SubscriptionEvent;
use TotalCMS\Domain\Commerce\Payment\Service\OrderReconcileAutomation;
use TotalCMS\Domain\Commerce\Payment\Service\OrderReconciler;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentCatchUp;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentEventProcessor;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentProviderRegistry;
use TotalCMS\Domain\Commerce\Payment\Service\ProviderEventRouter;
use TotalCMS\Domain\Commerce\Pricing\Service\PricingContextFactory;
use TotalCMS\Domain\Commerce\Pricing\Service\PricingService;
use TotalCMS\Domain\Commerce\Store\Service\BusinessDetails;
use TotalCMS\Domain\Commerce\Store\Service\CommerceDashboardView;
use TotalCMS\Domain\Commerce\Store\Service\CommerceGate;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Commerce\Store\Service\CommerceText;
use TotalCMS\Domain\Commerce\Store\Service\CurrentCustomer;
use TotalCMS\Domain\Commerce\Store\Service\LicenseCommerceGate;
use TotalCMS\Domain\Commerce\Store\Service\MoneyFilter;
use TotalCMS\Domain\Commerce\Subscription\Repository\SubscriptionRepository;
use TotalCMS\Domain\Commerce\Subscription\Service\AccessGrantService;
use TotalCMS\Domain\Commerce\Subscription\Service\CustomerSubscriptions;
use TotalCMS\Domain\Commerce\Subscription\Service\PaymentFailedNotifier;
use TotalCMS\Domain\Commerce\Subscription\Service\RenewalOrderFactory;
use TotalCMS\Domain\Commerce\Subscription\Service\SubscriptionEventProcessor;
use TotalCMS\Domain\Commerce\Subscription\Service\SubscriptionEvents;
use TotalCMS\Domain\Commerce\Subscription\Service\SubscriptionStateMachine;
use TotalCMS\Domain\DataView\Service\DataViewDependencyResolver;
use TotalCMS\Domain\DataView\Service\DataViewFilter;
use TotalCMS\Domain\DataView\Service\DataViewLister;
use TotalCMS\Domain\DataView\Service\DataViewQueryService;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Listener\CacheInvalidationListener;
use TotalCMS\Domain\Event\Listener\CollectionMetadataListener;
use TotalCMS\Domain\Event\Listener\DataViewListener;
use TotalCMS\Domain\Event\Listener\DeckFileCleanupListener;
use TotalCMS\Domain\Event\Listener\EngagementAggregateListener;
use TotalCMS\Domain\Event\Listener\FragmentCacheInvalidationListener;
use TotalCMS\Domain\Event\Listener\IndexBuildListener;
use TotalCMS\Domain\Event\Listener\McpResourceSubscriptionListener;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Extension\Data\AutomationDefinition;
use TotalCMS\Domain\Extension\Repository\ExtensionStateRepository;
use TotalCMS\Domain\Extension\Service\EnvironmentResolver;
use TotalCMS\Domain\Extension\Service\ExtensionDependencySorter;
use TotalCMS\Domain\Extension\Service\ExtensionDiscovery;
use TotalCMS\Domain\Extension\Service\ExtensionGuard;
use TotalCMS\Domain\Extension\Service\ExtensionManager;
use TotalCMS\Domain\Extension\Service\ExtensionProfiler;
use TotalCMS\Domain\Extension\Service\ExtensionSettingsManager;
use TotalCMS\Domain\Extension\Service\ExtensionTwigWiring;
use TotalCMS\Domain\Extension\Service\Install\ExtensionArchive;
use TotalCMS\Domain\Extension\Service\Install\ExtensionInstaller;
use TotalCMS\Domain\Extension\Service\ManifestValidator;
use TotalCMS\Domain\Extension\Service\McpExtensionRegistrar;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Index\Service\IndexFilter;
use TotalCMS\Domain\Index\Service\IndexQueryService;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\JobQueue\Service\JobQueuer;
use TotalCMS\Domain\JumpStart\Data\JumpStartData;
use TotalCMS\Domain\JumpStart\Service\Export\AccessGroupExport;
use TotalCMS\Domain\JumpStart\Service\JumpStartExporter;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\License\Service\Entitlements;
use TotalCMS\Domain\License\Service\ExtensionLicense;
use TotalCMS\Domain\License\Service\LicenseEntitlementSource;
use TotalCMS\Domain\License\Service\LicenseStatus;
use TotalCMS\Domain\Mailer\Service\MailerFetcher;
use TotalCMS\Domain\Mcp\Auth\Service\PersonaContext;
use TotalCMS\Domain\Mcp\Content\Service\McpSchemaResolver;
use TotalCMS\Domain\Mcp\Prompt\Listener\PromptChangeListener;
use TotalCMS\Domain\Mcp\Prompt\Service\PromptDiscoveryService;
use TotalCMS\Domain\Mcp\Prompt\Service\PromptRegistrar;
use TotalCMS\Domain\Mcp\Prompt\Service\PromptRenderer;
use TotalCMS\Domain\Mcp\Resource\Service\CollectionResourceRegistrar;
use TotalCMS\Domain\Mcp\Resource\Service\DataViewResourceRegistrar;
use TotalCMS\Domain\Mcp\Resource\Service\ResourceRegistry;
use TotalCMS\Domain\Mcp\Server\Service\McpServerFactory;
use TotalCMS\Domain\Mcp\Session\Listener\McpSessionListener;
use TotalCMS\Domain\Mcp\Session\Repository\ResilientSessionStore;
use TotalCMS\Domain\Mcp\Subscription\Service\BusResourceNotifier;
use TotalCMS\Domain\Mcp\Subscription\Service\CompositeResourceNotifier;
use TotalCMS\Domain\Mcp\Subscription\Service\FileNotificationBus;
use TotalCMS\Domain\Mcp\Subscription\Service\McpNotificationService;
use TotalCMS\Domain\Mcp\Subscription\Service\McpSubscriptionManager;
use TotalCMS\Domain\Mcp\Subscription\Service\ResourceNotifier;
use TotalCMS\Domain\Mcp\Subscription\Service\SubscriptionIndex;
use TotalCMS\Domain\Mcp\Tool\Admin\CacheTools;
use TotalCMS\Domain\Mcp\Tool\Admin\CollectionTools;
use TotalCMS\Domain\Mcp\Tool\Admin\DeleteCollectionTool;
use TotalCMS\Domain\Mcp\Tool\Admin\DeleteObjectTool;
use TotalCMS\Domain\Mcp\Tool\Admin\ExtensionTools;
use TotalCMS\Domain\Mcp\Tool\Admin\FileTools;
use TotalCMS\Domain\Mcp\Tool\Admin\ObjectTools;
use TotalCMS\Domain\Mcp\Tool\Admin\SchemaTools;
use TotalCMS\Domain\Mcp\Tool\Admin\SiteInfoTool;
use TotalCMS\Domain\Mcp\Tool\Admin\TemplateTools;
use TotalCMS\Domain\Mcp\Tool\Admin\UpdateCollectionTool;
use TotalCMS\Domain\Mcp\Tool\Compat\FetchTool;
use TotalCMS\Domain\Mcp\Tool\Compat\SearchTool;
use TotalCMS\Domain\Mcp\Tool\Content\GetObjectTool;
use TotalCMS\Domain\Mcp\Tool\Content\GetResourceTool;
use TotalCMS\Domain\Mcp\Tool\Content\GetViewTool;
use TotalCMS\Domain\Mcp\Tool\Content\QueryCollectionTool;
use TotalCMS\Domain\Mcp\Tool\Content\QueryViewTool;
use TotalCMS\Domain\Mcp\Tool\Content\SearchCollectionsTool;
use TotalCMS\Domain\Mcp\Tool\Content\SearchCollectionTool;
use TotalCMS\Domain\Mcp\Tool\Discovery\DescribeCollectionTool;
use TotalCMS\Domain\Mcp\Tool\Discovery\DescribeViewTool;
use TotalCMS\Domain\Mcp\Tool\Discovery\ListCollectionsTool;
use TotalCMS\Domain\Mcp\Tool\Discovery\ListViewsTool;
use TotalCMS\Domain\Mcp\Tool\Service\McpToolsValidator;
use TotalCMS\Domain\Mcp\Tool\Service\SavedQueryToolFactory;
use TotalCMS\Domain\Mcp\Tool\Service\SchemaToolRegistrar;
use TotalCMS\Domain\Mcp\Tool\Service\ToolRegistry;
use TotalCMS\Domain\Media\Service\PublicUploadPolicy;
use TotalCMS\Domain\Migration\Migration\BuilderPageSeoFieldsMigration;
use TotalCMS\Domain\Migration\Migration\ClearPublicReadOnSensitiveCollectionsMigration;
use TotalCMS\Domain\Migration\Migration\EnableCollectionFeedsMigration;
use TotalCMS\Domain\Migration\Migration\EnsureAutomationsCollectionMigration;
use TotalCMS\Domain\Migration\Migration\EnsureMcpPromptCollectionMigration;
use TotalCMS\Domain\Migration\Migration\FoldReverseSortIntoSortByMigration;
use TotalCMS\Domain\Migration\Migration\LegacyTemplatesMigration;
use TotalCMS\Domain\Migration\Migration\LowercaseStoredEmailsMigration;
use TotalCMS\Domain\Migration\Migration\ProtectDataDirectoryMigration;
use TotalCMS\Domain\Migration\Migration\RespellCanceledOrdersMigration;
use TotalCMS\Domain\Migration\Migration\RetireSidecarLocksMigration;
use TotalCMS\Domain\Migration\Migration\SqliteIndexMigration;
use TotalCMS\Domain\Migration\Repository\MigrationStateRepository;
use TotalCMS\Domain\Migration\Service\MigrationRunner;
use TotalCMS\Domain\OAuth\Repository\OAuthClientRepository;
use TotalCMS\Domain\OAuth\Repository\OAuthGrantRepository;
use TotalCMS\Domain\OAuth\Repository\OAuthReplayDetector;
use TotalCMS\Domain\OAuth\Repository\OAuthRevocationList;
use TotalCMS\Domain\OAuth\Repository\OAuthStateStore;
use TotalCMS\Domain\OAuth\Service\OAuthActivityLogger;
use TotalCMS\Domain\OAuth\Service\OAuthClientPruner;
use TotalCMS\Domain\OAuth\Service\OAuthScopeRegistry;
use TotalCMS\Domain\OAuth\Service\OAuthServerFactory;
use TotalCMS\Domain\OAuth\Service\OAuthTtl;
use TotalCMS\Domain\Object\Repository\FileObjectStore;
use TotalCMS\Domain\Object\Repository\ObjectFiles;
use TotalCMS\Domain\Object\Repository\ObjectRepository;
use TotalCMS\Domain\Object\Repository\TableObjectStore;
use TotalCMS\Domain\Object\Service\ObjectFactory;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectFileCodec;
use TotalCMS\Domain\Object\Service\ObjectPatcher;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Object\Service\UniqueValueChecker;
use TotalCMS\Domain\Property\Service\ExternalFieldStore;
use TotalCMS\Domain\Property\Service\PropertyDataProcessor;
use TotalCMS\Domain\Property\Service\PropertyDataProcessorInterface;
use TotalCMS\Domain\Property\Service\PropertyMetaResolver;
use TotalCMS\Domain\Query\Service\TemplateQuery;
use TotalCMS\Domain\RewriteRules\Service\RewriteProbe;
use TotalCMS\Domain\RewriteRules\Service\RewriteRuleBuilder;
use TotalCMS\Domain\RewriteRules\Service\RewriteRulesInstaller;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaLister;
use TotalCMS\Domain\Schema\Service\SchemaValidator;
use TotalCMS\Domain\Search\Listener\ContentChangeListener;
use TotalCMS\Domain\Search\Service\SearchProviderRegistry;
use TotalCMS\Domain\Search\Service\SearchService;
use TotalCMS\Domain\Search\Service\SearchServiceInterface;
use TotalCMS\Domain\Search\Service\TextSearchProvider;
use TotalCMS\Domain\Security\Check\SecurityCheck;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Security\Service\SecurityAuditor;
use TotalCMS\Domain\Security\Service\SiteProbe;
use TotalCMS\Domain\Seo\IndexNow\IndexNowKeyListener;
use TotalCMS\Domain\Seo\IndexNow\IndexNowListener;
use TotalCMS\Domain\Seo\Service\JsonLd\ArticleProvider;
use TotalCMS\Domain\Seo\Service\JsonLd\BreadcrumbProvider;
use TotalCMS\Domain\Seo\Service\JsonLd\OrganizationProvider;
use TotalCMS\Domain\Seo\Service\JsonLd\WebPageProvider;
use TotalCMS\Domain\Seo\Service\JsonLd\WebSiteProvider;
use TotalCMS\Domain\Seo\Service\JsonLdBuilder;
use TotalCMS\Domain\Seo\Service\MetaBuilder;
use TotalCMS\Domain\Seo\Service\SeoContextFactory;
use TotalCMS\Domain\Seo\Service\SocialImageBuilder;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\Service\SessionBootstrap;
use TotalCMS\Domain\Settings\Services\SettingsSaver;
use TotalCMS\Domain\Setup\Service\ServerConfigAdvisor;
use TotalCMS\Domain\Skill\Listener\ExtensionSkillListener;
use TotalCMS\Domain\Skill\Service\ExtensionSkillSync;
use TotalCMS\Domain\Skill\Service\SkillInstaller;
use TotalCMS\Domain\Storage\AtomicJsonStore;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;
use TotalCMS\Domain\Storage\Sqlite\SqliteSupportCheck;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;
use TotalCMS\Domain\Storage\Sqlite\TableLayoutFactory;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Domain\Storage\StorageFilesystemAdapter;
use TotalCMS\Domain\Template\Service\TemplateFetcher;
use TotalCMS\Domain\Template\Service\TemplateLister;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Domain\Twig\Adapter\AdminTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\AuthTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\BadgeTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\BuilderTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\CartTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\CollectionTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\CommentsTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\CommerceTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\DataTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\EditionTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\FeedTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\LocaleTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\MediaTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\RatingTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\RenderTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\SchemaTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\SeoTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\TotalCMSTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\UtilsTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\ViewTwigAdapter;
use TotalCMS\Domain\Twig\Compat\Listener\TwigCompatTemplateListener;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatCollector;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatStore;
use TotalCMS\Domain\Twig\Designer\TemplateDesignerPreprocessor;
use TotalCMS\Domain\Twig\Designer\TemplateDesignerSync;
use TotalCMS\Domain\Twig\Extension\TotalCMSTwigExtension;
use TotalCMS\Domain\Twig\Service\CloneDialogRenderer;
use TotalCMS\Domain\Twig\Service\DepotBrowserRenderer;
use TotalCMS\Domain\Twig\Service\GalleryRenderer;
use TotalCMS\Domain\Twig\Service\GridRenderer;
use TotalCMS\Domain\Twig\Service\HtmxRenderer;
use TotalCMS\Domain\Twig\Service\ImageRenderer;
use TotalCMS\Domain\Twig\Service\LoadMoreRenderer;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Domain\Video\Service\VideoMetadataFetcher;
use TotalCMS\Domain\Video\Service\VideoUrlResolver;
use TotalCMS\Domain\WebhookSubscription\Data\WebhookSubscriptionData;
use TotalCMS\Domain\WebhookSubscription\Service\WebhookEventListener;
use TotalCMS\Domain\XmlRpc\Handler\BlogHandler;
use TotalCMS\Domain\XmlRpc\Handler\PostReadHandler;
use TotalCMS\Domain\XmlRpc\Handler\PostWriteHandler;
use TotalCMS\Domain\XmlRpc\Handler\SystemHandler;
use TotalCMS\Domain\XmlRpc\Handler\TaxonomyHandler;
use TotalCMS\Domain\XmlRpc\Handler\UnsupportedHandler;
use TotalCMS\Domain\XmlRpc\Service\MethodRouter;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Handler\DefaultErrorHandler;
use TotalCMS\Middleware\BasePathMiddleware;
use TotalCMS\Middleware\Development\SentryMiddleware;
use TotalCMS\Middleware\LazySessionStartMiddleware;
use TotalCMS\Middleware\Response\PreviewRouteMiddleware;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Renderer\RawRenderer;
use TotalCMS\Support\Config;
use TotalCMS\Support\GuzzleHttpClient;
use TotalCMS\Support\HttpClientInterface;
use TotalCMS\Support\PathResolver;
use TotalCMS\TotalCMS;

return [
	// Application settings — plain closure (rather than `Config::init(...)`)
	// so the entire container is compileable; PHP-DI's compiler rejects
	// first-class callables because they internally reference `self`.
	Config::class => fn (): Config => Config::init(),

	App::class => function (ContainerInterface $container): App {
		AppFactory::setContainer($container);

		return AppFactory::create();
	},

	LazySessionStartMiddleware::class => fn (ContainerInterface $container): LazySessionStartMiddleware => new LazySessionStartMiddleware($container->get(PhpSession::class)),

	PhpSession::class => function (ContainerInterface $container): PhpSession {
		$sessionConfig = $container->get(Config::class)->session;

		// Skip session configuration in CLI mode (no HTTP context)
		if (PHP_SAPI === 'cli') {
			return new PhpSession();
		}

		// Our own session directory, but only if we can actually write to it.
		// A save_path PHP cannot write to does not degrade — sessions stop
		// working entirely and nobody can log in, including the operator, with
		// no obvious cause. So this is checked rather than assumed, and any
		// failure falls back to PHP's default path: shared with the rest of the
		// server and vulnerable to a neighbour's garbage collection, but
		// working. 0700 because these files carry authenticated session state
		// and nothing outside this install has any business reading them.
		$savePath = (string)($sessionConfig['save_path'] ?? '');
		if ($savePath !== '') {
			if (!is_dir($savePath)) {
				@mkdir($savePath, 0700, true);
			}

			if (!is_dir($savePath) || !is_writable($savePath)) {
				unset($sessionConfig['save_path']);
			}
		} else {
			unset($sessionConfig['save_path']);
		}

		// CRITICAL: Set cache_limiter BEFORE any other session configuration
		// This prevents PHP from sending no-cache headers automatically
		if (isset($sessionConfig['cache_limiter'])) {
			session_cache_limiter($sessionConfig['cache_limiter']);
		}

		// Force session settings to prevent hosting provider overrides
		if (isset($sessionConfig['name']) && $sessionConfig['name'] !== '') {
			ini_set('session.name', $sessionConfig['name']);
		}
		if (isset($sessionConfig['save_path']) && $sessionConfig['save_path'] !== '') {
			ini_set('session.save_path', $sessionConfig['save_path']);

			// Taking over save_path means taking over its cleanup. Debian and
			// Ubuntu ship session.gc_probability=0 and sweep PHP's default
			// directory from cron instead — so on those hosts, moving the path
			// leaves nothing collecting expired files and the directory grows
			// without limit. Only nudged upward, never down: a host that has
			// already opted into more frequent collection keeps its setting.
			if ((int)ini_get('session.gc_probability') < 1) {
				ini_set('session.gc_probability', '1');
			}
			if ((int)ini_get('session.gc_divisor') < 1) {
				ini_set('session.gc_divisor', '1000');
			}
		}
		if (isset($sessionConfig['cookie_domain'])) {
			ini_set('session.cookie_domain', $sessionConfig['cookie_domain']);
		}
		if (isset($sessionConfig['cookie_path'])) {
			ini_set('session.cookie_path', $sessionConfig['cookie_path']);
		}
		if (isset($sessionConfig['gc_maxlifetime'])) {
			ini_set('session.gc_maxlifetime', (string)$sessionConfig['gc_maxlifetime']);
		}

		// Set PhpSession's 'lifetime' option to match cookie_lifetime.
		// Without this, PhpSession defaults to 7200s (2 hours) for the session
		// cookie, causing premature session expiry regardless of gc_maxlifetime.
		if (isset($sessionConfig['cookie_lifetime']) && !isset($sessionConfig['lifetime'])) {
			$sessionConfig['lifetime'] = (int)$sessionConfig['cookie_lifetime'];
		}

		// The same goes for secure and httponly: start() passes PhpSession's own
		// options to session_set_cookie_params(), which overrides the
		// session.cookie_* ini values. Unmapped, `secure` stayed at the
		// default false and the session cookie went out without Secure on
		// every HTTPS site (security scan, 2026-10-30).
		if (isset($sessionConfig['cookie_secure']) && !isset($sessionConfig['secure'])) {
			$sessionConfig['secure'] = (bool)$sessionConfig['cookie_secure'];
		}
		if (isset($sessionConfig['cookie_httponly']) && !isset($sessionConfig['httponly'])) {
			$sessionConfig['httponly'] = (bool)$sessionConfig['cookie_httponly'];
		}

		return new PhpSession($sessionConfig);
	},

	// Bind SessionInterface to PhpSession for dependency injection
	SessionInterface::class => fn (ContainerInterface $container) => $container->get(PhpSession::class),

	ResponseFactoryInterface::class => fn (ContainerInterface $container) => $container->get(App::class)->getResponseFactory(),

	ServerRequestFactoryInterface::class => fn (ContainerInterface $container) => $container->get(Psr17Factory::class),

	StreamFactoryInterface::class => fn (ContainerInterface $container) => $container->get(Psr17Factory::class),

	UploadedFileFactoryInterface::class => fn (ContainerInterface $container) => $container->get(Psr17Factory::class),

	UriFactoryInterface::class => fn (ContainerInterface $container) => $container->get(Psr17Factory::class),

	RouteParserInterface::class => fn (ContainerInterface $container) => $container->get(App::class)->getRouteCollector()->getRouteParser(),

	// The logger factory.
	// The admin-controlled appLogLevel overrides the default level baked into
	// $config['logger']['level'] so channelLogger() callers pick up the
	// user's choice without being individually rewired.
	LoggerFactory::class => function (ContainerInterface $container): LoggerFactory {
		$config            = $container->get(Config::class);
		$settings          = $config->logger;
		$fallback          = $settings['level'] instanceof Level ? $settings['level'] : Level::Info;
		$settings['level'] = LoggerFactory::resolveLevel($config->appLogLevel, $fallback);

		return new LoggerFactory($settings);
	},

	// The data dir iterator factory
	StorageFilesystemAdapter::class => function (ContainerInterface $container): StorageFilesystemAdapter {
		$rootPath = $container->get(Config::class)->datadir;

		// Note: LocalFilesystemAdapter may create the directory on first write operation
		// but not on instantiation. The setup wizard is responsible for creating the directory.
		$filesystem = new Filesystem(new LocalFilesystemAdapter($rootPath));

		return new StorageFilesystemAdapter($filesystem, $rootPath);
	},

	StorageAdapterInterface::class => fn (ContainerInterface $container) => $container->get(StorageFilesystemAdapter::class),

	// Explicit definition (not autowired) so the datadir can be passed for
	// enforcing 0600 on settings files, which may hold extension secrets.
	ExtensionSettingsManager::class => fn (ContainerInterface $container): ExtensionSettingsManager => new ExtensionSettingsManager(
		$container->get(StorageFilesystemAdapter::class),
		(string)$container->get(Config::class)->datadir,
	),

	// The lock shared by everything that reads, changes and writes back one
	// thing (collection table and settings, single records, AtomicJsonStore,
	// the cron entry points). Every lock file is under {datadir}/.system/locks.
	FileLock::class => fn (ContainerInterface $container): FileLock => new FileLock(
		(string)$container->get(Config::class)->datadir,
	),

	// One registry of collection databases for the whole request: each
	// collection's table lives at {collection}/.collection.db under the
	// datadir, and every service must share the one open connection.
	CollectionDatabases::class => fn (ContainerInterface $container): CollectionDatabases => new CollectionDatabases(
		(string)$container->get(Config::class)->datadir,
		// Resolved on first use: the factory reads schemas, and the schema
		// services depend, through the collection repository, on this.
		static fn (string $collection): TableLayout => $container->get(TableLayoutFactory::class)->forCollection($collection),
		static fn (string $collection): bool => $container->get(CollectionFetcher::class)->fetchCollection($collection)?->isSqlite() ?? false,
	),

	// Checks the real data folder, so it needs the datadir.
	SqliteSupportCheck::class => fn (ContainerInterface $container): SqliteSupportCheck => new SqliteSupportCheck(
		(string)$container->get(Config::class)->datadir,
	),

	// Explicit for the logger: a change to the site's .htaccess is worth a line in the log.
	RewriteRulesInstaller::class => fn (ContainerInterface $container): RewriteRulesInstaller => new RewriteRulesInstaller(
		$container->get(ServerConfigAdvisor::class),
		$container->get(RewriteRuleBuilder::class),
		$container->get(RewriteProbe::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::App),
	),

	// Read-modify-write for the `.system` JSON documents (extension state,
	// migrations ledger, automation state, reload pulse, API keys). Explicit
	// because the sidecar lock and the 0600 mode need the real datadir, and
	// a corrupt read is worth a log line.
	AtomicJsonStore::class => fn (ContainerInterface $container): AtomicJsonStore => new AtomicJsonStore(
		$container->get(StorageAdapterInterface::class),
		(string)$container->get(Config::class)->datadir,
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::App),
	),

	// Explicit for the build closure: IndexBuilder needs ObjectRepository,
	// which needs this repository, so the builder cannot be injected. It is
	// resolved the first time a table has to be built.
	IndexRepository::class => fn (ContainerInterface $container): IndexRepository => new IndexRepository(
		$container->get(StorageAdapterInterface::class),
		$container->get(CacheManager::class),
		$container->get(FileLock::class),
		$container->get(CollectionDatabases::class),
		static function (string $collection) use ($container): void {
			$container->get(IndexBuilder::class)->syncLayout($collection);
		},
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::App),
	),

	// Explicit for the two stores: both are an ObjectStore, and the
	// repository picks between them for each collection.
	ObjectRepository::class => fn (ContainerInterface $container): ObjectRepository => new ObjectRepository(
		$container->get(StorageAdapterInterface::class),
		$container->get(ObjectFactory::class),
		$container->get(SchemaValidator::class),
		$container->get(CollectionFetcher::class),
		$container->get(CacheManager::class),
		$container->get(SchemaFetcher::class),
		$container->get(IndexRepository::class),
		$container->get(ExternalFieldStore::class),
		$container->get(FileObjectStore::class),
		$container->get(TableObjectStore::class),
	),

	// Explicit because LoggerInterface is not bound to a concrete class by
	// default in this container — a hand-dropped or unparseable object file
	// is worth a log line, not a silent null.
	FileObjectStore::class => fn (ContainerInterface $container): FileObjectStore => new FileObjectStore(
		$container->get(ObjectFiles::class),
		$container->get(IndexRepository::class),
		$container->get(CollectionFetcher::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::App),
	),

	// Explicit for the same reason as FileObjectStore above: LoggerInterface
	// has no default binding in this container.
	CollectionFormatConverter::class => fn (ContainerInterface $container): CollectionFormatConverter => new CollectionFormatConverter(
		$container->get(CollectionFetcher::class),
		$container->get(CollectionRepository::class),
		$container->get(ObjectRepository::class),
		$container->get(IndexRepository::class),
		$container->get(IndexBuilder::class),
		$container->get(CollectionFormatGuard::class),
		$container->get(ObjectFiles::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::App),
	),

	// Explicit for the same reason: the PHP API resolves this on every Stacks
	// page before the session starts, and a host session that had to be closed
	// is worth a log line.
	SessionBootstrap::class => fn (ContainerInterface $container): SessionBootstrap => new SessionBootstrap(
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::App),
	),

	// apikeys.json is rewritten wholesale on every authentication, so its
	// mutations run under the store's flock + atomic rename with 0600.
	ApiKeyRepository::class => fn (ContainerInterface $container): ApiKeyRepository => new ApiKeyRepository(
		$container->get(StorageAdapterInterface::class),
		$container->get(AtomicJsonStore::class),
	),

	// Output (fragment) cache behind the {% cache %} Twig tag. Explicit so the
	// fragmentTtl / fragments config defaults can be passed through.
	FragmentCache::class => function (ContainerInterface $container): FragmentCache {
		$cacheConfig = $container->get(Config::class)->cache;

		return new FragmentCache(
			$container->get(CacheManager::class),
			$container->get(SessionInterface::class),
			(int)($cacheConfig['fragmentTtl'] ?? 3600),
			(bool)($cacheConfig['fragments'] ?? true),
		);
	},

	BasePathMiddleware::class => function (ContainerInterface $container): BasePathMiddleware {
		$app = $container->get(App::class);

		return new BasePathMiddleware($app);
	},

	PreviewRouteMiddleware::class => function (ContainerInterface $container): PreviewRouteMiddleware {
		$api = $container->get(Config::class)->api;

		return new PreviewRouteMiddleware($api);
	},

	SentryMiddleware::class => function (ContainerInterface $container): SentryMiddleware {
		$enabled = $container->get(Config::class)->sentry;

		return new SentryMiddleware($enabled);
	},

	ErrorMiddleware::class => function (ContainerInterface $container): ErrorMiddleware {
		$app = $container->get(App::class);

		$config = (array)$container->get(Config::class)->logger;
		$logger = $container->get(LoggerFactory::class)->addFileHandler(
			filename: $config['filename'],
			maxFiles: $config['maxFiles'],
			permissions: $config['permissions'],
			level: $config['level'],
		)->createLogger($config['name']);

		$config          = (array)$container->get(Config::class)->error;
		$errorMiddleware = new ErrorMiddleware(
			$app->getCallableResolver(),
			$app->getResponseFactory(),
			(bool)$config['display_error_details'],
			(bool)$config['log_errors'],
			(bool)$config['log_error_details'],
			$logger
		);

		$errorMiddleware->setDefaultErrorHandler($container->get(DefaultErrorHandler::class));

		return $errorMiddleware;
	},

	DefaultErrorHandler::class => fn (ContainerInterface $container): DefaultErrorHandler => new DefaultErrorHandler(
		$container->get(JsonRenderer::class),
		$container->get(ResponseFactoryInterface::class),
		$container->get(LoggerFactory::class),
		$container->get(OPcacheService::class),
		$container->get(RawRenderer::class),
		$container->get(TranslationService::class),
	),

	PhpRenderer::class => fn (ContainerInterface $container): PhpRenderer => new PhpRenderer($container->get(Config::class)->template),

	PropertyDataProcessorInterface::class => fn (ContainerInterface $container): PropertyDataProcessor => new PropertyDataProcessor(
		$container->get(VideoUrlResolver::class),
		$container->get(VideoMetadataFetcher::class),
	),

	PropertyDataProcessor::class => fn (ContainerInterface $container) => $container->get(PropertyDataProcessorInterface::class),

	// cms.render.* is a thin facade over one service per concern. The query
	// services and the Twig engine reach LoadMoreRenderer lazily because the
	// engine depends on the adapters that depend on it.
	LoadMoreRenderer::class => fn (ContainerInterface $container): LoadMoreRenderer => new LoadMoreRenderer(
		$container->get(HtmxRenderer::class),
		$container->get(Config::class),
		$container->get(IndexQueryService::class),
		fn () => $container->get(DataViewQueryService::class),
		fn () => $container->get(TwigEngine::class),
	),
	ImageRenderer::class => fn (ContainerInterface $container): ImageRenderer => new ImageRenderer(
		$container->get(MediaTwigAdapter::class),
		$container->get(DataTwigAdapter::class),
		$container->get(Config::class),
	),
	GalleryRenderer::class => fn (ContainerInterface $container): GalleryRenderer => new GalleryRenderer(
		$container->get(MediaTwigAdapter::class),
		$container->get(DataTwigAdapter::class),
		$container->get(Config::class),
		$container->get(LoggerFactory::class),
	),
	CloneDialogRenderer::class => fn (ContainerInterface $container): CloneDialogRenderer => new CloneDialogRenderer(
		$container->get(Config::class),
		$container->get(CollectionFetcher::class),
		$container->get(SchemaFetcher::class),
		$container->get(CollectionLister::class),
	),
	RenderTwigAdapter::class => fn (ContainerInterface $container): RenderTwigAdapter => new RenderTwigAdapter(
		$container->get(DataTwigAdapter::class),
		$container->get(MediaTwigAdapter::class),
		$container->get(GridRenderer::class),
		$container->get(LoadMoreRenderer::class),
		$container->get(ImageRenderer::class),
		$container->get(GalleryRenderer::class),
		$container->get(CloneDialogRenderer::class),
		$container->get(DepotBrowserRenderer::class),
	),

	// Explicit because the TwigEngine dependency is a lazy factory: this adapter
	// is reached through the engine's own `cms` global, so resolving the engine
	// eagerly is a circular dependency. See the constructor's note.
	SeoTwigAdapter::class => fn (ContainerInterface $container): SeoTwigAdapter => new SeoTwigAdapter(
		$container->get(SeoContextFactory::class),
		$container->get(MetaBuilder::class),
		$container->get(JsonLdBuilder::class),
		fn (): TwigEngine => $container->get(TwigEngine::class),
		$container->get(SocialImageBuilder::class),
	),

	TranslationService::class => fn (ContainerInterface $container): TranslationService => new TranslationService(
		$container->get(Config::class),
		PathResolver::packageRoot() . '/resources/translations',
	),

	// Every form shares these; the factory builds one and hands it to each
	// form it makes. The logger is the TotalForm channel, which autowiring
	// cannot pick, so the definition is spelled out.
	FormServices::class => fn (ContainerInterface $container): FormServices => new FormServices(
		objectFetcher           : $container->get(ObjectFetcher::class),
		collectionFetcher       : $container->get(CollectionFetcher::class),
		collectionLister        : $container->get(CollectionLister::class),
		collectionReader        : $container->get(IndexReader::class),
		indexFilter             : $container->get(IndexFilter::class),
		schemaFetcher           : $container->get(SchemaFetcher::class),
		schemaLister            : $container->get(SchemaLister::class),
		accessGroupLister       : $container->get(AccessGroupLister::class),
		collectionEditionService: $container->get(CollectionEditionService::class),
		editionFeatures         : $container->get(EditionFeatureService::class),
		dataViewFilter          : $container->get(DataViewFilter::class),
		csrfManager             : $container->get(CSRFTokenManager::class),
		config                  : $container->get(Config::class),
		metaResolver            : $container->get(PropertyMetaResolver::class),
		logger                  : $container->get(LoggerFactory::class)->channelLogger(LogChannel::TotalForm),
		templateLister          : $container->get(TemplateLister::class),
		pageMiddlewareRegistry  : $container->get(PageMiddlewareRegistry::class),
		navRegistry             : $container->get(AdminNavRegistry::class),
		dataViewLister          : $container->get(DataViewLister::class),
		session                 : $container->get(SessionInterface::class),
		guard                   : $container->get(AccessGuard::class),
		actors                  : $container->get(ActorContext::class),
		mailers                 : $container->get(MailerFetcher::class),
		uploads                 : $container->get(PublicUploadPolicy::class),
		paymentProviders        : $container->get(PaymentProviderRegistry::class),
		uniques                 : $container->get(UniqueValueChecker::class),
	),

	// Built with the engine, and given the core and extension assets then.
	TotalCMSTwigAdapter::class => function (ContainerInterface $container): TotalCMSTwigAdapter {
		$adapter = new TotalCMSTwigAdapter(
			$container->get(Config::class),
			$container->get(TotalFormFactory::class),
			$container->get(LicenseStatus::class),
			$container->get(EditionTwigAdapter::class),
			$container->get(LoggerFactory::class),
			$container->get(RenderTwigAdapter::class),
			$container->get(ViewTwigAdapter::class),
			$container->get(SchemaTwigAdapter::class),
			$container->get(AuthTwigAdapter::class),
			$container->get(DataTwigAdapter::class),
			$container->get(MediaTwigAdapter::class),
			$container->get(CollectionTwigAdapter::class),
			$container->get(AdminTwigAdapter::class),
			$container->get(BuilderTwigAdapter::class),
			$container->get(FeedTwigAdapter::class),
			new LocaleTwigAdapter($container->get(TranslationService::class), $container->get(Config::class)),
			new UtilsTwigAdapter(),
			$container->get(SeoTwigAdapter::class),
			new BadgeTwigAdapter(),
			$container->get(CartTwigAdapter::class),
			$container->get(CommerceTwigAdapter::class),
			$container->get(RatingTwigAdapter::class),
			$container->get(CommentsTwigAdapter::class),
			// Lazy: the engine's `cms` global is this adapter.
			fn (): TwigEngine => $container->get(TwigEngine::class),
		);
		$container->get(ExtensionTwigWiring::class)->wireAssets($adapter);

		return $adapter;
	},

	// A PHP 8.4 lazy proxy. Building the engine builds every Twig adapter and
	// what each needs, about 170 services, and the page router, which every
	// request passes through, takes it in its constructor. Holding the proxy
	// costs nothing; the first call on it builds the engine, adds what the
	// extensions registered, and from then on the proxy passes calls to it.
	// Twig 4 issues found by renders and scans (Total CMS 3.8 moves to Twig 4).
	TwigCompatStore::class => fn (ContainerInterface $container): TwigCompatStore => new TwigCompatStore(
		$container->get(AtomicJsonStore::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::Twig),
	),

	TwigEngine::class => fn (ContainerInterface $container): TwigEngine => new ReflectionClass(TwigEngine::class)->newLazyProxy(
		function () use ($container): TwigEngine {
			$core   = $container->get(TotalCMSTwigExtension::class);
			$engine = new TwigEngine(
				$container->get(Config::class),
				$core,
				$container->get(DevModeManager::class),
				$container->get(TemplateDesignerPreprocessor::class),
				$container->get(TemplateDesignerSync::class),
				$container->get(BuilderTemplatePaths::class),
				$container->get(FragmentCache::class),
				$container->get(TwigCompatCollector::class),
			);
			$container->get(ExtensionTwigWiring::class)->wireEngine($engine, $core);

			return $engine;
		},
	),

	ExtensionTwigWiring::class => fn (ContainerInterface $container): ExtensionTwigWiring => new ExtensionTwigWiring(
		$container->get(ExtensionManager::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::Extensions),
	),

	// Spelled out for the lazy engine: `cms.cart` renders the cart partials,
	// and the engine's `cms` global holds this adapter.
	CartTwigAdapter::class => fn (ContainerInterface $container): CartTwigAdapter => new CartTwigAdapter(
		$container->get(CommerceGate::class),
		$container->get(CartService::class),
		$container->get(CartStore::class),
		$container->get(PricingContextFactory::class),
		$container->get(ProductCatalog::class),
		$container->get(SessionInterface::class),
		$container->get(CSRFTokenManager::class),
		$container->get(Config::class),
		fn (): TwigEngine => $container->get(TwigEngine::class),
		$container->get(PaymentProviderRegistry::class),
		$container->get(MoneyFilter::class),
		// Lazy: checkout is built only when a checkout form is shown.
		fn (): CheckoutService => $container->get(CheckoutService::class),
		$container->get(AmountField::class),
		$container->get(CommerceSettings::class),
		$container->get(CurrentCustomer::class),
		$container->get(CommerceText::class),
	),

	// Spelled out for the same reason, and so checkout is built only when a pay page asks.
	CommerceTwigAdapter::class => fn (ContainerInterface $container): CommerceTwigAdapter => new CommerceTwigAdapter(
		$container->get(CommerceGate::class),
		$container->get(PaymentProviderRegistry::class),
		$container->get(CommerceSettings::class),
		$container->get(ProductCatalog::class),
		$container->get(PricingService::class),
		$container->get(PricingContextFactory::class),
		$container->get(TemplateQuery::class),
		$container->get(ActorContext::class),
		$container->get(MoneyFilter::class),
		$container->get(CustomerOrders::class),
		$container->get(DownloadLinks::class),
		$container->get(CustomerSubscriptions::class),
		fn (): CheckoutService => $container->get(CheckoutService::class),
		// Lazy, and through the cart's own adapter: it prices the cart once for the page.
		fn (): CartTwigAdapter => $container->get(CartTwigAdapter::class),
		fn (): TwigEngine => $container->get(TwigEngine::class),
		fn (): CommerceDashboardView => $container->get(CommerceDashboardView::class),
		fn (): AccountLink => $container->get(AccountLink::class),
		fn (): BusinessDetails => $container->get(BusinessDetails::class),
	),

	// HttpClientInterface → GuzzleHttpClient. Interface binding (autowiring can't
	// resolve interfaces without an explicit mapping). All other middleware,
	// services, and edition gates above (auth, access control, license,
	// editions, cache, data views, twig, etc.) are autowired — their
	// constructors take only typed class dependencies that PHP-DI resolves.
	HttpClientInterface::class => fn (): HttpClientInterface => new GuzzleHttpClient(),

	// Explicit for the same reason as ObjectRepository above: LoggerInterface
	// has no default binding in this container.
	VideoMetadataFetcher::class => fn (ContainerInterface $container): VideoMetadataFetcher => new VideoMetadataFetcher(
		$container->get(HttpClientInterface::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::App),
	),

	// Explicit because the constructor takes a plain array of providers —
	// autowiring can't resolve that. Same provider list EmbedBuilder builds
	// for its own (unrelated) private resolver.
	VideoUrlResolver::class => fn (): VideoUrlResolver => new VideoUrlResolver(VideoUrlResolver::defaultProviders()),

	// Explicit because the constructor is variadic. The order is the order the
	// nodes appear in the @graph, and it matters: the builder keeps the FIRST
	// node for any repeated @id, and cross-references read best top-down.
	JsonLdBuilder::class => fn (): JsonLdBuilder => new JsonLdBuilder(
		new OrganizationProvider(),
		new WebSiteProvider(),
		new WebPageProvider(),
		new BreadcrumbProvider(),
		new ArticleProvider(),
	),

	JumpStartExporter::class => fn (ContainerInterface $container): JumpStartExporter => new JumpStartExporter(
		$container->get(CollectionLister::class),
		$container->get(SchemaLister::class),
		$container->get(SchemaFetcher::class),
		$container->get(ObjectFetcher::class),
		$container->get(IndexReader::class),
		$container->get(TemplateLister::class),
		$container->get(TemplateFetcher::class),
		new JumpStartData(),
		$container->get(CacheManager::class),
		$container->get(BuilderOrderRepository::class),
		$container->get(LoggerFactory::class),
		$container->get(AccessGroupExport::class),
	),

	EventDispatcher::class => function (ContainerInterface $container): EventDispatcher {
		$extLevel   = LoggerFactory::resolveLevel((string)($container->get(Config::class)->extensions['logLevel'] ?? 'info'), Level::Info);
		$dispatcher = new EventDispatcher(
			$container->get(LoggerFactory::class)->channelLogger(LogChannel::Events, $extLevel),
			$container->get(ActorContext::class),
		);

		// Register internal listeners with lazy resolution to avoid circular deps.
		// Listeners are resolved from the container on first event dispatch, not at registration time.
		$lazy = fn (string $class, string $method): Closure => function (array $payload) use ($container, $class, $method): void {
			$container->get($class)->$method($payload);
		};

		// CollectionMetadataListener (priority -100 = before extensions). No
		// object.created: OidAllocator::recordCreate() counts creates, since
		// only ObjectSaver knows whether its create took an ${oid} number.
		$dispatcher->listen(CoreEvent::OBJECT_UPDATED, $lazy(CollectionMetadataListener::class, 'onObjectUpdated'), -100);
		$dispatcher->listen(CoreEvent::OBJECT_DELETED, $lazy(CollectionMetadataListener::class, 'onObjectDeleted'), -100);
		// Flush the collection count after a batch import. Priority -110 runs it
		// BEFORE IndexBuildListener's -100 rebuild so it can clear the in-memory
		// OID bump and write the true count before buildIndex reads the cache
		// (otherwise the bump leaks to disk and the count double-counts).
		$dispatcher->listen(CoreEvent::IMPORT_COMPLETED, $lazy(CollectionMetadataListener::class, 'onImportCompleted'), -110);

		// McpSessionListener — drops MCP client sessions when the published
		// tool surface may have changed (per-property mcp.expose, collection
		// mcp.access toggle, new/removed collections). Clients auto-reconnect
		// and pick up the fresh surface on next request. mcp.* settings are
		// handled directly in SettingsSaver — no settings-save event yet.
		$dispatcher->listen('schema.saved', $lazy(McpSessionListener::class, 'onToolSurfaceChange'), -100);
		$dispatcher->listen('collection.created', $lazy(McpSessionListener::class, 'onToolSurfaceChange'), -100);
		$dispatcher->listen('collection.updated', $lazy(McpSessionListener::class, 'onToolSurfaceChange'), -100);
		$dispatcher->listen('collection.deleted', $lazy(McpSessionListener::class, 'onToolSurfaceChange'), -100);

		// TwigCompatTemplateListener — a saved template is re-checked for
		// Twig 4 issues at once, so a fix leaves the report straight away.
		$dispatcher->listen(CoreEvent::TEMPLATE_SAVED, $lazy(TwigCompatTemplateListener::class, 'onTemplateSaved'), -100);

		// ExtensionSkillListener — an enabled extension's agent skill lands in
		// .claude/skills/ at once, a disabled one's is removed. Best effort.
		$dispatcher->listen(CoreEvent::EXTENSION_ENABLED, $lazy(ExtensionSkillListener::class, 'onExtensionToggled'), -100);
		$dispatcher->listen(CoreEvent::EXTENSION_DISABLED, $lazy(ExtensionSkillListener::class, 'onExtensionToggled'), -100);

		// IndexBuildListener. No object.created, object.updated or
		// object.deleted: a save and a delete write their own row in
		// ObjectRepository, before any event fires.
		$dispatcher->listen('schema.saved', $lazy(IndexBuildListener::class, 'onSchemaSaved'), -100);
		$dispatcher->listen('import.completed', $lazy(IndexBuildListener::class, 'onImportCompleted'), -100);
		// bulk.deleted — one build after a bulk delete batch, which also
		// puts the collection's object count right.
		$dispatcher->listen('bulk.deleted', $lazy(IndexBuildListener::class, 'onBulkDeleted'), -100);

		// PasswordChangeListener — an account is told by email that its
		// password was changed, whatever changed it.
		$dispatcher->listen(CoreEvent::OBJECT_UPDATED, $lazy(PasswordChangeListener::class, 'onObjectUpdated'), -40);

		// EngagementAggregateListener — a rated or commented object keeps the
		// count of its approved reviews and comments. Priority -40: after the
		// -100 listeners above have put the engagement collection's own
		// bookkeeping right, before extension listeners at 0.
		foreach ([CoreEvent::OBJECT_CREATED, CoreEvent::OBJECT_UPDATED, CoreEvent::OBJECT_DELETED] as $event) {
			$dispatcher->listen($event, $lazy(EngagementAggregateListener::class, 'onObjectChanged'), -40);
		}
		foreach ([CoreEvent::IMPORT_CREATED, CoreEvent::IMPORT_UPDATED] as $event) {
			$dispatcher->listen($event, $lazy(EngagementAggregateListener::class, 'onImportObject'), -40);
		}
		foreach ([CoreEvent::BULK_DELETED, CoreEvent::IMPORT_COMPLETED] as $event) {
			$dispatcher->listen($event, $lazy(EngagementAggregateListener::class, 'onBatchEnd'), -40);
		}

		// DataViewListener
		$dispatcher->listen('object.created', $lazy(DataViewListener::class, 'onObjectChanged'), -100);
		$dispatcher->listen('object.updated', $lazy(DataViewListener::class, 'onObjectChanged'), -100);
		$dispatcher->listen('object.deleted', $lazy(DataViewListener::class, 'onObjectChanged'), -100);

		// FragmentCacheInvalidationListener — bumps a collection's generational
		// version counter so {% cache %} fragments tagged with it are busted.
		// Subscribes to import.created/import.updated too (those replace
		// object.* during an import).
		$dispatcher->listen('object.created', $lazy(FragmentCacheInvalidationListener::class, 'onObjectChanged'), -100);
		$dispatcher->listen('object.updated', $lazy(FragmentCacheInvalidationListener::class, 'onObjectChanged'), -100);
		$dispatcher->listen('object.deleted', $lazy(FragmentCacheInvalidationListener::class, 'onObjectChanged'), -100);
		$dispatcher->listen('import.created', $lazy(FragmentCacheInvalidationListener::class, 'onObjectChanged'), -100);
		$dispatcher->listen('import.updated', $lazy(FragmentCacheInvalidationListener::class, 'onObjectChanged'), -100);

		// DeckFileCleanupListener — diff-on-save deletion of orphaned deck-item uploads
		$dispatcher->listen('object.updated', $lazy(DeckFileCleanupListener::class, 'onObjectUpdated'), -100);

		// CacheInvalidationListener
		$dispatcher->listen('collection.created', $lazy(CacheInvalidationListener::class, 'onCollectionChanged'), -90);
		$dispatcher->listen('collection.updated', $lazy(CacheInvalidationListener::class, 'onCollectionChanged'), -90);
		$dispatcher->listen('collection.deleted', $lazy(CacheInvalidationListener::class, 'onCollectionChanged'), -90);
		$dispatcher->listen('import.completed', $lazy(CacheInvalidationListener::class, 'onCollectionChanged'), -90);
		$dispatcher->listen('schema.saved', $lazy(CacheInvalidationListener::class, 'onSchemaSaved'), -90);

		// McpResourceSubscriptionListener — fans out notifications/resources/updated
		// to MCP sessions subscribed to a collection's tcms:// URI. Listener
		// holds in-memory per-(uri, request) coalescing; EventDispatcher's
		// import suspension automatically suppresses object.* events during
		// JumpStart imports so we don't fire notification storms.
		// Subscriptions are gated by mcp.subscriptionsEnabled — the listener
		// still runs but McpServerFactory does not install our reverse-index
		// SubscriptionManagerInterface when the kill switch is off, so the
		// index stays empty and the notifier finds zero subscribers.
		$dispatcher->listen('object.created', $lazy(McpResourceSubscriptionListener::class, 'onObjectCreated'), -80);
		$dispatcher->listen('object.updated', $lazy(McpResourceSubscriptionListener::class, 'onObjectUpdated'), -80);
		$dispatcher->listen('object.deleted', $lazy(McpResourceSubscriptionListener::class, 'onObjectDeleted'), -80);

		// ReloadPulseListener — Builder live-reload
		$dispatcher->listen('template.saved', $lazy(ReloadPulseListener::class, 'onTemplateSaved'), -50);
		$dispatcher->listen('object.created', $lazy(ReloadPulseListener::class, 'onObjectChanged'), -50);
		$dispatcher->listen('object.updated', $lazy(ReloadPulseListener::class, 'onObjectChanged'), -50);
		$dispatcher->listen('devmode.disabled', $lazy(ReloadPulseListener::class, 'onDevModeDisabled'), -50);

		// ContentChangeListener — push content changes to the active search
		// provider's index/delete. Skips when active=text or indexOnSave=false;
		// failures enqueue search.reindex jobs for retry. Priority -50 so it
		// runs after the metadata/index listeners (-100) but before extension
		// listeners (default 0).
		$dispatcher->listen('object.created', $lazy(ContentChangeListener::class, 'onObjectSaved'), -50);
		$dispatcher->listen('object.updated', $lazy(ContentChangeListener::class, 'onObjectSaved'), -50);
		$dispatcher->listen('object.deleted', $lazy(ContentChangeListener::class, 'onObjectDeleted'), -50);

		// ObjectBackupListener — keeps each record's pre-save state on update
		// and its final state on delete, in .system/backups/objects/. Reads
		// `previous` off the payload (the file on disk is already the new
		// version by now), so it is a pure listener with no write-path hook.
		// Import-suspended object.updated never reaches it, so bulk imports
		// don't flood the store. Priority -50, same tier as search.
		$dispatcher->listen('object.updated', $lazy(ObjectBackupListener::class, 'onObjectUpdated'), -50);
		$dispatcher->listen('object.deleted', $lazy(ObjectBackupListener::class, 'onObjectDeleted'), -50);

		// IndexNowListener — queues an IndexNow submission for the URL a save
		// or delete affects, by the sitemap's own inclusion rules. Queued, not
		// sent: a save never waits on a search engine. Off unless Site SEO
		// enables it. Priority -40: after the index/metadata tier so the
		// collection state it reads is current.
		$dispatcher->listen('object.created', $lazy(IndexNowListener::class, 'onObjectSaved'), -40);
		$dispatcher->listen('object.updated', $lazy(IndexNowListener::class, 'onObjectSaved'), -40);
		$dispatcher->listen('object.deleted', $lazy(IndexNowListener::class, 'onObjectDeleted'), -40);
		// Imports replace object.created/updated with import.created/updated for
		// the collection mid-import; the listener buffers those and flushes on
		// import.completed (and at a size cap, and at process end).
		$dispatcher->listen('import.created', $lazy(IndexNowListener::class, 'onImportSaved'), -40);
		$dispatcher->listen('import.updated', $lazy(IndexNowListener::class, 'onImportSaved'), -40);
		$dispatcher->listen('import.completed', $lazy(IndexNowListener::class, 'onImportCompleted'), -40);

		// IndexNowKeyListener — a new IndexNow key whenever Site SEO turns
		// IndexNow on, and the stored key kept on every other save. It writes
		// the record a second time, so it runs last: every other listener is
		// done with the first write before the second one starts.
		$dispatcher->listen('object.created', $lazy(IndexNowKeyListener::class, 'onObjectSaved'), -200);
		$dispatcher->listen('object.updated', $lazy(IndexNowKeyListener::class, 'onObjectSaved'), -200);
		$dispatcher->listen('import.created', $lazy(IndexNowKeyListener::class, 'onImportSaved'), -200);
		$dispatcher->listen('import.updated', $lazy(IndexNowKeyListener::class, 'onImportSaved'), -200);

		// PromptChangeListener — invalidates the PromptDiscoveryService in-memory
		// cache whenever an mcp-prompt object changes so prompt edits go live
		// without a process restart. Priority -50 (same tier as ContentChangeListener).
		$dispatcher->listen('object.created', $lazy(PromptChangeListener::class, 'onObjectChanged'), -50);
		$dispatcher->listen('object.updated', $lazy(PromptChangeListener::class, 'onObjectChanged'), -50);
		$dispatcher->listen('object.deleted', $lazy(PromptChangeListener::class, 'onObjectChanged'), -50);

		// CartLoginListener — joins the cart a visitor started to the cart
		// stored for the customer they sign in as. It must run on the event:
		// the password and passkey logins destroy the session right after it.
		$dispatcher->listen(CoreEvent::USER_LOGIN, $lazy(CartLoginListener::class, '__invoke'));

		// ActivityListener — records who changed, downloaded or was refused
		// what, for Utilities → Activity. Priority 100 = after the core
		// listeners; it only writes a row, so order among the 100s is moot.
		foreach (ActivityListener::EVENTS as $activityEvent) {
			$dispatcher->listen(
				$activityEvent,
				static function (array $payload) use ($container, $activityEvent): void {
					$container->get(ActivityListener::class)->handle($activityEvent, $payload);
				},
				100,
			);
		}

		// WebhookEventListener — queues a delivery for every webhook registered
		// through POST /api/webhooks for the event. Queued, not sent: a save
		// never waits on a receiver. Priority 100, as automations below: after
		// all core listeners, so the index is current when a receiver reads back.
		foreach (WebhookSubscriptionData::EVENTS as $webhookEvent) {
			$dispatcher->listen(
				$webhookEvent,
				static function (array $payload) use ($container, $webhookEvent): void {
					$container->get(WebhookEventListener::class)->handle($webhookEvent, $payload);
				},
				100,
			);
		}

		// AutomationEventSubscriber — fans every core event out to matching
		// event-trigger automations (enqueued async). Priority 100 = after all
		// core listeners, so index/cache are already updated when an automation
		// reads. Lazily resolved so a fresh automation is picked up per dispatch.
		foreach (CoreEvent::ALL as $automationEvent) {
			$dispatcher->listen(
				$automationEvent,
				static function (array $payload) use ($container, $automationEvent): void {
					$container->get(AutomationEventSubscriber::class)->handle($automationEvent, $payload);
				},
				100,
			);
		}

		return $dispatcher;
	},

	// -------------------------------------------------------------------------
	// Extensions
	// -------------------------------------------------------------------------

	// Commerce asks one gate everywhere: Pro, and the Commerce add-on on the license.
	CommerceGate::class => \DI\get(LicenseCommerceGate::class),

	// The store's automation: the payment provider is asked about the orders
	// still waiting to be paid. The gate and the reconciler (with it the whole
	// of what a paid order sets off) are built only when it runs.
	OrderReconcileAutomation::class => fn (ContainerInterface $container): OrderReconcileAutomation => new OrderReconcileAutomation(
		$container->get(Config::class),
		static fn (): CommerceGate => $container->get(CommerceGate::class),
		static fn (): OrderReconciler => $container->get(OrderReconciler::class),
	),

	// Core's own automations, beside the site's and the extensions'. Their
	// handler is code, so the Automations page lists them read-only, as it
	// does an extension's. The Automation domain does not know the features,
	// so each hands its own over here; one that gives null has nothing to run
	// on this site. Extensions add theirs to the same registry when they boot.
	AutomationRegistry::class => function (ContainerInterface $container): AutomationRegistry {
		$registry = new AutomationRegistry();
		foreach ([
			$container->get(OrderReconcileAutomation::class)->definition(),
		] as $definition) {
			if ($definition instanceof AutomationDefinition) {
				$registry->registerCore($definition);
			}
		}

		return $registry;
	},

	// Which part of the store handles which kind of provider event. The
	// handler is fetched when an event arrives, not when the router is built.
	// A payment event goes through PaymentCatchUp, which first makes sure the
	// store knows about the payment a refund or a dispute is about.
	ProviderEventRouter::class => function (ContainerInterface $container): ProviderEventRouter {
		$router = new ProviderEventRouter();
		$router->handle(PaymentEvent::class, static function (PaymentEvent $event) use ($container): void {
			$container->get(PaymentCatchUp::class)->process($event);
		});
		// A provider's word about a subscription: a period paid, a charge failed, the end.
		$router->handle(SubscriptionEvent::class, static function (SubscriptionEvent $event) use ($container): void {
			$container->get(SubscriptionEventProcessor::class)->process($event);
		});

		return $router;
	},

	// Built by hand: it pays a renewal's order through the payment
	// processor, and the payment processor comes back to it afterward, so
	// one of the two has to be fetched late.
	SubscriptionEventProcessor::class => fn (ContainerInterface $container): SubscriptionEventProcessor => new SubscriptionEventProcessor(
		$container->get(SubscriptionRepository::class),
		$container->get(SubscriptionStateMachine::class),
		$container->get(RenewalOrderFactory::class),
		$container->get(OrderRepository::class),
		fn (): PaymentEventProcessor => $container->get(PaymentEventProcessor::class),
		$container->get(AccessGrantService::class),
		$container->get(PaymentFailedNotifier::class),
		$container->get(OrderFulfillment::class),
		$container->get(SubscriptionEvents::class),
		$container->get(LoggerFactory::class),
	),

	// What else happens once when an order is paid, beside stock, downloads
	// and the receipt. Each is fetched when it runs, not when this is built.
	SideEffectRunner::class => function (ContainerInterface $container): SideEffectRunner {
		$effects = new SideEffectRunner();

		// A code's use is counted when its order is paid, and only for an
		// order a buyer checked out: a renewal never counts.
		$effects->register('discountCounted', static function (OrderData $order) use ($container): ?OrderData {
			if (!$order->isRenewal() && $order->discountCode() !== '') {
				$container->get(DiscountRepository::class)->recordUse($order->discountCode());
			}

			return null;
		});

		// A guest's paid order is put in an account, when the store is set to:
		// before the receipt and the `order.paid` listeners, so both see whose it is.
		$effects->register('guestAccount', static fn (OrderData $order): ?OrderData => $container->get(GuestAccounts::class)->claim($order));

		// After any payment event for an order: a subscription that begins
		// with the order, and the access groups the order gives its buyer.
		$effects->after(static function (string $orderId, PaymentEvent $event) use ($container): void {
			$container->get(SubscriptionEventProcessor::class)->afterOrderEvent($orderId, $event);
		});

		return $effects;
	},

	// How an order's tax and shipping are worked out. Until the tax and
	// shipping settings are built, nothing is charged for either.
	// The store's own tax table. With Tax set to none it works nothing out.
	TaxCalculator::class      => \DI\get(TableTaxCalculator::class),
	ShippingCalculator::class => \DI\get(TableShippingCalculator::class),

	// What a paid order does to stock and to its digital lines. Neither is
	// built yet, so a paid order changes no stock and issues no links.
	InventoryApplier::class => \DI\get(StockInventoryApplier::class),
	DownloadIssuer::class   => \DI\get(DownloadGrantIssuer::class),

	// Paid products. Entitlements asks every source in its list; the license is
	// the first, and the marketplace client adds another. Neither class can be
	// autowired: one takes a list, the other a closure.
	Entitlements::class => fn (ContainerInterface $container): Entitlements => new Entitlements(
		[$container->get(LicenseEntitlementSource::class)],
		$container->get(LicenseEntitlementSource::class),
		$container->get(LicenseStatus::class),
	),

	// The manifests are read when first asked for, not here: discovery scans the disk.
	ExtensionLicense::class => fn (ContainerInterface $container): ExtensionLicense => new ExtensionLicense(
		fn (): array => $container->get(ExtensionDiscovery::class)->discover(),
		$container->get(EditionFeatureService::class),
		$container->get(Entitlements::class),
	),

	ExtensionDiscovery::class => function (ContainerInterface $container): ExtensionDiscovery {
		$extLevel = LoggerFactory::resolveLevel((string)($container->get(Config::class)->extensions['logLevel'] ?? 'info'), Level::Info);

		return new ExtensionDiscovery(
			$container->get(Config::class),
			$container->get(ManifestValidator::class),
			$container->get(LoggerFactory::class)->channelLogger(LogChannel::Extensions, $extLevel),
		);
	},

	// Explicit because LoggerInterface is not bound; the installer logs to
	// the extensions channel like the manager and discovery.
	ExtensionInstaller::class => function (ContainerInterface $container): ExtensionInstaller {
		$extLevel = LoggerFactory::resolveLevel((string)($container->get(Config::class)->extensions['logLevel'] ?? 'info'), Level::Info);

		return new ExtensionInstaller(
			$container->get(ExtensionArchive::class),
			$container->get(ExtensionDiscovery::class),
			$container->get(ExtensionStateRepository::class),
			$container->get(Config::class),
			$container->get(LoggerFactory::class)->channelLogger(LogChannel::Extensions, $extLevel),
			$container->get(ExtensionLicense::class),
		);
	},

	ExtensionSkillSync::class => function (ContainerInterface $container): ExtensionSkillSync {
		$extLevel = LoggerFactory::resolveLevel((string)($container->get(Config::class)->extensions['logLevel'] ?? 'info'), Level::Info);

		return new ExtensionSkillSync(
			$container->get(ExtensionDiscovery::class),
			$container->get(ExtensionStateRepository::class),
			new SkillInstaller(),
			$container->get(LoggerFactory::class)->channelLogger(LogChannel::Extensions, $extLevel),
		);
	},

	ExtensionSkillListener::class => function (ContainerInterface $container): ExtensionSkillListener {
		$extLevel = LoggerFactory::resolveLevel((string)($container->get(Config::class)->extensions['logLevel'] ?? 'info'), Level::Info);

		return new ExtensionSkillListener(
			$container->get(ExtensionSkillSync::class),
			$container->get(LoggerFactory::class)->channelLogger(LogChannel::Extensions, $extLevel),
		);
	},

	EnvironmentResolver::class => fn (ContainerInterface $container): EnvironmentResolver => new EnvironmentResolver(
		$container->get(Config::class),
		TotalCMS::isPreview(),
	),

	ExtensionGuard::class => function (ContainerInterface $container): ExtensionGuard {
		$extLevel = LoggerFactory::resolveLevel((string)($container->get(Config::class)->extensions['logLevel'] ?? 'info'), Level::Info);

		return new ExtensionGuard(
			$container->get(EnvironmentResolver::class),
			$container->get(CacheManager::class),
			$container->get(ExtensionStateRepository::class),
			$container->get(LoggerFactory::class)->channelLogger(LogChannel::Extensions, $extLevel),
			$container->get(ExtensionProfiler::class),
		);
	},

	ExtensionProfiler::class => function (ContainerInterface $container): ExtensionProfiler {
		$config   = $container->get(Config::class);
		$extLevel = LoggerFactory::resolveLevel((string)($config->extensions['logLevel'] ?? 'info'), Level::Info);

		return new ExtensionProfiler(
			$container->get(EnvironmentResolver::class),
			$container->get(CacheManager::class),
			(int)($config->extensions['profileSampleRate'] ?? 50),
			$container->get(LoggerFactory::class)->channelLogger(LogChannel::Extensions, $extLevel),
		);
	},

	ExtensionManager::class => function (ContainerInterface $container): ExtensionManager {
		$extLevel = LoggerFactory::resolveLevel((string)($container->get(Config::class)->extensions['logLevel'] ?? 'info'), Level::Info);

		return new ExtensionManager(
			$container->get(ExtensionDiscovery::class),
			$container->get(ExtensionStateRepository::class),
			$container->get(ExtensionDependencySorter::class),
			$container->get(ExtensionSettingsManager::class),
			$container,
			$container->get(LoggerFactory::class)->channelLogger(LogChannel::Extensions, $extLevel),
			$container->get(ManifestValidator::class),
			$container->get(ExtensionGuard::class),
			$container->get(ExtensionProfiler::class),
		);
	},

	// Migrations — generic one-shot data/layout migrations. The runner has a
	// custom logger handler (migrations.log) and an array literal of registered
	// migrations, so the factory stays. The migrations themselves and the
	// state repo are autowired, except where one needs a channel logger.
	BuilderPageSeoFieldsMigration::class => fn (ContainerInterface $container): BuilderPageSeoFieldsMigration => new BuilderPageSeoFieldsMigration(
		$container->get(BuilderConfigService::class),
		$container->get(IndexReader::class),
		$container->get(IndexBuilder::class),
		$container->get(ObjectRepository::class),
		$container->get(ObjectFileCodec::class),
		$container->get(ObjectFetcher::class),
		$container->get(ObjectUpdater::class),
		$container->get(Config::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::Migrations),
	),

	ClearPublicReadOnSensitiveCollectionsMigration::class => fn (ContainerInterface $container): ClearPublicReadOnSensitiveCollectionsMigration => new ClearPublicReadOnSensitiveCollectionsMigration(
		$container->get(CollectionLister::class),
		$container->get(CollectionSaver::class),
		$container->get(SchemaFetcher::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::Migrations),
	),

	EnableCollectionFeedsMigration::class => fn (ContainerInterface $container): EnableCollectionFeedsMigration => new EnableCollectionFeedsMigration(
		$container->get(CollectionLister::class),
		$container->get(CollectionSaver::class),
		$container->get(SchemaFetcher::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::Migrations),
	),

	FoldReverseSortIntoSortByMigration::class => fn (ContainerInterface $container): FoldReverseSortIntoSortByMigration => new FoldReverseSortIntoSortByMigration(
		$container->get(CollectionLister::class),
		$container->get(CollectionRepository::class),
		$container->get(CollectionSaver::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::Migrations),
	),

	SqliteIndexMigration::class => fn (ContainerInterface $container): SqliteIndexMigration => new SqliteIndexMigration(
		$container->get(CollectionLister::class),
		$container->get(StorageAdapterInterface::class),
		$container->get(JobQueuer::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::Migrations),
	),

	RetireSidecarLocksMigration::class => fn (ContainerInterface $container): RetireSidecarLocksMigration => new RetireSidecarLocksMigration(
		$container->get(CollectionLister::class),
		(string)$container->get(Config::class)->datadir,
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::Migrations),
	),

	RespellCanceledOrdersMigration::class => fn (ContainerInterface $container): RespellCanceledOrdersMigration => new RespellCanceledOrdersMigration(
		$container->get(CommerceSettings::class),
		$container->get(CollectionFetcher::class),
		$container->get(OrderRepository::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::Migrations),
	),

	LowercaseStoredEmailsMigration::class => fn (ContainerInterface $container): LowercaseStoredEmailsMigration => new LowercaseStoredEmailsMigration(
		$container->get(CollectionLister::class),
		$container->get(SchemaFetcher::class),
		$container->get(IndexRepository::class),
		$container->get(ObjectPatcher::class),
		$container->get(ActorContext::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::Migrations),
	),

	MigrationRunner::class => fn (ContainerInterface $container): MigrationRunner => new MigrationRunner(
		[
			// First: protect the data folder before anything else writes to it.
			$container->get(ProtectDataDirectoryMigration::class),
			$container->get(LegacyTemplatesMigration::class),
			$container->get(EnsureMcpPromptCollectionMigration::class),
			$container->get(EnsureAutomationsCollectionMigration::class),
			$container->get(BuilderPageSeoFieldsMigration::class),
			$container->get(ClearPublicReadOnSensitiveCollectionsMigration::class),
			$container->get(EnableCollectionFeedsMigration::class),
			$container->get(FoldReverseSortIntoSortByMigration::class),
			$container->get(SqliteIndexMigration::class),
			$container->get(RetireSidecarLocksMigration::class),
			$container->get(RespellCanceledOrdersMigration::class),
			$container->get(LowercaseStoredEmailsMigration::class),
		],
		$container->get(MigrationStateRepository::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::Migrations),
	),

	// Per-page middleware infrastructure. Registry holds name → service-id
	// mappings; runner consumes the registry. Core middleware are registered
	// via the registry boot below; extensions register via ExtensionContext.
	PageMiddlewareRegistry::class => function (ContainerInterface $container): PageMiddlewareRegistry {
		$registry = new PageMiddlewareRegistry(
			$container,
			$container->get(LoggerFactory::class),
		);
		// Core middleware. Names are stable contract — once shipped, don't
		// rename without a deprecation cycle (sites have these in page records).
		$registry->register('auth', PageAuthMiddleware::class);

		return $registry;
	},

	// MCP (Model Context Protocol) Server.
	// ToolRegistry is a singleton, built the first time something uses it: an
	// MCP request, a schema save that checks tool names, `tcms mcp:*`. Building
	// it builds every core tool and what each needs (about 230 services), so
	// nothing may ask for it while the app boots. Tools then expose
	// persona-aware description builders (Phase 1) that the factory invokes
	// per-request to render the field catalog matching the resolved persona.
	ToolRegistry::class => function (ContainerInterface $container): ToolRegistry {
		$registry = new ToolRegistry();

		// Admin tools (require API key with /mcp scope).
		$container->get(SiteInfoTool::class)->register($registry);
		$container->get(SchemaTools::class)->register($registry);
		$container->get(CacheTools::class)->register($registry);
		$container->get(ExtensionTools::class)->register($registry);
		$container->get(CollectionTools::class)->register($registry);
		$container->get(UpdateCollectionTool::class)->register($registry);
		$container->get(DeleteCollectionTool::class)->register($registry);
		$container->get(ObjectTools::class)->register($registry);
		$container->get(DeleteObjectTool::class)->register($registry);
		$container->get(FileTools::class)->register($registry);
		// Read-only: list_templates / get_template. No save tool — writing
		// Twig is a larger authority grant than writing content and is a
		// separate decision.
		$container->get(TemplateTools::class)->register($registry);

		// Public tools (work for both admin and public personas; per-collection
		// access is enforced inside each handler via McpSchemaResolver).
		$container->get(QueryCollectionTool::class)->register($registry);
		$container->get(GetObjectTool::class)->register($registry);
		$container->get(SearchCollectionTool::class)->register($registry);
		$container->get(ListCollectionsTool::class)->register($registry);
		$container->get(DescribeCollectionTool::class)->register($registry);
		$container->get(SearchCollectionsTool::class)->register($registry);
		$container->get(GetResourceTool::class)->register($registry);

		// ChatGPT-compatibility tools. Named literally `search` / `fetch`
		// (exempt from mcp.toolPrefix) per OpenAI's connector contract; thin
		// adapters over the cross-collection search + get_object paths. Registered
		// here at container build so they claim the names before SchemaToolRegistrar
		// runs at request time (a saved-query tool named search/fetch would then
		// collide and be skipped — acceptable, the literal names are reserved).
		$container->get(SearchTool::class)->register($registry);
		$container->get(FetchTool::class)->register($registry);

		// DataView tools (Phase 2 Chunk F) — parallel surface to the
		// collection tools, scoped to views. Public persona only sees views
		// marked mcp.access: 'public' per the per-view config; the tools
		// enforce that at handler time.
		$container->get(ListViewsTool::class)->register($registry);
		$container->get(QueryViewTool::class)->register($registry);
		$container->get(GetViewTool::class)->register($registry);
		$container->get(DescribeViewTool::class)->register($registry);

		// Extension tools last, so a name a core tool has is refused (logged).
		// The extensions registered theirs while the app booted, before
		// anything could use this registry.
		new McpExtensionRegistrar($container->get(LoggerFactory::class)->channelLogger(LogChannel::Extensions))
			->register($registry, $container->get(ExtensionManager::class)->getAllMcpTools());

		return $registry;
	},

	// ResourceRegistry is a singleton, built on first use like ToolRegistry,
	// via CollectionResourceRegistrar + DataViewResourceRegistrar. The DataView
	// registrar adds per-view tcms://view/{id} resources plus a single
	// tcms://view/{id} template. Extension resources go in last, under the
	// same strict-deny rule as extension tools. Per-resource access is enforced
	// by McpServerFactory::build()'s persona-filtered iteration.
	ResourceRegistry::class => function (ContainerInterface $container): ResourceRegistry {
		$registry = new ResourceRegistry();
		$container->get(CollectionResourceRegistrar::class)->registerAll($registry);
		$container->get(DataViewResourceRegistrar::class)->registerAll($registry);

		$extensions = $container->get(ExtensionManager::class);
		$registrar  = new McpExtensionRegistrar($container->get(LoggerFactory::class)->channelLogger(LogChannel::Extensions));
		$registrar->registerResources($registry, $extensions->getAllMcpResources());
		$registrar->registerResourceTemplates($registry, $extensions->getAllMcpResourceTemplates());

		return $registry;
	},

	// MCP session store. Sessions are short-lived (1h TTL), per-client transport
	// state — same conceptual shape as PHP sessions, which T3 also keeps under
	// tmpdir. Not domain data, so doesn't belong in tcms-data/.system. Operator
	// "clear cache" flows don't touch this; session expiry handles cleanup.
	McpSessionStoreInterface::class => function (ContainerInterface $container): McpSessionStoreInterface {
		$dir = $container->get(Config::class)->tmpdir . '/mcp-sessions';
		if (!is_dir($dir)) {
			@mkdir($dir, 0755, true);
		}

		// Wrapped so a corrupt session file is discarded instead of throwing a
		// JsonException on every later request for that session — see
		// ResilientSessionStore for the write race that produces them.
		return new ResilientSessionStore(
			new McpFileSessionStore($dir, 3600),
			$dir,
			$container->get(LoggerFactory::class)
				->channelLogger(LogChannel::McpActivity, Level::Debug),
		);
	},

	// McpToolsValidator needs an explicit definition so it gets a logger bound
	// to the mcp-activity log channel (same as SchemaToolRegistrar).
	// Config is injected so the prefix-inclusive 64-char length check can
	// read mcp.toolPrefix at save time.
	McpToolsValidator::class => fn (ContainerInterface $container): McpToolsValidator => new McpToolsValidator(
		$container->get(ToolRegistry::class),
		$container->get(LoggerFactory::class)
			->channelLogger(LogChannel::McpToolsValidator, Level::Debug),
		$container->get(Config::class),
	),

	// SchemaToolRegistrar needs an explicit definition so it gets the same
	// mcp-activity logger as McpServerFactory rather than the generic
	// LoggerInterface (which is not bound to a concrete class by default).
	SchemaToolRegistrar::class => fn (ContainerInterface $container): SchemaToolRegistrar => new SchemaToolRegistrar(
		$container->get(CollectionRepository::class),
		$container->get(McpSchemaResolver::class),
		$container->get(SavedQueryToolFactory::class),
		$container->get(LoggerFactory::class)
			->channelLogger(LogChannel::McpSchemaTools, Level::Debug),
	),

	// DataViewDependencyResolver needs an explicit definition because LoggerInterface
	// is not bound to a concrete class by default in this container.
	DataViewDependencyResolver::class => fn (ContainerInterface $container): DataViewDependencyResolver => new DataViewDependencyResolver(
		$container->get(IndexReader::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::DataViews),
	),

	// PromptDiscoveryService needs an explicit definition so it gets the mcp-activity
	// logger channel. PromptRenderer and PromptRegistrar autowire from type hints.
	PromptDiscoveryService::class => fn (ContainerInterface $container): PromptDiscoveryService => new PromptDiscoveryService(
		$container->get(IndexFilter::class),
		$container->get(CollectionRepository::class),
		$container->get(McpSchemaResolver::class),
		$container->get(LoggerFactory::class)
			->channelLogger(LogChannel::McpPrompts, Level::Debug),
	),

	SecurityAuditor::class => fn (ContainerInterface $container): SecurityAuditor => new SecurityAuditor(
		$container->get(Config::class),
		array_map(fn (string $class): SecurityCheck => $container->get($class), SecurityAuditor::CHECKS),
		$container->get(SiteProbe::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::App),
	),

	// McpServerFactory needs an explicit definition for its custom logger
	// handler — `mcp-activity.log` at Debug level so the SDK's per-call
	// dispatch messages ("Executing tool …" / "Tool executed successfully"
	// / "Error while executing tool") get captured. The Info default would
	// skip those debug messages, leaving the activity trace blank.
	//
	// McpAuth, McpDescriptionResolver, and McpSchemaResolver are autowired —
	// their dependencies (Config, ApiKeyAuthenticator, SchemaFetcher, etc.)
	// all resolve through the container without custom factory logic.
	McpServerFactory::class => fn (ContainerInterface $container): McpServerFactory => new McpServerFactory(
		$container->get(ToolRegistry::class),
		$container->get(ResourceRegistry::class),
		$container->get(McpSubscriptionManager::class),
		$container->get(Config::class),
		$container->get(McpSessionStoreInterface::class),
		$container->get(LoggerFactory::class)
			->channelLogger(LogChannel::McpActivity, Level::Debug),
		$container->get(SchemaToolRegistrar::class),
		$container->get(PromptDiscoveryService::class),
		$container->get(PromptRegistrar::class),
		$container->get(ExtensionManager::class),
		$container->get(PersonaContext::class),
		$container->get(OAuthScopeRegistry::class),
		$container->get(OAuthActivityLogger::class),
		$container->get(NotificationBusInterface::class),
		$container->get(EditionFeatureService::class),
		$container->get(McpToolActivity::class),
	),

	// Subscription storage: reverse URI→sessionIds index at
	// {tmpdir}/mcp-subscriptions.json. Lives OUTSIDE /mcp-sessions/ because
	// McpSessionInvalidator::invalidateAll() wipes every file in that
	// directory whenever the tool surface changes; the subscription index
	// outlives session invalidations.
	SubscriptionIndex::class => fn (ContainerInterface $container): SubscriptionIndex => new SubscriptionIndex(
		$container->get(Config::class)->tmpdir . '/mcp-subscriptions.json',
	),

	// McpSubscriptionManager wraps the SDK default with reverse-index writes.
	// Logger writes to mcp-activity.log alongside other MCP traces so
	// index-write failures surface in the standard MCP log file.
	McpSubscriptionManager::class => fn (ContainerInterface $container): McpSubscriptionManager => new McpSubscriptionManager(
		$container->get(SubscriptionIndex::class),
		$container->get(LoggerFactory::class)
				->channelLogger(LogChannel::McpSubscription, Level::Debug),
	),

	// McpNotificationService fans out notifications/resources/updated to
	// every subscribed session when an object.* event fires. The McpServerFactory
	// builds the Protocol per request via the SDK; we cannot reuse that one
	// here, but Protocol holds no per-session state — its constructor is
	// session-agnostic and sendNotification takes session as a parameter. We
	// build one Protocol against the SessionManager and reuse it across calls.
	// Shared notification log for the modern (2026-07-28) era, where nobody
	// tracks subscribers and each `subscriptions/listen` stream reads forward
	// and filters for itself. File-backed for the same reason the session store
	// is: the request that writes an object and the one holding a stream open
	// are different PHP-FPM workers, and T3's APCu-first cache is per-process.
	// Sits beside mcp-subscriptions.json, outside /mcp-sessions/, so
	// McpSessionInvalidator::invalidateAll() cannot wipe it.
	FileNotificationBus::class => fn (ContainerInterface $container): FileNotificationBus => new FileNotificationBus(
		$container->get(Config::class)->tmpdir . '/mcp-notifications.json',
		logger: $container->get(LoggerFactory::class)
			->channelLogger(LogChannel::McpNotification, Level::Debug),
	),

	// Consumers depend on the interface, not the file implementation — the
	// modern era's storage is an operational choice, and binding it here is
	// what lets a test substitute one.
	NotificationBusInterface::class => fn (ContainerInterface $container): NotificationBusInterface => $container->get(FileNotificationBus::class),

	// One object change, both protocol eras. The handshake era pushes into each
	// subscribed session's queue; the modern era appends once to the bus. The
	// listener knows about neither — it holds a ResourceNotifier and calls it.
	ResourceNotifier::class => function (ContainerInterface $container): ResourceNotifier {
		$logger = $container->get(LoggerFactory::class)
			->channelLogger(LogChannel::McpNotification, Level::Debug);

		// Kill switch off: keep the handshake-era notifier (harmlessly finds no
		// subscribers) but do not write a bus file nothing will ever read.
		if (($container->get(Config::class)->mcp['subscriptionsEnabled'] ?? true) === false) {
			return $container->get(McpNotificationService::class);
		}

		return new CompositeResourceNotifier(
			$logger,
			$container->get(McpNotificationService::class),
			new BusResourceNotifier($container->get(NotificationBusInterface::class), $logger),
		);
	},

	McpNotificationService::class => function (ContainerInterface $container): McpNotificationService {
		$sessionManager = new McpSessionManager($container->get(McpSessionStoreInterface::class));
		$protocol       = new McpProtocol(
			requestHandlers: [],
			notificationHandlers: [],
			messageFactory: McpMessageFactory::make(),
			sessionManager: $sessionManager,
		);

		return new McpNotificationService(
			$container->get(SubscriptionIndex::class),
			$container->get(McpSubscriptionManager::class),
			$protocol,
			$sessionManager,
			$container->get(LoggerFactory::class)
				->channelLogger(LogChannel::McpNotification, Level::Debug),
		);
	},

	// === OAuth ===
	//
	// Only the entries with non-type-hinted constructor args (string paths,
	// integer TTLs) and the two league classes built via OAuthServerFactory
	// need explicit definitions. Everything else (league adapters, services,
	// admin actions) autowires from constructor type hints.

	OAuthClientRepository::class => fn (ContainerInterface $container): OAuthClientRepository => new OAuthClientRepository(
		$container->get(AtomicJsonStore::class),
		'.system/oauth-clients.json',
	),

	OAuthGrantRepository::class => fn (ContainerInterface $container): OAuthGrantRepository => new OAuthGrantRepository(
		$container->get(AtomicJsonStore::class),
		'.system/oauth-grants.json',
	),

	OAuthClientPruner::class => fn (ContainerInterface $container): OAuthClientPruner => new OAuthClientPruner(
		$container->get(OAuthClientRepository::class),
		$container->get(OAuthGrantRepository::class),
		$container->get(OAuthStateStore::class),
		$container->get(Config::class)->datadir . '/.system/.oauth-gc',
	),

	// Codes, revocations and rotated refresh tokens, outside the cache (see the
	// class docblock): a cache clear must not un-revoke a token.
	OAuthStateStore::class => fn (ContainerInterface $container): OAuthStateStore => new OAuthStateStore(
		$container->get(Config::class)->datadir . '/.system/oauth-state',
	),

	// Both lists must hold an entry as long as the token it tracks can live,
	// so their TTLs follow the configured lifetimes (see OAuthTtl).
	OAuthRevocationList::class => fn (ContainerInterface $container): OAuthRevocationList => new OAuthRevocationList(
		$container->get(OAuthStateStore::class),
		OAuthTtl::seconds($container->get(Config::class)->oauth['accessTokenTtl'] ?? null, 3600),
	),

	OAuthReplayDetector::class => fn (ContainerInterface $container): OAuthReplayDetector => new OAuthReplayDetector(
		$container->get(OAuthStateStore::class),
		refreshTokenTtlSeconds: OAuthTtl::seconds($container->get(Config::class)->oauth['refreshTokenTtl'] ?? null, 30 * 24 * 3600),
	),

	AuthorizationServer::class => fn (ContainerInterface $container): AuthorizationServer => $container->get(OAuthServerFactory::class)->buildAuthorizationServer(),

	ResourceServer::class => fn (ContainerInterface $container): ResourceServer => $container->get(OAuthServerFactory::class)->buildResourceServer(),

	OAuthActivityLogger::class => fn (ContainerInterface $container): OAuthActivityLogger => new OAuthActivityLogger(
		$container->get(LoggerFactory::class)
			->channelLogger(LogChannel::OAuthActivity, Level::Info),
	),

	AutomationActivityLogger::class => fn (ContainerInterface $container): AutomationActivityLogger => new AutomationActivityLogger(
		$container->get(LoggerFactory::class)
			->channelLogger(LogChannel::AutomationsActivity, Level::Info),
	),

	// === Search Providers Phase 5 ===

	SearchProviderRegistry::class => function (ContainerInterface $container): SearchProviderRegistry {
		$registry = new SearchProviderRegistry();
		// Built-in text provider is always registered.
		$registry->register($container->get(TextSearchProvider::class));

		return $registry;
	},

	// TextSearchProvider autowires (IndexFilter + ObjectSearcher deps,
	// both resolvable by PHP-DI). No explicit entry needed.

	SearchService::class => fn (ContainerInterface $container): SearchService => new SearchService(
		$container->get(SearchProviderRegistry::class),
		$container->get(TextSearchProvider::class),
		$container->get(LoggerFactory::class)
				->channelLogger(LogChannel::Search, Level::Info),
		$container->get(Config::class),
		$container->get(CollectionFetcher::class),
	),

	// Bind the interface to the concrete implementation so PHP-DI autowires
	// SearchServiceInterface injections (e.g. in the MCP search tools) to
	// the same singleton SearchService instance.
	SearchServiceInterface::class => fn (ContainerInterface $container): SearchService => $container->get(SearchService::class),

	// ImpersonationServiceInterface → concrete service (actions type-hint the interface
	// so unit tests can mock it without removing the final keyword from the class).
	ImpersonationServiceInterface::class => fn (ContainerInterface $container): ImpersonationService => $container->get(ImpersonationService::class),

	// === XML-RPC Publishing ===

	MethodRouter::class => function (ContainerInterface $c): MethodRouter {
		// SystemHandler needs MethodRouter (to report mt.supportedMethods), and
		// MethodRouter builds its map from the handlers below — a genuine cycle
		// if handlers were resolved eagerly. A generator defers `$c->get()` calls
		// until MethodRouter iterates over $handlers, which happens inside its
		// own constructor — by which point the MethodRouter instance being
		// constructed already exists (PHP-DI can return the in-progress
		// singleton), so SystemHandler's constructor resolves cleanly.
		//
		// Handlers are registered here as they land: SystemHandler, BlogHandler,
		// PostReadHandler, PostWriteHandler, TaxonomyHandler, UnsupportedHandler.
		$handlers = function () use ($c): Generator {
			yield $c->get(BlogHandler::class);
			yield $c->get(SystemHandler::class);
			yield $c->get(PostReadHandler::class);
			yield $c->get(PostWriteHandler::class);
			yield $c->get(TaxonomyHandler::class);
			yield $c->get(UnsupportedHandler::class);
		};

		return new MethodRouter($handlers());
	},

	// === Admin Utils page data ===

	// The utilities page → builder map. Explicit rather than autowired so the
	// set of pages each builder serves is visible in one place.
	ActivityRecorder::class => fn (ContainerInterface $container): ActivityRecorder => new ActivityRecorder(
		$container->get(ActivityRepository::class),
		$container->get(Config::class),
		$container->get(LoggerFactory::class)->channelLogger(LogChannel::Activity),
	),

	UtilsPageDataResolver::class => function (ContainerInterface $container): UtilsPageDataResolver {
		$oauth      = $container->get(OAuthPageData::class);
		$access     = $container->get(AccessPageData::class);
		$import     = $container->get(ImportPageData::class);
		$visualizer = $container->get(VisualizerPageData::class);

		return new UtilsPageDataResolver([
			'oauth-clients'         => $oauth,
			'oauth-grants'          => $oauth,
			'access-groups'         => $access,
			'api-keys'              => $access,
			'webhooks'              => $access,
			'project-setup'         => $import,
			'import-totalcms-one'   => $import,
			'import-rss'            => $import,
			'activity'              => $container->get(ActivityPageData::class),
			'backups'               => $container->get(BackupsPageData::class),
			'update'                => $container->get(UpdatePageData::class),
			'server-checker'        => $container->get(ServerCheckerPageData::class),
			'rewrite-rules'         => $container->get(RewriteRulesPageData::class),
			'sync'                  => $container->get(SyncPageData::class),
			'jumpstart'             => $container->get(JumpStartPageData::class),
			'license-manager'       => $container->get(LicensePageData::class),
			'twig-debugger'         => $container->get(TwigDebuggerPageData::class),
			'collection-visualizer' => $visualizer,
			'object-visualizer'     => $visualizer,
			'permission-matrix'     => $visualizer,
			'share-cards'           => $container->get(ShareCardsPageData::class),
		]);
	},
];
