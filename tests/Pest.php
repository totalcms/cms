<?php

use DI\Container;
use DI\ContainerBuilder;
use Firebase\JWT\JWT;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\AnimationFactoryInterface;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Interfaces\ImageManagerInterface;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\OAuth2\Server\ResourceServer;
use Mcp\Schema\RequestMeta;
use Mcp\Schema\Wire\McpHeader;
use Monolog\Level;
use Nyholm\Psr7\Factory\Psr17Factory;
use Pest\Factories\Attribute as PestAttribute;
use Pest\Factories\TestCaseFactory;
use Pest\Support\Backtrace;
use Pest\TestSuite;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Random\RandomException;
use Slim\App;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Fakes\ClosedCommerceGate;
use Tests\Fakes\FakeLicenseValidator;
use Tests\Fakes\FakePaymentProvider;
use Tests\Fakes\FakeSubscriptionProvider;
use Tests\Fakes\OfflineHttpClient;
use Tests\Fakes\OpenCommerceGate;
use Tests\Fakes\StubLicenseValidator;
use TotalCMS\Action\Admin\MediaToolAccess;
use TotalCMS\CLI\Command\BaseCommand;
use TotalCMS\Domain\AccessGroup\Data\AccessGroupData;
use TotalCMS\Domain\AccessGroup\Repository\AccessGroupRepository;
use TotalCMS\Domain\AccessGroup\Service\AccessGroupLister;
use TotalCMS\Domain\Activity\Repository\ActivityRepository;
use TotalCMS\Domain\Admin\Form\FormServices;
use TotalCMS\Domain\Admin\Nav\AdminNavRegistry;
use TotalCMS\Domain\Admin\TotalForm;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Service\ApiKeyReach;
use TotalCMS\Domain\Auth\Access\Data\UserAuthority;
use TotalCMS\Domain\Auth\Access\Service\AccessDenials;
use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Account\Service\EmailChangeHold;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Data\ActorKind;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Auth\Actor\Service\ActorResolver;
use TotalCMS\Domain\Auth\Login\Service\AuthThrottle;
use TotalCMS\Domain\Automation\Service\AutomationLoader;
use TotalCMS\Domain\Automation\Service\AutomationRunnerHealth;
use TotalCMS\Domain\Automation\Service\AutomationRunReader;
use TotalCMS\Domain\Builder\Service\BuilderConfigService;
use TotalCMS\Domain\Builder\Service\BuilderOrderService;
use TotalCMS\Domain\Builder\Service\BuilderTemplatePaths;
use TotalCMS\Domain\Builder\Service\PagePreview;
use TotalCMS\Domain\Builder\Service\PageRouter;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Cache\CacheReporter;
use TotalCMS\Domain\Cache\CacheSizingAdvisor;
use TotalCMS\Domain\Cache\Service\DevModeManager;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionEditionService;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Collection\Service\OwnerPropertyResolver;
use TotalCMS\Domain\Commerce\Cart\Data\CartItem;
use TotalCMS\Domain\Commerce\Order\Data\CheckoutInput;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Data\OrderDraft;
use TotalCMS\Domain\Commerce\Order\Service\OrderBuilder;
use TotalCMS\Domain\Commerce\Order\Service\OrderQuery;
use TotalCMS\Domain\Commerce\Payment\Data\PaymentEvent;
use TotalCMS\Domain\Commerce\Payment\Data\PaymentEventType;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentProviderRegistry;
use TotalCMS\Domain\Commerce\Pricing\Data\PricingContext;
use TotalCMS\Domain\Commerce\Store\Service\CommerceGate;
use TotalCMS\Domain\Commerce\Store\Service\CommerceInstaller;
use TotalCMS\Domain\Commerce\Store\Service\CommerceNav;
use TotalCMS\Domain\Commerce\Store\Service\CommerceText;
use TotalCMS\Domain\Commerce\Store\Service\LicenseCommerceGate;
use TotalCMS\Domain\Commerce\Subscription\Service\SubscriptionQuery;
use TotalCMS\Domain\Cron\Service\CronTokenProvider;
use TotalCMS\Domain\DataView\Service\DataViewFilter;
use TotalCMS\Domain\Engagement\Service\EngagementCollections;
use TotalCMS\Domain\Engagement\Service\ReviewId;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Extension\Repository\ExtensionStateRepository;
use TotalCMS\Domain\Extension\Service\EnvironmentResolver;
use TotalCMS\Domain\Extension\Service\ExtensionGuard;
use TotalCMS\Domain\Extension\Service\ExtensionManager;
use TotalCMS\Domain\Extension\Service\ExtensionProfiler;
use TotalCMS\Domain\Extension\Service\UnlicensedExtensions;
use TotalCMS\Domain\ImageWorks\Cache\Service\ImageCacheService;
use TotalCMS\Domain\ImageWorks\Filter\Data\FilterContext;
use TotalCMS\Domain\ImageWorks\Filter\Service\FilterRecipe;
use TotalCMS\Domain\ImageWorks\Filter\Service\ImageFilterRegistry;
use TotalCMS\Domain\Index\Service\IndexFilter;
use TotalCMS\Domain\Index\Service\IndexQueryService;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\JobQueue\Service\JobManager;
use TotalCMS\Domain\JobQueue\Service\JobQueueHealth;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\License\Data\Edition;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\License\Service\Entitlements;
use TotalCMS\Domain\License\Service\EntitlementSource;
use TotalCMS\Domain\License\Service\ExtensionLicense;
use TotalCMS\Domain\License\Service\LicenseEntitlementSource;
use TotalCMS\Domain\License\Service\LicenseKeyring;
use TotalCMS\Domain\License\Service\LicenseStatus;
use TotalCMS\Domain\License\Service\LicenseTokenVerifier;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Domain\License\Service\OfflineLicenseValidator;
use TotalCMS\Domain\Mailer\Service\Inky2;
use TotalCMS\Domain\Mailer\Service\InkyRenderer;
use TotalCMS\Domain\Media\Service\ImagickSupport;
use TotalCMS\Domain\Media\Service\VipsSupport;
use TotalCMS\Domain\Money\Money;
use TotalCMS\Domain\OAuth\Data\OAuthClientData;
use TotalCMS\Domain\OAuth\Repository\OAuthClientRepository;
use TotalCMS\Domain\OAuth\Service\OAuthServerFactory;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Object\Service\ObjectWriteGate;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;
use TotalCMS\Domain\Property\Service\PropertyMetaResolver;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaLister;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Security\CSRF\CSRFRequestValidator;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Security\CSRF\RequestOriginValidator;
use TotalCMS\Domain\Security\RateLimit\RateLimiter;
use TotalCMS\Domain\Security\Request\ClientIpResolver;
use TotalCMS\Domain\Security\Service\SecurityAuditor;
use TotalCMS\Domain\Security\Service\SecurityReportStore;
use TotalCMS\Domain\Seo\Data\SeoContext;
use TotalCMS\Domain\Seo\Data\SeoFields;
use TotalCMS\Domain\Seo\Data\SeoSettings;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Domain\Storage\AtomicJsonStore;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;
use TotalCMS\Domain\Storage\StorageFilesystemAdapter;
use TotalCMS\Domain\Template\Service\TemplateLister;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Domain\Twig\Adapter\AdminTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\AuthTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\BuilderTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\DataTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\EditionTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\MediaTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\RenderTwigAdapter;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatAlert;
use TotalCMS\Domain\Twig\Service\BuilderAssetRenderer;
use TotalCMS\Domain\Twig\Service\BuilderNavigation;
use TotalCMS\Domain\Twig\Service\BuilderTemplateRenderer;
use TotalCMS\Domain\Twig\Service\CloneDialogRenderer;
use TotalCMS\Domain\Twig\Service\CollectionTableAccess;
use TotalCMS\Domain\Twig\Service\DashboardRenderer;
use TotalCMS\Domain\Twig\Service\DepotBrowserRenderer;
use TotalCMS\Domain\Twig\Service\GalleryRenderer;
use TotalCMS\Domain\Twig\Service\GridRenderer;
use TotalCMS\Domain\Twig\Service\HtmxRenderer;
use TotalCMS\Domain\Twig\Service\ImageRenderer;
use TotalCMS\Domain\Twig\Service\JobQueueRenderer;
use TotalCMS\Domain\Twig\Service\LoadMoreRenderer;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Domain\Update\Service\UpdateChecker;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Infrastructure\Diagnostics\LogAnalyzer;
use TotalCMS\Infrastructure\Diagnostics\ServerChecker;
use TotalCMS\Slim\Test\TestResponse;
use TotalCMS\Support\Config;
use TotalCMS\Support\ContainerFactory;
use TotalCMS\Support\HttpClientInterface;
use TotalCMS\Support\HttpResponse;
use TotalCMS\Support\LazyCompiledContainer;
use TotalCMS\Support\PathResolver;
use TotalCMS\Support\PublicHttpClient;
use TotalCMS\Support\RemoteFileDownloader;
use TotalCMS\Support\Version;
use TotalCMS\TotalCMS as TotalCMSFacade;
// Aliased: a plain `TotalCMS` import would capture every unqualified
// TotalCMS\… name in this file (TotalCMS\Slim\Pest\withHeader() among them).

$_SERVER['APP_ENV'] = 'test';

require_once __DIR__ . '/worker-paths.php';

// Ensure Symfony Console Resources directory exists (missing in some CI environments)
$consoleResourcesDir = dirname((new ReflectionClass(Application::class))->getFileName()) . '/Resources';
if (!is_dir($consoleResourcesDir)) {
	is_dir($consoleResourcesDir) || mkdir($consoleResourcesDir, 0755, true);
}

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "uses()" function to bind a different classes or traits.
|
*/

// uses(Tests\TestCase::class)->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', fn () => $this->toBe(1));

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function bootstrap()
{
	// Tests reset state by wiping the data dir (recursiveDelete) and rebuilding
	// the app, but APCu lives in shared memory for the WHOLE php process and is
	// not touched by a filesystem wipe. When APCu is enabled (the test scripts
	// pass `-d apc.enable_cli=1`, making it CacheManager's L1 backend) that lets
	// cached collections/objects/indexes leak across tests — causing
	// order-dependent, flaky failures ("object already exists", X-Total 0, etc.).
	// Clearing it on every app boot makes the reset complete so each test starts
	// from a clean cache. No-op when APCu isn't loaded.
	if (function_exists('apcu_clear_cache')) {
		apcu_clear_cache();
	}

	// The settings are remembered for the whole PHP process too: Config::init()
	// keeps what config/settings.php gave it, settings.json included, until
	// SettingsSaver drops it. So a test that saved a setting left it in every
	// test after it in the same process, even once the data folder (and the
	// file) was wiped: no save, no drop. Parallel runs mostly hid this; CI's
	// one process did not, and the shop starter's saved store settings turned
	// up in the settings form's golden snapshot hundreds of files later.
	Config::reset();

	// Collection databases are open connections held by the previous app's
	// registry. A test that wipes or copies the data folder while one is open
	// leaves a WAL file behind, or reads a database that is no longer there.
	CollectionDatabases::resetAll();

	// Session state leaks the same way: after a request the middleware
	// write-closes the session, so session_status() is NONE and the
	// "session_destroy() if active" idiom in test files never fires — the
	// session FILE survives, and because the process keeps the same session id,
	// the next request's session_start() resumes it and resurrects auth keys
	// written by an earlier test file (e.g. the OAuth feature tests logging in
	// as admin) into the next file's "unauthenticated" requests. Destroy any
	// active session, clear the superglobal, and reset the session id so a
	// stale file can never be resumed.
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$_SESSION = [];
	session_id('');

	$app = require __DIR__ . '/../config/bootstrap.php';

	// No test reaches the network. The container binds HttpClientInterface to
	// Guzzle; swap in the offline fake before anything resolves it. A test that
	// wants a canned response overrides this on its own container.
	$container = $app->getContainer();
	if ($container instanceof Container) {
		$container->set(HttpClientInterface::class, new OfflineHttpClient());

		// Setup code that calls services directly (seeding users, objects)
		// acts as the operator, like the CLI. An HTTP request made through the
		// app resets the actor at its start, so requests are enforced as
		// whoever they authenticate as.
		$container->get(ActorContext::class)->set(Actor::system());
	}

	return $app;
}

/**
 * An actor context already holding the system actor: what a service built by
 * hand in a unit test runs as, like the CLI.
 */
function systemActors(): ActorContext
{
	$actors = new ActorContext();
	$actors->set(Actor::system());

	return $actors;
}

/**
 * A write gate that lets everything through, for unit tests of the storage
 * services that are not about access. The system actor never reaches the
 * guard's collaborators, so a bare guard is enough.
 */
function systemWriteGate(?ActorContext $actors = null): ObjectWriteGate
{
	return new ObjectWriteGate($actors ?? systemActors(), new EventDispatcher(new NullLogger()), (new ReflectionClass(AccessGuard::class))->newInstanceWithoutConstructor(), (new ReflectionClass(AccessDenials::class))->newInstanceWithoutConstructor(), idleEmailChangeHold(), noEngagementCollections());
}

/**
 * The reach of API keys on a site with no collection of users, for a
 * hand-built checker or authenticator in a test that is not about them:
 * every key reaches every collection its paths cover.
 */
function openApiKeyReach(): ApiKeyReach
{
	return new readonly class () extends ApiKeyReach {
		public function __construct()
		{
		}

		#[Override]
		public function reaches(ApiKeyData $apiKey, string $collection): bool
		{
			return true;
		}
	};
}

/**
 * The engagement collections of a site that has none, for a hand-built write
 * gate in a test that is not about reviews or comments: no collection holds
 * either, so the gate's rule for them stands aside.
 */
function noEngagementCollections(): EngagementCollections
{
	$none = new class () extends CollectionFetcher {
		public function __construct()
		{
		}

		#[Override]
		public function fetchCollection(string $collectionId): ?CollectionData
		{
			return null;
		}
	};

	return new EngagementCollections(
		(new ReflectionClass(SchemaFetcher::class))->newInstanceWithoutConstructor(),
		$none,
		(new ReflectionClass(CollectionLister::class))->newInstanceWithoutConstructor(),
	);
}

/**
 * The email change hold for a hand-built write gate in a test that is not
 * about email changes. It has no collaborators: it stands aside for every
 * write but a signed-in user's save of their own user record, which such a
 * test does not make.
 */
function idleEmailChangeHold(): EmailChangeHold
{
	return (new ReflectionClass(EmailChangeHold::class))->newInstanceWithoutConstructor();
}

/**
 * A real AccessGuard for MCP tests. `$owned` maps a collection to its owner
 * property; every other collection is unowned. Auth is on.
 *
 * @param array<string,string> $owned
 */
function mcpGuard(TestCase $test, array $owned = []): AccessGuard
{
	// Closure::call() binds to the test so its protected createStub() is reachable.
	return (function () use ($owned): AccessGuard {
		$owners = $this->createStub(OwnerPropertyResolver::class);
		$owners->method('resolve')->willReturnCallback(static fn (string $collection): string => $owned[$collection] ?? '');
		$owners->method('isOutsider')->willReturn(false);

		$config       = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->auth = ['enable' => true, 'collection' => 'auth'];

		return new AccessGuard($this->createStub(SchemaFetcher::class), $this->createStub(ObjectFetcher::class), $owners, $config, $this->createStub(LoggerFactory::class));
	})->call($test);
}

/**
 * An actor context holding a member of the `auth` collection with the given
 * group grants, as McpRequestAuthorizer sets one for an OAuth caller.
 */
function memberActors(UserAuthority $authority, string $userId = 'member-1'): ActorContext
{
	$actors = new ActorContext();
	$actors->set(new Actor(ActorKind::Member, $userId, 'auth', $authority, []));

	return $actors;
}

/**
 * The `guard` and `actors` form services for an owner-check test: a real
 * guard over the given owner resolver and object fetcher, and the actor a
 * session for `$userId` would resolve to ('' = anonymous).
 *
 * @return array{guard: AccessGuard, actors: ActorContext}
 */
function formOwnerServices(string $userId, bool $superAdmin, string $authCollection, OwnerPropertyResolver $owners, ObjectFetcher $objects, Config $config, LoggerFactory $loggerFactory): array
{
	$actors = new ActorContext();
	if ($userId !== '') {
		$actors->set(new Actor($superAdmin ? ActorKind::Admin : ActorKind::Member, $userId, $authCollection !== '' ? $authCollection : (string)($config->auth['collection'] ?? '')));
	}

	// The owner check never reads a schema.
	$schemas = (new ReflectionClass(SchemaFetcher::class))->newInstanceWithoutConstructor();

	return [
		'guard'  => new AccessGuard($schemas, $objects, $owners, $config, $loggerFactory),
		'actors' => $actors,
	];
}

/**
 * One RSA key pair per worker process for the OAuth suites.
 *
 * Nine helpers used to call openssl_pkey_new() in every test — ~90 key
 * generations per run at 50–200ms each, all to sign tokens whose only
 * requirement is that the public half verifies the private half. The pair is
 * generated once and handed out to every test in the process; the helpers
 * still write it to a fresh temp dir and point $config->oauth at that.
 *
 * @return array{privateKey: string, publicKey: string}
 */
function testOAuthKeyPair(): array
{
	static $pair = null;

	if ($pair === null) {
		$resource = openssl_pkey_new([
			'private_key_bits' => 2048,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		]);
		assert($resource !== false);

		openssl_pkey_export($resource, $privatePem);
		$details = openssl_pkey_get_details($resource);
		assert($details !== false);

		$pair = ['privateKey' => (string)$privatePem, 'publicKey' => (string)$details['key']];
	}

	return $pair;
}

/**
 * A FormServices for unit tests: every collaborator a bare instance built
 * without its constructor, so a form can be constructed and its option and
 * routing logic exercised without touching disk. Pass the mocks a test
 * actually needs as `$overrides`, keyed by constructor parameter name.
 *
 * @param array<string,mixed> $overrides
 */
function formServices(array $overrides = []): FormServices
{
	$bare = static fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor();

	$args = [
		'objectFetcher'            => $bare(ObjectFetcher::class),
		'collectionFetcher'        => $bare(CollectionFetcher::class),
		'collectionLister'         => $bare(CollectionLister::class),
		'collectionReader'         => $bare(IndexReader::class),
		'indexFilter'              => $bare(IndexFilter::class),
		'schemaFetcher'            => $bare(SchemaFetcher::class),
		'schemaLister'             => $bare(SchemaLister::class),
		'accessGroupLister'        => $bare(AccessGroupLister::class),
		'collectionEditionService' => $bare(CollectionEditionService::class),
		'editionFeatures'          => $bare(EditionFeatureService::class),
		'dataViewFilter'           => $bare(DataViewFilter::class),
		'csrfManager'              => $bare(CSRFTokenManager::class),
		'config'                   => $bare(Config::class),
		'metaResolver'             => $bare(PropertyMetaResolver::class),
	];

	return new FormServices(...array_merge($args, $overrides));
}

function testDataDir(): string
{
	return __DIR__ . '/test-data/';
}

function testData(string $file): string
{
	return __DIR__ . '/test-data/' . $file;
}

function cmsDataDir(): string
{
	return tcmsTestDataDir() . '/';
}

function templatePath(string $id, ?string $folder = null): string
{
	$basePath = cmsDataDir() . 'builder/';
	if ($folder !== null && $folder !== '') {
		$basePath .= $folder . '/';
	}

	return $basePath . $id . '.twig';
}

function designerMetaPath(string $id, ?string $folder = null): string
{
	$basePath = cmsDataDir() . 'builder/';
	if ($folder !== null && $folder !== '') {
		$basePath .= $folder . '/';
	}

	return $basePath . $id . '.designer.json';
}

function collectionPath(string $collection): string
{
	return cmsDataDir() . "$collection/";
}

function metaPath(string $collection): string
{
	return cmsDataDir() . "$collection/.meta.json";
}

function schemaPath(string $id): string
{
	return cmsDataDir() . ".schemas/$id.json";
}

/**
 * Install the custom schemas the MCP fixture collections use
 * (tests/fixtures/mcp/schemas/). The fixtures used to ship a hand-written
 * .index.json holding properties their schema did not have; a collection's
 * table is built from its object files through its schema, so the schema has
 * to be real.
 */
function installMcpFixtureSchemas(): void
{
	if (!is_dir(cmsDataDir() . '.schemas')) {
		mkdir(cmsDataDir() . '.schemas', 0755, true);
	}
	foreach (glob(__DIR__ . '/fixtures/mcp/schemas/*.json') ?: [] as $file) {
		copy($file, cmsDataDir() . '.schemas/' . basename($file));
	}
}

function reservedSchemaPath(): string
{
	return __DIR__ . '/../resources/schemas/';
}

function reservedTemplatePath(): string
{
	return __DIR__ . '/../resources/templates/';
}

function jumpstartResourcePath(string $file = ''): string
{
	return __DIR__ . '/../resources/jumpstart/' . $file;
}

function indexPath(string $collection): string
{
	return cmsDataDir() . "$collection/" . CollectionDatabases::FILE;
}

/**
 * A collection's rows as its table holds them right now, ordered by id, read
 * on a connection of its own so no cache and no open connection of the app
 * can answer instead. Values are as SQLite stores them: text as text, a
 * boolean as 0 or 1, a list or an image as its JSON text. Empty when the
 * collection has no database.
 *
 * @return list<array<string,mixed>>
 */
function indexRowsOnDisk(string $collection): array
{
	if (!is_file(indexPath($collection))) {
		return [];
	}

	$pdo  = new PDO('sqlite:' . indexPath($collection));
	$rows = $pdo->query('SELECT * FROM objects ORDER BY "id"')->fetchAll(PDO::FETCH_ASSOC);
	$pdo  = null;

	return array_values($rows);
}

/** @return list<string> the ids in a collection's table, ordered */
function indexIdsOnDiskOf(string $collection): array
{
	return array_map(static fn (array $row): string => (string)$row['id'], indexRowsOnDisk($collection));
}

/**
 * Make a collection's database read-only for $during, so a row write fails. SQLite creates its -wal and -shm files
 * with the database's own permissions, so they are removed on the way out.
 */
function withReadOnlyIndex(string $collection, Closure $during): void
{
	CollectionDatabases::resetAll();
	array_map(unlink(...), glob(indexPath($collection) . '-*') ?: []);
	chmod(indexPath($collection), 0444);

	try {
		$during();
	} finally {
		CollectionDatabases::resetAll();
		// A collection of files replaces a table it could not write, so the
		// file may be gone by now.
		if (is_file(indexPath($collection))) {
			chmod(indexPath($collection), 0644);
		}
		array_map(unlink(...), glob(indexPath($collection) . '-*') ?: []);
	}
}

function objectPath(string $collection, string $id): string
{
	return cmsDataDir() . "$collection/$id.json";
}

function objectFilesPath(string $collection, string $id): string
{
	return cmsDataDir() . "$collection/$id";
}

function recursiveDelete(string $dir, array $preserve = [], bool $forceComplete = false)
{
	$isRootDataDir = rtrim($dir, '/') === rtrim(cmsDataDir(), '/');

	// A link is removed, never followed: a link to a folder outside the
	// sandbox would otherwise have that folder emptied. A broken link fails
	// file_exists(), so it is caught here or not at all.
	if (is_link($dir)) {
		return unlink($dir);
	}

	// Wipe pass — only if the directory actually exists. A non-existent root
	// data dir on a fresh clone (CI, new checkout) still needs the fixture
	// restore below, so we don't short-circuit here.
	if (file_exists($dir)) {
		if (!is_dir($dir)) {
			return unlink($dir);
		}

		foreach (scandir($dir) as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}

			// Skip explicitly-preserved entries (caller-supplied opt-in only).
			if (in_array($item, $preserve, true)) {
				continue;
			}

			if (!recursiveDelete($dir . DIRECTORY_SEPARATOR . $item, [], $forceComplete)) {
				return false;
			}
		}

		// Don't remove the root tcms-data dir itself — only its contents.
		if (!$isRootDataDir) {
			return rmdir($dir);
		}
	}

	// Restore checked-in fixtures (auth users, .system/access-groups.json,
	// etc.) so tests start from a known state every time. Fixtures live at
	// /tests/tcms-data-fixtures/ as the source of truth; the whole
	// /tests/tcms-data/ tree is gitignored. Runs even when the root dir
	// didn't exist beforehand — recursiveCopy() creates it.
	// $forceComplete suppresses the restore — used when a test genuinely
	// needs a pre-fixture state (e.g. setup-wizard tests).
	if ($isRootDataDir && !$forceComplete) {
		restoreFixtures();
	}

	return true;
}

/**
 * Whether $dir's filesystem reflects an explicit chmod(0600) back through
 * fileperms(). Some CI filesystems carry a default POSIX ACL, so the group
 * bits in st_mode show the ACL mask (0644) even after chmod(0600) — meaning a
 * 0600 assertion is unverifiable there, not that the code failed to chmod.
 * Permission tests probe the directory they actually write to and skip the
 * octal assertion when it returns false, so they still catch a real
 * regression (chmod works in the dir, but the code didn't apply it).
 */
function chmodReflectsPrivateMode(string $dir): bool
{
	$probe = $dir . '/.tcms-chmod-probe-' . uniqid();
	if (@file_put_contents($probe, 'x') === false) {
		return false;
	}

	@chmod($probe, 0600);
	clearstatcache(true, $probe);
	$reflects = substr(sprintf('%o', fileperms($probe)), -4) === '0600';
	@unlink($probe);

	return $reflects;
}

/**
 * Copy every file under /tests/tcms-data-fixtures/ into the live test data
 * dir. Called by recursiveDelete() at root-dir cleanup so every test run
 * starts with the canonical fixtures (auth users, access-groups.json, etc.)
 * in place. Idempotent — safe to call standalone if you need to restore
 * fixtures without first wiping the dir.
 */
/**
 * Sign in as a fixture user with authentication switched ON.
 *
 * The suite runs with `auth.enable = false` (config/local.test.php) so ~9,900
 * tests don't each need a session. The side effect is that EVERY access
 * middleware returns early — BaseAccessMiddleware::process() bails on
 * `!authEnabled()` before it ever reaches checkPermission(). A feature test
 * that means to assert authorization therefore asserts nothing unless it turns
 * auth on first, which is how the self-profile carve-out stayed broken from
 * 3.1.0 to 3.5.2 with a green suite the whole way.
 *
 * Safe to mutate: Config::init() returns a fresh object, the container caches
 * one per container, and each test builds its own app via
 * setUpApp(bootstrap()) — so this cannot leak into another test.
 *
 * `$authCollection` defaults to '' on purpose. That is what a real sign-in at
 * the plain `/admin/login` route stores (it has no `{collection}` segment), so
 * it is the realistic case, not an edge one.
 */
/**
 * Assemble a RenderTwigAdapter from the collaborators the OLD monolithic
 * constructor took, so the unit tests that mock those collaborators keep
 * their shape after the adapter was split into per-concern renderers
 * (LoadMore / Image / Gallery / CloneDialog). Same positional order and
 * parameter names as that constructor had, so call sites only swap `new`.
 */
function buildRenderTwigAdapter(
	HtmxRenderer $htmxRenderer,
	Config $config,
	DataTwigAdapter $data,
	MediaTwigAdapter $media,
	CollectionFetcher $collectionFetcher,
	CollectionLister $collectionLister,
	SchemaFetcher $schemaFetcher,
	GridRenderer $grid,
	LoggerFactory $loggerFactory,
	?DepotBrowserRenderer $depotBrowserRenderer = null,
	?IndexQueryService $indexQueryService = null,
	?Closure $dataViewQueryServiceFactory = null,
	?Closure $twigEngineFactory = null,
): RenderTwigAdapter {
	return new RenderTwigAdapter(
		$data,
		$media,
		$grid,
		new LoadMoreRenderer($htmxRenderer, $config, $indexQueryService, $dataViewQueryServiceFactory, $twigEngineFactory),
		new ImageRenderer($media, $data),
		new GalleryRenderer($media, $data, $config, $loggerFactory),
		new CloneDialogRenderer($config, $collectionFetcher, $schemaFetcher, $collectionLister),
		$depotBrowserRenderer ?? new DepotBrowserRenderer(),
	);
}

/**
 * Assemble an AdminTwigAdapter from the collaborators the OLD monolithic
 * constructor took, so unit tests that mock those collaborators keep their
 * shape after the adapter was split into DashboardRenderer /
 * JobQueueRenderer / BuilderTemplateRenderer. Same positional order and
 * parameter names as that constructor had, so call sites only swap `new`.
 */
function buildAdminTwigAdapter(
	Config $config,
	AuthTwigAdapter $auth,
	CollectionLister $collectionLister,
	SchemaLister $schemaLister,
	TemplateLister $templateLister,
	JobManager $jobManager,
	DevModeManager $devModeManager,
	CollectionEditionService $collectionEditionService,
	CacheReporter $cacheReporter,
	LicenseStatus $licenseStatus,
	IndexReader $indexReader,
	ServerChecker $checker,
	LogAnalyzer $logAnalyzer,
	ImageCacheService $imageCacheService,
	CacheSizingAdvisor $cacheSizingAdvisor,
	UpdateChecker $updateChecker,
	BuilderConfigService $builderConfig,
	CollectionFetcher $collectionFetcher,
	BuilderTemplatePaths $paths,
	JobQueueHealth $jobQueueHealth,
	TranslationService $translator,
	EditionFeatureService $editionFeatures,
	AutomationLoader $automationLoader,
	AutomationRunReader $automationRunReader,
	ExtensionStateRepository $extensionStateRepository,
	CronTokenProvider $cronTokens,
	?AdminNavRegistry $nav = null,
	?ActivityRepository $activity = null,
	?UnlicensedExtensions $unlicensed = null,
): AdminTwigAdapter {
	return new AdminTwigAdapter(
		$config,
		$devModeManager,
		$collectionEditionService,
		$cacheReporter,
		$licenseStatus,
		$checker,
		$logAnalyzer,
		$imageCacheService,
		$cacheSizingAdvisor,
		$translator,
		$editionFeatures,
		new DashboardRenderer($config, $auth, $collectionLister, $schemaLister, $templateLister, $jobManager, $cacheReporter, $licenseStatus, $indexReader, $updateChecker, $jobQueueHealth, $editionFeatures, $automationLoader, $automationRunReader, $extensionStateRepository, $activity ?? new ActivityRepository($config), (new ReflectionClass(SecurityReportStore::class))->newInstanceWithoutConstructor(), (new ReflectionClass(SecurityAuditor::class))->newInstanceWithoutConstructor(), (new ReflectionClass(TwigCompatAlert::class))->newInstanceWithoutConstructor(), $unlicensed ?? (new ReflectionClass(UnlicensedExtensions::class))->newInstanceWithoutConstructor(), (new ReflectionClass(AutomationRunnerHealth::class))->newInstanceWithoutConstructor()),
		new JobQueueRenderer($config, $jobManager, $cronTokens),
		new BuilderTemplateRenderer($templateLister, $paths, $builderConfig, $indexReader, $collectionFetcher),
		// The adapter tests never render the rail, so a bare ExtensionManager
		// (no constructor run) is enough to satisfy the registry's dependency.
		$nav ?? new AdminNavRegistry($auth, new EditionTwigAdapter($editionFeatures), $translator, $config, (new ReflectionClass(ExtensionManager::class))->newInstanceWithoutConstructor(), $collectionLister, (new ReflectionClass(CollectionEditionService::class))->newInstanceWithoutConstructor(), closedCommerceNav()),
		// The owned-collection table is covered end to end in OwnedCollectionTest.
		(new ReflectionClass(CollectionTableAccess::class))->newInstanceWithoutConstructor(),
	);
}

/**
 * Assemble a BuilderTwigAdapter from the collaborators the OLD constructor
 * took (navigation and assets are now their own services).
 */
function buildBuilderTwigAdapter(
	BuilderConfigService $builderConfig,
	IndexReader $indexReader,
	BuilderOrderService $orderService,
	Config $config,
	PageRouter $router,
): BuilderTwigAdapter {
	return new BuilderTwigAdapter(
		$builderConfig,
		$indexReader,
		$config,
		new BuilderNavigation($builderConfig, $indexReader, $orderService),
		new BuilderAssetRenderer($config),
		$router,
		new PagePreview(),
	);
}

/**
 * The field types extensions have registered, to put back with
 * restoreExtensionFieldTypes() after a test that boots an extension with
 * field types of its own.
 *
 * TotalForm keeps them in process-wide statics that are only ever merged
 * into. Under the parallel suite a worker runs several files in one process,
 * so a type left behind shows up in whatever file runs next: the field-type
 * menus in FormGoldenTest's snapshots grow an "Extension Fields" group and
 * fail, but only on the runs where the two files share a worker.
 *
 * @return array{types: mixed, defaults: mixed}
 */
function snapshotExtensionFieldTypes(): array
{
	return [
		'types'    => (new ReflectionProperty(TotalForm::class, 'extensionFieldTypes'))->getValue(),
		'defaults' => (new ReflectionProperty(TotalForm::class, 'extensionFieldDefaultTypes'))->getValue(),
	];
}

/** @param array{types: mixed, defaults: mixed} $snapshot from snapshotExtensionFieldTypes() */
function restoreExtensionFieldTypes(array $snapshot): void
{
	(new ReflectionProperty(TotalForm::class, 'extensionFieldTypes'))->setValue(null, $snapshot['types']);
	(new ReflectionProperty(TotalForm::class, 'extensionFieldDefaultTypes'))->setValue(null, $snapshot['defaults']);
}

/**
 * Build a `SeoContext` for MetaBuilder / JSON-LD tests without going through
 * the factory. Every field has a sensible blog-shaped default; pass only the
 * keys the case under test actually varies.
 *
 * @param array<string,mixed> $overrides
 */
function seoCtx(array $overrides = []): SeoContext
{
	$defaults = [
		'kind'           => 'object',
		'object'         => ['id' => 'hello', 'title' => 'Hello <World>', 'summary' => '<p>A summary &amp; more</p>', 'image' => ['name' => 'hero.jpg', 'size' => 10]],
		'collectionId'   => 'blog',
		'collectionMeta' => null,
		'seoBlock'       => ['type' => 'article', 'title' => '', 'socialTitle' => '', 'description' => '${summary}', 'socialDescription' => '', 'image' => 'image'],
		'fields'         => SeoFields::fromArray([]),
		'settings'       => SeoSettings::fromArray(['siteName' => 'Bistro', 'defaultDescription' => 'Site default', 'defaultImage' => 'https://cdn/x.jpg', 'twitterHandle' => 'bistro'], 'example.com'),
		'siteName'       => 'Bistro',
		'url'            => 'https://example.com/blog/hello',
		'imageUrls'      => ['image' => 'https://example.com/imageworks/blog/hello/image.jpg', 'seo.image' => ''],
		'imageAlts'      => ['image' => 'Hero alt', 'seo.image' => ''],
	];
	$d = array_merge($defaults, $overrides);

	// A case that varies the collection block spells out only the keys it cares
	// about; the rest come from the default, so adding a key to the block does
	// not mean editing every literal in the SEO tests.
	$block = array_merge($defaults['seoBlock'], is_array($d['seoBlock']) ? $d['seoBlock'] : []);

	return new SeoContext($d['kind'], $d['object'], $d['collectionId'], $d['collectionMeta'], $block, $d['fields'], $d['settings'], $d['siteName'], $d['url'], $d['imageUrls'], $d['imageAlts']);
}

function signInAs(App $app, string $userId, string $authCollection = ''): void
{
	/** @var Config $config */
	$config         = $app->getContainer()->get(Config::class);
	$auth           = $config->auth;
	$auth['enable'] = true;
	$config->auth   = $auth;

	/** @var PhpSession $session */
	$session = $app->getContainer()->get(PhpSession::class);
	if (!$session->isStarted()) {
		$session->start();
	}
	$session->set(SessionKeys::AUTH_USER, $userId);
	$session->set(SessionKeys::AUTH_COLLECTION, $authCollection);

	// A session-authenticated API write must also carry the CSRF token — the
	// browser sends it from TotalForm / the admin meta tag. Mint one into the
	// same session and register it as a default header so the test exercises
	// the authorization layer rather than stopping at CSRF.
	/** @var CSRFTokenManager $csrf */
	$csrf = $app->getContainer()->get(CSRFTokenManager::class);
	TotalCMS\Slim\Pest\withHeader('X-CSRF-Token', $csrf->getToken());
}

/**
 * Stand in for a valid OAuth token of $userId: the resource server accepts
 * the bearer header and stamps the attributes OAuthBearerMiddleware passes
 * on. Minting a real token takes the whole authorization-code flow; this is
 * for a test of what a route does once a token has been accepted. Call it
 * before the test's first request: the bearer check is built on that one.
 *
 * @param list<string> $scopes
 *
 * @return array<string,string> the headers a request sends to be that token
 */
function acceptOAuthToken(App $app, string $userId, array $scopes = ['cms:admin']): array
{
	$resource = test()->createStub(ResourceServer::class);
	$resource->method('validateAuthenticatedRequest')->willReturnCallback(
		static fn (ServerRequestInterface $request): ServerRequestInterface => $request
			->withAttribute('oauth_access_token_id', 'probe-jti')
			->withAttribute('oauth_client_id', 'probe-client')
			->withAttribute('oauth_user_id', $userId)
			->withAttribute('oauth_scopes', $scopes),
	);
	$factory = test()->createStub(OAuthServerFactory::class);
	$factory->method('buildResourceServer')->willReturn($resource);
	$app->getContainer()->set(OAuthServerFactory::class, $factory);

	// The bearer check refuses a token whose client no longer exists, so the
	// probe's client has to be registered for the request to reach the route.
	$app->getContainer()->get(OAuthClientRepository::class)->save(new OAuthClientData(
		id: 'probe-client',
		name: 'Probe',
		secretHash: 'hash',
		redirectUris: ['https://probe.test/cb'],
		scopes: $scopes,
		isDynamic: false,
		isConfidential: true,
		createdAt: gmdate('c'),
		createdBy: 'test',
	));

	return ['Authorization' => 'Bearer probe-token'];
}

/**
 * One modern-era (2026-07-28) MCP request: no handshake, no session id, the
 * client identified in params._meta and the subject repeated in the Mcp-*
 * headers (SEP-2243). Shared by the session-caller and baseline tests.
 *
 * @param array<string,mixed>  $params
 * @param array<string,string> $headers extra headers, e.g. Origin, X-API-Key
 */
function mcpStatelessCall(App $app, string $method, array $params = [], array $headers = [], string $ip = '203.0.113.77'): ResponseInterface
{
	// Tool arguments are a JSON object, which an empty PHP array is not: it
	// encodes as `[]`, which mcp/sdk 0.10 refuses with -32602. Clients send `{}`.
	if (($params['arguments'] ?? null) === []) {
		$params['arguments'] = new stdClass();
	}

	$params['_meta'] = [
		RequestMeta::PROTOCOL_VERSION    => '2026-07-28',
		RequestMeta::CLIENT_CAPABILITIES => new stdClass(),
		RequestMeta::CLIENT_INFO         => ['name' => 'pest-stateless', 'version' => '0.1'],
	];

	$request = (new Psr17Factory())
		->createServerRequest('POST', '/mcp')
		->withHeader('Content-Type', 'application/json')
		->withHeader('Accept', 'application/json, text/event-stream')
		->withHeader(McpHeader::METHOD, $method)
		->withHeader(McpHeader::PROTOCOL_VERSION, '2026-07-28')
		// A dedicated client IP so the per-IP rate limiter never shares a
		// bucket with another test in the same run.
		->withHeader('X-Forwarded-For', $ip);

	$name = McpHeader::nameFor($method, $params);
	if ($name !== null) {
		$request = $request->withHeader(McpHeader::NAME, $name);
	}

	foreach ($headers as $header => $value) {
		$request = $request->withHeader($header, $value);
	}

	$request->getBody()->write((string)json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]));
	$request->getBody()->rewind();

	return $app->handle($request);
}

function restoreFixtures(): void
{
	$src = __DIR__ . '/tcms-data-fixtures';
	if (!is_dir($src)) {
		return;
	}
	recursiveCopy($src, rtrim(cmsDataDir(), '/'));
}

/**
 * Remove the settings files a test wrote into the data folder.
 *
 * The app reads `.system/settings.json` (and a site's overlay beside it) at
 * boot, so one left behind sets the default locale, the site name and the rest
 * for every later test file in the same worker that does not wipe the data
 * folder itself. Which file that is depends on how the run was split, so the
 * failure moves around: call this in `afterEach` of any test that writes one.
 */
function removeSettingsFiles(): void
{
	foreach (glob(cmsDataDir() . '.system/settings*.json*') ?: [] as $file) {
		unlink($file);
	}
}

/**
 * Build a real, dev-environment ExtensionGuard for use in tests.
 *
 * Env is 'dev' so auto-quarantine never fires (quarantine is destructive and
 * prod-only). Collaborators are real (not PHPUnit mocks) so this helper works
 * from BOTH Pest closures AND class-based PHPUnit TestCases — test() resolves
 * differently in the two contexts, and createMock() outside a TestCase trips
 * Pest into treating the call as a test description.
 *
 * On the guard's success path it touches nothing; in dev a throw only logs
 * (NullLogger) and bumps the in-memory counter. This lets ExtensionManager
 * tests pass a genuine guard with a single inserted constructor argument.
 */
function testExtensionGuard(): ExtensionGuard
{
	$config      = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->env = 'dev';
	$env         = new EnvironmentResolver($config, false);

	// In-memory CacheManager subclass — overrides the two methods the guard's
	// failure counter uses and skips the heavy 11-dependency parent constructor.
	$cache = new class extends CacheManager {
		/** @var array<string,mixed> */
		private array $store = [];

		public function __construct()
		{
			// Intentionally bypass parent — the guard never touches the cache
			// services, only getData()/storeData().
		}

		public function getData(string $key): mixed
		{
			return $this->store[$key] ?? null;
		}

		public function getOperationalData(string $key): mixed
		{
			return $this->store[$key] ?? null;
		}

		public function storeData(string $key, mixed $data, int $ttl = self::DEFAULT_TTL): bool
		{
			$this->store[$key] = $data;

			return true;
		}
	};

	// Real state repo over a shared temp dir (no PHPUnit mock needed).
	// A single directory is created once and reused across all calls; a
	// shutdown function removes it when the test process exits so it does
	// not accumulate in the system temp directory.
	static $tmpRoot = null;
	if ($tmpRoot === null) {
		$tmpRoot = sys_get_temp_dir() . '/tcms-test-guard-' . bin2hex(random_bytes(6));
		is_dir($tmpRoot) || mkdir($tmpRoot, 0777, true);
		register_shutdown_function(function () use ($tmpRoot): void {
			if (is_dir($tmpRoot)) {
				recursiveDelete($tmpRoot, forceComplete: true);
			}
		});
	}
	$flysystem = new Filesystem(new LocalFilesystemAdapter($tmpRoot));
	$storage   = new StorageFilesystemAdapter($flysystem);
	$repo      = new ExtensionStateRepository($storage);

	return new ExtensionGuard(
		$env,
		$cache,
		$repo,
		new NullLogger(),
		testExtensionProfiler(),
	);
}

/**
 * Build a real, dev-environment ExtensionProfiler for use in tests.
 *
 * Env is 'dev' so shouldSurfaceErrors() is true and the profiler always
 * profiles (no sampling), giving deterministic timing in tests. Collaborators
 * are real (not PHPUnit mocks) so this works from both Pest closures and
 * class-based TestCases — mirroring testExtensionGuard().
 */
function testExtensionProfiler(): ExtensionProfiler
{
	$config      = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->env = 'dev';
	$env         = new EnvironmentResolver($config, false);

	$cache = new class extends CacheManager {
		/** @var array<string,mixed> */
		private array $store = [];

		public function __construct()
		{
			// Intentionally bypass parent — the profiler only uses getData()/storeData().
		}

		public function getData(string $key): mixed
		{
			return $this->store[$key] ?? null;
		}

		public function getOperationalData(string $key): mixed
		{
			return $this->store[$key] ?? null;
		}

		public function storeData(string $key, mixed $data, int $ttl = self::DEFAULT_TTL): bool
		{
			$this->store[$key] = $data;

			return true;
		}
	};

	return new ExtensionProfiler(
		$env,
		$cache,
		1,
		new NullLogger(),
	);
}

/**
 * Copy a directory tree from $src to $dst, creating dirs as needed and
 * overwriting existing files. Helper for restoreFixtures().
 */
function recursiveCopy(string $src, string $dst): void
{
	if (!is_dir($dst)) {
		mkdir($dst, 0777, true);
	}
	foreach (scandir($src) as $item) {
		if ($item === '.' || $item === '..') {
			continue;
		}
		$srcPath = $src . DIRECTORY_SEPARATOR . $item;
		$dstPath = $dst . DIRECTORY_SEPARATOR . $item;
		if (is_dir($srcPath)) {
			recursiveCopy($srcPath, $dstPath);
		} else {
			copy($srcPath, $dstPath);
		}
	}
}

/**
 * An in-memory CacheManager: storeData/getOperationalData/getData/clearData
 * against a public `$store` array, so a test can see what was kept.
 */
function testMemoryCache(): CacheManager
{
	return new class extends CacheManager {
		/** @var array<string,mixed> */
		public array $store = [];

		public function __construct()
		{
		}

		public function getData(string $key): mixed
		{
			return $this->store[$key] ?? null;
		}

		public function getOperationalData(string $key): mixed
		{
			return $this->store[$key] ?? null;
		}

		public function storeData(string $key, mixed $data, int $ttl = self::DEFAULT_TTL): bool
		{
			$this->store[$key] = $data;

			return true;
		}

		public function clearData(string $key): bool
		{
			unset($this->store[$key]);

			return true;
		}
	};
}

/** A LoggerFactory whose every channel is a NullLogger. */
function testNullLoggerFactory(): LoggerFactory
{
	return new class extends LoggerFactory {
		public function __construct()
		{
		}

		public function channelLogger(LogChannel $channel, ?Level $level = null): LoggerInterface
		{
			return new NullLogger();
		}
	};
}

/**
 * A real AuthThrottle (it is final) over an in-memory cache. `$auth` sets the
 * auth config it reads (maxAttempts, deniedTimeout, mailRatePerIp, …).
 *
 * @param array<string,mixed> $auth
 */
function testAuthThrottle(array $auth = [], ?CacheManager $cache = null): AuthThrottle
{
	$config       = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->auth = $auth;

	$cache ??= testMemoryCache();

	return new AuthThrottle($cache, new RateLimiter($cache), testClientIpResolver(), $config, testNullLoggerFactory());
}

/**
 * A ClientIpResolver for tests, with the proxy-header trust mode of your choice.
 *
 * 'auto' (the shipped default) honours CF-Connecting-IP / X-Forwarded-For only
 * when the request arrives from a private or loopback address, so a test that
 * wants those headers honoured must either present a private REMOTE_ADDR or ask
 * for 'always'.
 */
function testClientIpResolver(
	string $trustProxyHeaders = ClientIpResolver::TRUST_AUTO,
): ClientIpResolver {
	$config                    = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->trustProxyHeaders = $trustProxyHeaders;

	return new ClientIpResolver($config);
}

/**
 * A container PHP-DI really compiled, on the parent class production uses.
 * Tests otherwise run on the uncompiled container, which takes a definition
 * at runtime; a compiled one refuses it, and that difference is what
 * LazyCompiledContainer is for.
 *
 * @param array<string,mixed> $definitions
 */
function compiledTestContainer(array $definitions = []): LazyCompiledContainer
{
	$dir = tcmsTestTempDir('compiled-container');
	mkdir($dir, 0o755, true);
	$class = 'CompiledTestContainer_' . bin2hex(random_bytes(6));

	$builder = new ContainerBuilder();
	$builder->addDefinitions($definitions);
	$container = $builder->enableCompilation($dir, $class, LazyCompiledContainer::class)->build();

	// The class is loaded; its file is not needed again.
	unlink($dir . '/' . $class . '.php');
	rmdir($dir);

	assert($container instanceof LazyCompiledContainer);

	return $container;
}

/**
 * A private data dir for one test, safe to use under --parallel.
 *
 * Test files used to build these as `sys_get_temp_dir() . '/prefix-' . uniqid()`.
 * uniqid() is derived from the clock (seconds + microseconds) with no
 * per-process entropy, so two workers entering setUp() in the same microsecond
 * get the SAME directory. Measured across 8 concurrent processes, 16000
 * uniqid() calls produced 3928 distinct values. When it collided, one file's
 * setUp()/tearDown() deleted state another was mid-test on.
 *
 * The worker token makes the path unique across processes and random_bytes()
 * makes it unique within one, so neither half depends on the clock. The
 * directory is removed at shutdown if the test left it empty.
 */
function tcmsTestTempDir(string $prefix): string
{
	try {
		$suffix = bin2hex(random_bytes(8));
	} catch (RandomException) {
		$suffix = bin2hex((string)getmypid()) . bin2hex((string)mt_rand());
	}

	$token = tcmsTestWorkerToken();
	$token = $token === '' ? 'solo' : $token;

	$dir = sys_get_temp_dir() . '/' . $prefix . '-' . $token . '-' . getmypid() . '-' . $suffix;

	// Nothing used to remove these: this machine had 7280 leftovers from past
	// runs. Clean up our own at shutdown, matched by the prefix we wrote.
	static $dirs = [];
	if ($dirs === []) {
		register_shutdown_function(static function () use (&$dirs): void {
			foreach ($dirs as $created) {
				// is_dir() first: scandir() on a missing folder warns even under @,
				// and at shutdown PHPUnit's error handler turns that into a second
				// fatal ("Cannot find TestCase object on call stack") that buries
				// the real one.
				if (!is_dir($created . '/.system')) {
					@rmdir($created);
					continue;
				}
				foreach ((array)scandir($created . '/.system') as $entry) {
					if ($entry !== '.' && $entry !== '..') {
						@unlink($created . '/.system/' . $entry);
					}
				}
				@rmdir($created . '/.system');
				@rmdir($created); // left alone if the test put anything else in it
			}
		});
	}
	$dirs[] = $dir;

	return $dir;
}

/** A private data dir for one dev-mode test. See tcmsTestTempDir(). */
function devModeDataDir(): string
{
	return tcmsTestTempDir('tcms-devmode');
}

/**
 * Build a DevModeManager rooted at the given data dir. The state file lives at
 * `<datadir>/.system/totalcms_devmode.json` — per-install, never the shared
 * global /tmp path (which collides across tenants on shared hosting). Pass the
 * same $datadir to two calls to exercise shared-file state across managers.
 */
function devModeManager(string $datadir): DevModeManager
{
	$config          = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->datadir = $datadir;

	if (!is_dir($config->systemDir())) {
		is_dir($config->systemDir()) || mkdir($config->systemDir(), 0775, true);
	}

	return new DevModeManager(
		new EventDispatcher(new NullLogger()),
		$config,
	);
}

/** The per-install dev-mode state file path for a given data dir. */
function devModeFile(string $datadir): string
{
	return $datadir . '/.system/totalcms_devmode.json';
}

/**
 * A real TranslationService on the shipped catalogs, in the given locale.
 */
function translationsFor(string $locale = 'en_US'): TranslationService
{
	$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->locale = $locale;

	return new TranslationService($config, dirname(__DIR__) . '/resources/translations');
}

/**
 * Build a CSRFRequestValidator wired to a real origin validator.
 *
 * The CSRF policy is "same origin OR valid token", so every consumer needs both
 * halves. Requests without Origin/Referer land on the token path, which is what
 * the token-focused suites exercise; pass a $domain matching the request's
 * Origin to exercise the same-origin path instead.
 */
function csrfValidatorFor(
	CSRFTokenManager $manager,
	string $domain = 'tests.local',
): CSRFRequestValidator {
	$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->domain = $domain;

	return new CSRFRequestValidator(
		$manager,
		new RequestOriginValidator($config),
	);
}

/**
 * Mock HTTP client returning a fixed response.
 *
 * Lives here rather than in a test file because two suites need it
 * (LicenseValidatorHttpTest and TemplateDesignerSyncTest). A global
 * function declared inside one *Test.php file is only visible to another
 * when both happen to load into the same process — true for a serial run,
 * false under `pest --parallel`, where the two files can land in different
 * workers and the call fails with "undefined function".
 */
function createMockHttpClient(
	HttpResponse $response,
): HttpClientInterface {
	$client = test()->createStub(HttpClientInterface::class);
	$client->method('request')->willReturn($response);

	return $client;
}

/**
 * Drain a streamed (CallbackStream) response body and return what it wrote.
 *
 * A streamed body echoes its frames rather than returning them, so the content
 * lands in an output buffer and has to be captured from there. Two buffers are
 * nested because the two streams T3 serves flush differently:
 *
 *   - T3's own GET listening stream calls `@ob_flush()`, which pushes its
 *     content from the inner buffer out to the enclosing one.
 *   - The SDK's `subscriptions/listen` stream calls plain `flush()`, which
 *     targets the SAPI and leaves the content sitting in the inner buffer.
 *
 * So neither buffer alone is reliable — the earlier single-capture version read
 * empty for SDK streams because it discarded the inner buffer the content was
 * still in. Both are captured and concatenated.
 *
 * Lives here rather than in a test file because both streams need it, and a
 * global declared inside one *Test.php is invisible to another under
 * `pest --parallel` where the two files can land in different workers.
 */
function drainStreamedBody(ResponseInterface|TestResponse $response): string
{
	ob_start();
	ob_start();
	$response->getBody()->__toString();
	$inner = (string)ob_get_clean();
	$outer = (string)ob_get_clean();

	return $inner . $outer;
}

/**
 * A RemoteFileDownloader over a test HTTP client, writing into a throwaway
 * temp dir. Shared by the RSS importer suites (three files construct the
 * importer), which is why it lives here and not in one of them.
 */
/**
 * @param array<string,list<string>> $dns see stubPublicHttp()
 */
function rssTestDownloader(HttpClientInterface $httpClient, array $dns = []): RemoteFileDownloader
{
	$config                  = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->tmpdir          = sys_get_temp_dir() . '/totalcms-rss-test-' . uniqid();
	$config->maxDownloadSize = 2048;

	return new RemoteFileDownloader($config, stubPublicHttp($httpClient, $dns));
}

/**
 * A PublicHttpClient that hands each request to a test HTTP client, so the
 * suites keep stubbing one `request()` while the code goes through * the public-only client. DNS answers with a public address; pass $dns to
 * map hosts to others (a private one, to see a fetch refused).
 *
 * @param array<string,list<string>> $dns
 */
function stubPublicHttp(HttpClientInterface $httpClient, array $dns = []): PublicHttpClient
{
	return new PublicHttpClient(
		static fn (string $host): array => $dns[$host] ?? ['93.184.216.34'],
		static function (string $url, string $host, int $port, string $ip, array $opts) use ($httpClient): array {
			$response = $httpClient->request((string)($opts['method'] ?? 'GET'), $url, $opts);

			return ['status' => $response->statusCode, 'location' => '', 'body' => $response->body];
		},
	);
}

/**
 * Constructor arguments for a JsonListRepository backed by one absolute file
 * path: an AtomicJsonStore rooted at the file's directory, and the file's
 * name. Lets a test say `new OAuthGrantRepository(...jsonStoreArgs(...jsonStoreArgs($tmpFile)))`
 * and go on reading and seeding that file directly.
 *
 * @return array{AtomicJsonStore, string}
 */
function jsonStoreArgs(string $absolutePath): array
{
	$dir = dirname($absolutePath);
	if (!is_dir($dir)) {
		mkdir($dir, 0700, true);
	}

	$store = new AtomicJsonStore(
		new StorageFilesystemAdapter(new Filesystem(new LocalFilesystemAdapter($dir))),
		$dir,
		new NullLogger(),
	);

	return [$store, basename($absolutePath)];
}

/**
 * Build a zip in a private temp dir from a map of entry name => contents.
 * A value of null adds a directory entry. Returns the zip path.
 *
 * @param array<string,string|null> $entries
 */
function buildTestZip(array $entries, string $prefix = 'tcms-ext-zip'): string
{
	$dir = tcmsTestTempDir($prefix);
	mkdir($dir, 0755, true);
	$path = $dir . '/archive.zip';

	$zip = new ZipArchive();
	$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
	foreach ($entries as $name => $contents) {
		if ($contents === null) {
			$zip->addEmptyDir($name);
		} else {
			$zip->addFromString($name, $contents);
		}
	}
	$zip->close();

	return $path;
}

/**
 * extension.json contents for a fixture extension.
 *
 * @param array<string,mixed> $extra
 */
function testExtensionManifest(string $id, string $version = '1.0.0', array $extra = []): string
{
	return (string)json_encode(array_merge([
		'id'          => $id,
		'name'        => 'Fixture ' . $id,
		'description' => 'A fixture',
		'version'     => $version,
		'requires'    => ['totalcms' => '>=3.0.0', 'php' => '>=8.2'],
		'entrypoint'  => 'Extension.php',
		'license'     => 'MIT',
	], $extra), JSON_PRETTY_PRINT);
}

/** A minimal Extension.php body. $risky adds a shell_exec so the scanner flags it. */
function testExtensionClass(bool $risky = false): string
{
	$body = $risky ? "\t\tshell_exec('ls');\n" : '';

	return "<?php\n\ndeclare(strict_types=1);\n\nnamespace TestZip\\Fixture;\n\nuse TotalCMS\\Domain\\Extension\\ExtensionContext;\nuse TotalCMS\\Domain\\Extension\\ExtensionInterface;\n\nclass Extension implements ExtensionInterface\n{\n\tpublic function register(ExtensionContext \$context): void\n\t{\n{$body}\t}\n\n\tpublic function boot(ExtensionContext \$context): void\n\t{\n\t}\n}\n";
}

/**
 * Delete the package fixtures this process made. Four test files share the
 * `tcms-package` prefix and run in different workers at once, so the glob
 * names this process: a plain `tcms-package-*` deletes a zip another worker
 * is in the middle of reading.
 */
function cleanPackageFixtures(): void
{
	foreach (glob(sys_get_temp_dir() . '/tcms-package-*-' . getmypid() . '-*') ?: [] as $dir) {
		recursiveDelete($dir);
	}
}

/**
 * A custom schema as a package's jumpstart.json carries it.
 *
 * @return array<string,mixed>
 */
function packageSchema(string $id, string $description = 'From the package'): array
{
	return [
		'id'          => $id,
		'$id'         => "https://www.totalcms.co/schemas/{$id}.json",
		'$schema'     => 'https://json-schema.org/draft/2020-12/schema',
		'type'        => 'object',
		'description' => $description,
		'formgrid'    => "id\ntitle",
		'required'    => ['id'],
		'properties'  => [
			'id'    => ['type' => 'string', 'field' => 'id', 'label' => 'ID'],
			'title' => ['type' => 'string', 'field' => 'text', 'label' => 'Title'],
		],
	];
}

/** @return array<string,mixed> */
function packageCollection(string $id, string $schema): array
{
	return ['id' => $id, 'name' => ucfirst($id), 'schema' => $schema, 'labelSingular' => 'Item', 'labelPlural' => 'Items'];
}

/**
 * A JumpStart package zip.
 *
 * @param array<string,mixed>  $definition
 * @param array<string,mixed>  $manifest
 * @param array<string,string> $files      what travels beside the definition: entry name => contents
 */
function jumpStartPackage(array $definition, array $manifest = [], array $files = []): string
{
	return buildTestZip([
		'manifest.json'  => json_encode(['format' => 1] + $manifest),
		'jumpstart.json' => json_encode(['name' => 'Fixture kit', 'version' => '1.0.0'] + $definition),
	] + $files, 'tcms-package');
}

/**
 * Build a theme zip: a manifest, a layout and a home page, plus the entries given.
 *
 * @param array<string,mixed>       $manifest merged over id acme/aurora, version 1.0.0
 * @param array<string,string|null> $entries  more zip entries; a null value drops one of the defaults
 * @param string                    $folder   put everything inside this top-level folder, as Finder does
 */
function themePackage(array $manifest = [], array $entries = [], string $folder = ''): string
{
	$all = array_filter($entries + [
		'manifest.json'        => json_encode($manifest + ['format' => 1, 'id' => 'acme/aurora', 'name' => 'Aurora', 'version' => '1.0.0', 'description' => 'A calm theme.']),
		'layouts/default.twig' => '<html><body>{% block content %}{% endblock %}</body></html>',
		'pages/home.twig'      => '{% extends "layouts/default.twig" %}{% block content %}<h1>Aurora</h1>{% endblock %}',
	], static fn (?string $content): bool => $content !== null);

	$prefixed = [];
	foreach ($all as $name => $content) {
		$prefixed[$folder . $name] = $content;
	}

	return buildTestZip($prefixed, 'tcms-package');
}

/**
 * A schema for a package fixture with one of each field a file can go on.
 *
 * @return array<string,mixed>
 */
function packageMediaSchema(string $id): array
{
	$schema               = packageSchema($id);
	$schema['formgrid']   = "id\ntitle\nimage\ngallery\nfile\ndepot";
	$schema['properties'] += [
		'image'   => ['$ref' => 'https://www.totalcms.co/schemas/properties/image.json', 'field' => 'image', 'label' => 'Image'],
		'gallery' => ['$ref' => 'https://www.totalcms.co/schemas/properties/gallery.json', 'field' => 'gallery', 'label' => 'Gallery'],
		'file'    => ['$ref' => 'https://www.totalcms.co/schemas/properties/file.json', 'field' => 'file', 'label' => 'File'],
		'depot'   => ['$ref' => 'https://www.totalcms.co/schemas/properties/depot.json', 'field' => 'depot', 'label' => 'Files'],
	];

	return $schema;
}

/**
 * A MediaToolAccess with auth switched off, for unit tests of the ImageWorks
 * and file-links actions that are about rendering, not access. The resolver
 * and guard are never reached with auth off.
 */
function mediaToolAccessAuthOff(): MediaToolAccess
{
	$config       = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->auth = ['enable' => false];

	return new MediaToolAccess(
		$config,
		(new ReflectionClass(ActorResolver::class))->newInstanceWithoutConstructor(),
		(new ReflectionClass(AccessGuard::class))->newInstanceWithoutConstructor(),
	);
}

/**
 * Start a child process that holds the lock on $lockFile for $seconds, and
 * return once it has the lock.
 *
 * @return array{0: resource, 1: array<int,resource>}
 */
function holdLockInChild(string $lockFile, float $seconds): array
{
	$code = sprintf(
		'$h = fopen(%s, "c"); flock($h, LOCK_EX); echo "locked\n"; usleep(%d); flock($h, LOCK_UN);',
		var_export($lockFile, true),
		(int)($seconds * 1_000_000),
	);
	$proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
	expect(trim((string)fgets($pipes[1])))->toBe('locked');

	return [$proc, $pipes];
}

/**
 * An in-memory CacheManager for rate-limit tests. `$working = false` acts like
 * every backend being down: reads return null and writes are dropped. Like dev
 * mode, getData() never returns anything; counters read getOperationalData().
 */
function rateLimitCache(bool $working = true): CacheManager
{
	return new class($working) extends CacheManager {
		/** @var array<string,mixed> */
		public array $store = [];

		/** @var array<string,int> */
		public array $ttls = [];

		public function __construct(private bool $working)
		{
		}

		public function getData(string $key): mixed
		{
			return null;
		}

		public function getOperationalData(string $key): mixed
		{
			return $this->working ? ($this->store[$key] ?? null) : null;
		}

		public function storeData(string $key, mixed $data, int $ttl = self::DEFAULT_TTL): bool
		{
			if ($this->working) {
				$this->store[$key] = $data;
				$this->ttls[$key]  = $ttl;
			}

			return $this->working;
		}
	};
}

/**
 * An edition check that answers as the given edition would, for services
 * built by hand. Tests that boot the app get Pro from FakeLicenseValidator.
 */
function editionsFor(Edition $edition = Edition::PRO): EditionFeatureService
{
	$editions = test()->createStub(EditionFeatureService::class);
	$editions->method('can')->willReturnCallback(fn (EditionFeature $feature): bool => $edition->level() >= $feature->requiredEdition()->level());
	$editions->method('getEdition')->willReturn($edition);

	return $editions;
}

function filterRecipeFor(array $steps): FilterRecipe
{
	return FilterRecipe::fromDefinition('test', ['steps' => $steps]);
}

function filterRecipeContext(string $driver): FilterContext
{
	return new FilterContext($driver, [], null);
}

function skipUnlessFilterDriver(string $driver): void
{
	if ($driver === 'imagick' && !ImagickSupport::isUsable()) {
		test()->markTestSkipped('Imagick is not usable on this host');
	}
}

/**
 * Build a w x h test image on the given Intervention driver ('gd' or 'imagick').
 * $rgba is either one [r, g, b, a] fill or a list of w*h such pixels in row
 * order. Channels are 0-255; alpha 255 is opaque.
 *
 * @param array<int,int|array<int,int>> $rgba
 */
function filterTestImage(string $driver, int $width, int $height, array $rgba): ImageInterface
{
	$image   = blankTestImage($driver, $width, $height);
	$pixels  = is_array($rgba[0]) ? $rgba : array_fill(0, $width * $height, $rgba);
	$native  = $image->core()->native();

	if ($native instanceof GdImage) {
		imagealphablending($native, false);
		imagesavealpha($native, true);
		foreach ($pixels as $i => [$r, $g, $b, $a]) {
			$gdAlpha = (int)round((255 - $a) * 127 / 255);
			imagesetpixel($native, $i % $width, intdiv($i, $width), ($gdAlpha << 24) | ($r << 16) | ($g << 8) | $b);
		}

		return $image;
	}

	$iterator = $native->getPixelIterator();
	foreach ($iterator as $y => $row) {
		foreach ($row as $x => $pixel) {
			[$r, $g, $b, $a] = $pixels[$y * $width + $x];
			$pixel->setColor(sprintf('rgba(%d,%d,%d,%.5f)', $r, $g, $b, $a / 255));
		}
		$iterator->syncIterator();
	}

	return $image;
}

/**
 * A filter registry over a bare Config (no site filters unless $config carries
 * them) and a silent logger.
 */
function imageFilterRegistry(?Config $config = null): ImageFilterRegistry
{
	if (!$config instanceof Config) {
		$config             = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->imageworks = ['presets' => [], 'defaults' => [], 'filters' => []];
	}

	$loggerFactory = test()->createStub(LoggerFactory::class);
	$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

	return new ImageFilterRegistry($config, $loggerFactory);
}

/**
 * An entitlement source that has exactly these products, for tests of
 * anything that asks {@see Entitlements}.
 *
 * @param list<string> $products
 */
function fakeSource(array $products): EntitlementSource
{
	return new class($products) implements EntitlementSource {
		/** @param list<string> $products */
		public function __construct(private array $products)
		{
		}

		public function has(string $productId): bool
		{
			return in_array($productId, $this->products, true);
		}
	};
}

/**
 * The license as an entitlement source, over a license that carries these
 * entitlements (as the license server sends them).
 *
 * @param list<mixed> $entitlements
 */
function licenseSource(array $entitlements, string $edition = 'pro'): LicenseEntitlementSource
{
	return new LicenseEntitlementSource(StubLicenseValidator::with($edition, $entitlements));
}

/** A license status over a Development license, or a Pro one. */
function licenseStatus(bool $dev): LicenseStatus
{
	return new LicenseStatus(StubLicenseValidator::with($dev ? 'development' : 'pro'), testNullLoggerFactory());
}

/**
 * Entitlements for a site whose license carries these products.
 *
 * @param list<mixed> $products
 */
function entitlements(array $products, bool $dev = false): Entitlements
{
	$license = licenseSource($products, $dev ? 'development' : 'pro');

	return new Entitlements([$license], $license, licenseStatus($dev));
}

/**
 * Entitlements for a site whose license answer was signed and carries these
 * products: the only kind of answer from which "not bought" can be read.
 * `$validator` receives the stub, to count refreshes or change what the
 * server says next.
 *
 * @param list<mixed> $products
 */
function signedEntitlements(array $products, ?StubLicenseValidator &$validator = null): Entitlements
{
	$validator = StubLicenseValidator::with('pro', $products)->signed();
	$license   = new LicenseEntitlementSource($validator);

	return new Entitlements([$license], $license, new LicenseStatus($validator, testNullLoggerFactory()));
}

/** The extension license check over those entitlements, on a Pro site with no extensions of its own to look up. */
function extensionLicense(Entitlements $entitlements): ExtensionLicense
{
	$editions = test()->createStub(EditionFeatureService::class);
	$editions->method('getEdition')->willReturn(Edition::PRO);

	return new ExtensionLicense(static fn (): array => [], $editions, $entitlements);
}

/** Entitlements for a site on a trial that is running, or one that has expired. */
function trialEntitlements(bool $running = true): Entitlements
{
	$validator = StubLicenseValidator::trial($running);
	$license   = new LicenseEntitlementSource($validator);

	return new Entitlements([$license], $license, new LicenseStatus($validator, testNullLoggerFactory()));
}

/**
 * Boot a site with a small catalog, the store on or off. Shared by the
 * commerce Twig tests (a helper in one test file is invisible to another
 * under --parallel).
 */
function bootCommerceStore(bool $open = true, ?Closure $beforeBoot = null, string $scene = ''): void
{
	// Installing the store and saving its catalog writes the same files every
	// time, and took most of this function's time. So a worker does it once,
	// keeps a copy of the data folder, and every later test starts from that
	// copy. `$built` is per process: a new run never trusts a copy that an
	// earlier run, on earlier code, left behind. A test with something to put
	// on disk before the site boots takes the long way, and its store is not
	// the one that is kept.
	static $built = false;
	$kept         = rtrim(tcmsTestTmpDir(), '/') . '/commerce-store';
	$copy         = $built && keepingSites() ? $kept : '';
	// A scene is a store with more in it, kept the same way: see bootCommerceScene().
	if ($scene !== '' && keepingSites() && isset(commerceScenes()[$scene])) {
		$copy = commerceSceneDir($scene);
	}
	$fromCopy = $copy !== '' && !$beforeBoot instanceof Closure && is_dir($copy);

	recursiveDelete(cmsDataDir());
	$fromCopy ? recursiveCopy($copy, rtrim(cmsDataDir(), '/')) : restoreFixtures();
	// For a test that needs something on disk before the site boots, such as an enabled extension.
	if ($beforeBoot instanceof Closure) {
		$beforeBoot();
	}
	// The gate is swapped before the app is built, not after: `cms.cart` and
	// `cms.commerce` are built while the app boots and keep the gate they were
	// given. The override is process-wide, so it is put back at once; the
	// container that was just built keeps the gate it was built with.
	if ($open) {
		ContainerFactory::override([CommerceGate::class => \DI\autowire(OpenCommerceGate::class)]);
	}
	$app = bootstrap();
	ContainerFactory::override([CommerceGate::class => \DI\get(LicenseCommerceGate::class)]);
	test()->setUpApp($app);
	test()->commerceApp = $app;

	// As a page request has it: a session (the forms carry its CSRF token)
	// and a visitor who is nobody in particular.
	$session = $app->getContainer()->get(PhpSession::class);
	$session->isStarted() || $session->start();
	$app->getContainer()->get(ActorContext::class)->set(Actor::anonymous());
	$c = $app->getContainer();
	if (!$fromCopy) {
		$c->get(CommerceInstaller::class)->install();
	}

	// A store that can take money: one provider, switched on. Nothing is
	// registered on a site without Commerce, as at a real boot.
	if ($open) {
		test()->fakeProvider = new FakePaymentProvider();
		$c->get(PaymentProviderRegistry::class)->register(test()->fakeProvider);
		$config           = $c->get(Config::class);
		$config->commerce = ['providers' => ['fake']] + $config->commerce;
	}
	if ($fromCopy) {
		return;
	}

	$save = fn (array $product) => $c->get(ObjectSaver::class)->saveObject('products', $product);
	$save(['id' => 'tee', 'title' => 'Tee <i>Shirt</i>', 'status' => 'active', 'price' => 15, 'category' => 'Clothing', 'variants' => [
		'large' => ['id' => 'large', 'title' => 'Large', 'price' => 19.99],
		'small' => ['id' => 'small', 'title' => 'Small'],
		'gone'  => ['id' => 'gone', 'title' => 'Gone', 'active' => false],
	]]);
	$save(['id' => 'mug', 'title' => 'Mug', 'status' => 'active', 'price' => 12.5, 'category' => 'Kitchen']);
	$save(['id' => 'print', 'title' => 'Print', 'status' => 'active', 'price' => 40, 'trackInventory' => true, 'stock' => 0]);
	$save(['id' => 'draft-thing', 'title' => 'Draft Thing', 'status' => 'draft', 'price' => 5]);

	if (!$beforeBoot instanceof Closure) {
		recursiveDelete($kept);
		recursiveCopy(rtrim(cmsDataDir(), '/'), $kept);
		$built = true;
	}
}

/**
 * bootCommerceStore(), for a file whose every test starts from the same
 * store with more in it than the catalog: staff, a customers collection,
 * plans, a subscription already bought.
 *
 * Stocking that store before each test was most of what the slowest commerce
 * files did. So the first test of a scene in each worker stocks it and keeps
 * a copy, and every later test starts from the copy:
 *
 *     $stock = bootCommerceScene('admin-orders');   // true: this test stocks it
 *     // ... what lives in memory, needed every time: config, a provider, the session ...
 *     if ($stock) {
 *         // ... what is written to the site's data ...
 *         keepCommerceScene('admin-orders');
 *     }
 *
 * Only the site's data is kept. Config, registered providers, listeners and
 * the session are gone when the next test boots, so they are set outside the
 * `if`. A name belongs to one file.
 */
function bootCommerceScene(string $name): bool
{
	bootCommerceStore(true, null, $name);

	return !keepingSites() || !isset(commerceScenes()[$name]);
}

/** Keep the site's data as it is now as the scene $name, for the tests that follow in this worker. */
function keepCommerceScene(string $name): void
{
	$dir = commerceSceneDir($name);
	recursiveDelete($dir);
	recursiveCopy(rtrim(cmsDataDir(), '/'), $dir);
	commerceScenes()[$name] = true;
}

/**
 * The scenes this process has kept. Per process, like the store's own copy:
 * a new run never trusts what an earlier run left behind.
 *
 * @return array<string,true>
 */
function &commerceScenes(): array
{
	static $kept = [];

	return $kept;
}

function commerceSceneDir(string $name): string
{
	return rtrim(tcmsTestTmpDir(), '/') . '/commerce-scene-' . $name;
}

/**
 * Keep the store's products in a collection called `downloads`, on a schema
 * that inherits the parts of the Commerce product (all five, or only those
 * named) and redefines `download` as the given field type: `url`, `s3file`,
 * any other type, or `file` for the parts' own. A child's property replaces
 * its parent's. The collection has the File Access Group the store's own
 * products collection has, and the store is pointed at it.
 *
 * @param list<string> $parts
 */
function commerceDownloadIs(Container $c, string $field, array $parts = ['base', 'digital', 'inventory', 'subscription', 'variants']): void
{
	$download = match ($field) {
		'url'    => ['$ref' => 'https://www.totalcms.co/schemas/properties/url.json', 'field' => 'url'],
		's3file' => ['type' => 'json', 'field' => 's3file'],
		default  => ['type' => 'string', 'field' => $field],
	};
	$c->get(SchemaSaver::class)->saveSchema([
		'id'          => 'download-is-' . $field,
		'type'        => 'object',
		'inheritFrom' => array_map(static fn (string $part): string => 'commerce-product-' . $part, $parts),
		'properties'  => $field === 'file' ? [] : ['download' => $download + ['label' => 'Download', 'help' => 'What the buyer gets.']],
	]);
	$c->get(CollectionSaver::class)->saveCollection(['id' => 'downloads', 'name' => 'Downloads', 'schema' => 'download-is-' . $field, 'groups' => ['admin']]);
	$config           = $c->get(Config::class);
	$config->commerce = ['collections' => ['products' => 'downloads']] + $config->commerce;
}

/**
 * An order draft built from the bootCommerceStore() catalog, the way checkout
 * builds one. $items maps a product id (or "product:variant") to a quantity.
 *
 * @param array<string,int>   $items
 * @param array<string,mixed> $body  the checkout form, beside provider and email
 */
function commerceDraft(array $items = ['mug' => 1], array $body = []): OrderDraft
{
	$cart = [];
	foreach ($items as $key => $qty) {
		[$productId, $variantId] = array_pad(explode(':', $key, 2), 2, '');
		$cart[]                  = new CartItem($productId, $variantId, $qty);
	}
	$input = CheckoutInput::fromRequest($body + ['provider' => 'fake', 'email' => 'buyer@example.com'], []);

	return test()->commerceApp->getContainer()->get(OrderBuilder::class)
		->build($cart, $input, new PricingContext('USD', null, null, []));
}

/**
 * An order as stored, for tests that need one without a store: one line
 * that ships, unless $changes says otherwise.
 *
 * @param array<string,mixed> $changes fields of the order to set
 */
function commerceOrder(int $grandTotal = 3998, string $paymentStatus = 'pending', array $changes = []): OrderData
{
	return new OrderData($changes + [
		'id'                => 'order-1',
		'number'            => 1001,
		'kind'              => 'checkout',
		'status'            => 'open',
		'paymentStatus'     => $paymentStatus,
		'fulfillmentStatus' => 'unfulfilled',
		'needsAttention'    => '',
		'currency'          => 'USD',
		'email'             => 'buyer@example.com',
		'provider'          => 'fake',
		'lines'             => ['l1' => ['id' => 'l1', 'productId' => 'tee', 'title' => 'Tee', 'type' => 'physical', 'requiresShipping' => true, 'qty' => 2, 'unitPrice' => 1999, 'lineTotal' => $grandTotal, 'fulfillmentStatus' => 'unfulfilled']],
		'subtotal'          => $grandTotal,
		'grandTotal'        => $grandTotal,
		'refundedTotal'     => 0,
		'flags'             => [],
		'accessToken'       => str_repeat('a', 64),
	]);
}

/** A provider's event about a payment, as its webhook would report it. */
function commercePaymentEvent(PaymentEventType $type, string $orderId = 'order-1', int $amount = 3998, string $eventId = 'evt_1', string $currency = 'USD', string $paymentRef = 'pi_1'): PaymentEvent
{
	return new PaymentEvent('fake', $eventId, $type, $orderId, Money::of($amount, $currency), 'ref_' . $eventId, $paymentRef);
}

/** The event a provider sends when an order has been paid. */
function commercePaidEvent(string $orderId = 'order-1', int $amount = 3998, string $eventId = 'evt_1', string $currency = 'USD'): PaymentEvent
{
	return commercePaymentEvent(PaymentEventType::Paid, $orderId, $amount, $eventId, $currency);
}

/**
 * A plan in the bootCommerceStore() site: a digital product billed every
 * month, at $priceMinor cents, unless $fields says otherwise.
 *
 * @param array<string,mixed> $fields
 */
function seedPlan(string $id, int $priceMinor = 1000, array $fields = []): void
{
	$c = test()->commerceApp->getContainer();
	$c->get(ActorContext::class)->runAs(Actor::system(), fn () => $c->get(ObjectSaver::class)->saveObject('products', $fields + [
		'id'               => $id,
		'title'            => ucfirst($id),
		'status'           => 'active',
		'type'             => 'digital',
		'requiresShipping' => false,
		'price'            => $priceMinor / 100,
		'billing'          => 'recurring',
		'interval'         => 'month',
		'intervalCount'    => 1,
	]));
}

/**
 * Give the bootCommerceStore() site a provider that can bill a
 * subscription, `fake-sub`, beside the plain `fake`, and offer both.
 */
function enableSubscriptions(): FakeSubscriptionProvider
{
	$c        = test()->commerceApp->getContainer();
	$provider = new FakeSubscriptionProvider(true, false);
	$c->get(PaymentProviderRegistry::class)->register($provider);
	$config             = $c->get(Config::class);
	$config->commerce   = ['providers' => ['fake', 'fake-sub']] + $config->commerce;
	test()->subProvider = $provider;

	return $provider;
}

/**
 * A discount code in the bootCommerceStore() site: 15% off unless $fields
 * says otherwise. Written as the store, so `usedCount` can be set.
 *
 * @param array<string,mixed> $fields
 */
function seedDiscount(string $id, array $fields = []): void
{
	$c = test()->commerceApp->getContainer();
	$c->get(ActorContext::class)->runAs(Actor::system(), fn () => $c->get(ObjectSaver::class)
		->saveObject('discounts', $fields + ['id' => $id, 'title' => $id, 'active' => true, 'type' => 'percent', 'value' => 15]));
}

/**
 * Apply a discount code to the visitor's cart, the way a buyer does: by
 * posting it. The caller has set the CSRF header, as for any cart request.
 */
function applyCode(string $code): mixed
{
	return \TotalCMS\Slim\Pest\postJson('/commerce/cart/discount', ['code' => $code]);
}

/** Render a Twig string through the app bootCommerceStore() made. */
function renderTwig(string $template, array $vars = []): string
{
	return test()->commerceApp->getContainer()->get(TwigEngine::class)->renderString($template, $vars);
}

/**
 * Switch commerce on for a test app, whatever its license says: the test
 * license is Pro with no paid product.
 */
function enableCommerce(App $app): void
{
	$container = $app->getContainer();
	if ($container instanceof Container) {
		$container->set(CommerceGate::class, new OpenCommerceGate());
	}
}

/**
 * The people of a store, for the admin tests: `boss` is a super admin,
 * `keeper` is in a group that grants Commerce, and `writer` is in the
 * built-in editor group, which does not. Sign in as one with signInAs().
 */
function seedCommerceStaff(App $app): void
{
	$c      = $app->getContainer();
	$actors = $c->get(ActorContext::class);
	$actors->set(Actor::system());

	$editor = $c->get(AccessGroupRepository::class)->findById('editor');
	$c->get(AccessGroupRepository::class)->save(new AccessGroupData([
		'id'          => 'shopkeepers',
		'description' => 'Runs the store',
		'operations'  => ['read'],
		'permissions' => ['commerce' => true] + ($editor?->permissions ?? []),
	]));

	$save = static fn (string $id, array $groups) => $c->get(ObjectSaver::class)->saveObject('auth', [
		'id' => $id, 'name' => ucfirst($id), 'email' => "{$id}@example.test", 'password' => quickPasswordHash(), 'active' => true, 'groups' => $groups,
	]);
	$save('boss', ['admin']);
	$save('keeper', ['shopkeepers']);
	$save('writer', ['editor']);

	$actors->set(Actor::anonymous());
}

/**
 * The store's words in $locale, read from the shipped catalogs: for a test
 * that builds a Commerce service by hand.
 */
function commerceText(string $locale = 'en_US'): CommerceText
{
	$config = new ReflectionClass(Config::class)->newInstanceWithoutConstructor();
	new ReflectionProperty(Config::class, 'locale')->setValue($config, $locale);

	return new CommerceText(new TranslationService($config, dirname(__DIR__) . '/resources/translations'));
}

/**
 * An InkyRenderer that says Inky 2 does, or does not, lay out email here,
 * whatever this machine has installed. The class is final, so a test that
 * only needs that answer cannot stub it.
 */
function fakeInkyRenderer(LoggerFactory $loggerFactory, bool $runs = false): InkyRenderer
{
	return new InkyRenderer(new class($runs) extends Inky2 {
		public function __construct(private bool $runs)
		{
		}

		public function installed(): bool
		{
			return $this->runs;
		}

		public function whyUnavailable(): ?string
		{
			return null;
		}

		public function version(): string
		{
			return '2.0.0-test';
		}
	}, $loggerFactory);
}

/**
 * A password that is already hashed, at the cheapest cost, for a test that
 * needs a user and not a slow hash. Saving a plain password hashes it at the
 * real cost, about 55 ms each: a file that makes four users before every
 * test spent a fifth of its time there. A user saved with this signs in with
 * $plain as usual.
 */
function quickPasswordHash(string $plain = 'commerce-Password-1'): string
{
	static $hashes = [];

	return $hashes[$plain] ??= password_hash($plain, PASSWORD_BCRYPT, ['cost' => 4]);
}

/** What the admin sidebar knows of a site without Commerce: no store, nothing to count. */
function closedCommerceNav(): CommerceNav
{
	return new CommerceNav(
		new ClosedCommerceGate(),
		(new ReflectionClass(OrderQuery::class))->newInstanceWithoutConstructor(),
		(new ReflectionClass(SubscriptionQuery::class))->newInstanceWithoutConstructor(),
	);
}

/**
 * Turn the SQL path of collection queries on or off (the `query.sql`
 * setting) for the app a test has booted, so one test can ask the same
 * question down both paths.
 */
function setQuerySql(ContainerInterface $container, bool $on): void
{
	$container->get(Config::class)->query = ['sql' => $on];
}

/**
 * The schema of the collection the query parity tests ask their questions of
 * (TemplateQueryParityTest, IndexQueryParityTest).
 *
 * @return array<string,mixed>
 */
function paritySchema(): array
{
	$ref = 'https://www.totalcms.co/schemas/properties/';

	return [
		'id'         => 'parityrec',
		'type'       => 'object',
		'properties' => [
			'id'       => ['type' => 'string', 'field' => 'id'],
			'title'    => ['type' => 'string', 'field' => 'text'],
			'code'     => ['type' => 'string', 'field' => 'text'],
			'category' => ['type' => 'string', 'field' => 'text'],
			'draft'    => ['type' => 'boolean', 'field' => 'toggle'],
			'date'     => ['$ref' => $ref . 'date.json', 'field' => 'datetime'],
			'price'    => ['type' => 'number', 'field' => 'number'],
			'count'    => ['type' => 'integer', 'field' => 'number'],
			'tags'     => ['$ref' => $ref . 'list.json', 'field' => 'list'],
			'seo'      => ['$ref' => $ref . 'card.json', 'field' => 'card', 'schemaref' => 'https://www.totalcms.co/schemas/seo.json'],
			'notes'    => ['type' => 'string', 'field' => 'textarea'],
			'password' => ['$ref' => $ref . 'password.json', 'field' => 'password'],
		],
		'index' => ['id', 'title', 'code', 'category', 'draft', 'date', 'price', 'count', 'tags', 'seo'],
	];
}

/**
 * Sixty objects, the same every run: titles with accents and an empty one,
 * a text property of numbers and number-like words, booleans, dates in the past and the
 * future with two UTC offsets and none at all, whole and decimal prices and
 * none, lists, and a card.
 *
 * @return list<array<string,mixed>>
 */
function parityObjects(): array
{
	$titles = ['Hello', 'World', 'École', 'éclair', 'Apple', 'apple', 'Zebra', 'mango', 'Ångström', 'banana', 'Hello'];
	$tags   = [['news'], ['news', 'php'], [], ['old'], ['old', 'news', 'x'], ['php']];
	$year   = (int)date('Y');

	$objects = [];
	foreach (range(1, 60) as $n) {
		$object = [
			'id'       => 'p' . $n,
			'title'    => $n % 13 === 0 ? '' : $titles[$n % count($titles)],
			// Numbers, and words that look like numbers (a version, a size):
			// PHP has no consistent order for the mix, so no two sorts of it
			// need agree, and each path has to sort it the same way once.
			'code'     => match (true) {
				$n % 11 === 0 => '',
				$n % 8 === 3  => (($n * 7) % 23) . '.' . ($n % 4) . '.1',
				$n % 8 === 5  => (($n * 7) % 23) . 'cm',
				default       => (string)(($n * 7) % 23),
			},
			'category' => ['a', 'b', 'c'][$n % 3],
			'tags'     => $tags[$n % count($tags)],
			'notes'    => 'note ' . $n,
		];

		if ($n % 3 !== 2) {
			$object['draft'] = $n % 3 === 0;
		}

		$object['date'] = match ($n % 6) {
			0       => sprintf('%d-%02d-%02dT10:00:00-08:00', $year - 2, ($n % 12) + 1, ($n % 27) + 1),
			1       => sprintf('%d-%02d-%02dT19:00:00+01:00', $year + 2, ($n % 12) + 1, ($n % 27) + 1),
			2       => '',
			3       => sprintf('%d-01-%02dT03:00:00+01:00', $year, ($n % 27) + 1),
			4       => date('c', (int)strtotime('today') + 1800),
			default => sprintf('%d-%02d-15T12:00:00-08:00', $year - 1, ($n % 12) + 1),
		};

		if ($n % 5 !== 0) {
			$object['price'] = $n % 4 === 0 ? $n / 8 : (float)($n % 9);
			$object['count'] = $n % 7;
		}
		if ($n % 4 === 1) {
			$object['seo'] = ['title' => $n % 8 === 1 ? 'x' : 'Page ' . $n];
		}

		$objects[] = $object;
	}

	return $objects;
}

/**
 * Create the `parity` collection with its sixty objects in the app a test
 * has booted.
 */
function saveParityCollection(ContainerInterface $container): void
{
	$container->get(SchemaSaver::class)->saveSchema(paritySchema());
	$container->get(CollectionSaver::class)->saveCollection(['id' => 'parity', 'name' => 'Parity', 'schema' => 'parityrec']);
	$saver = $container->get(ObjectSaver::class);
	foreach (parityObjects() as $object) {
		$saver->saveObject('parity', $object);
	}
}

/**
 * Boot a site for a file whose every test starts from the same data, and say
 * whether this test has to put that data there.
 *
 * A file's own setup, not its assertions, is often most of its time: the
 * query parity files spent 46 of their 54 seconds saving the same sixty
 * objects. So the first test in each worker builds the site and keeps a copy
 * of its data folder, and every later test starts from the copy, as
 * bootCommerceStore() does:
 *
 *     $build = bootKeptSite('owned-collection');  // true: this test builds it
 *     // ... what lives in memory, needed every time: signing in, config ...
 *     if ($build) {
 *         // ... what is written to the site's data ...
 *         keepSite('owned-collection');
 *     }
 *
 * The site is in test()->keptApp (and set up as the test's app). Only the
 * data folder is kept: the session, config and listeners are gone when the
 * next test boots, so they are set outside the `if`. The copy is per process,
 * so a new run never trusts one an earlier run left behind. A name belongs to
 * one file.
 */
function bootKeptSite(string $name): bool
{
	$kept     = keptSiteDir($name);
	$fromCopy = keepingSites() && isset(keptSites()[$name]) && is_dir($kept);

	recursiveDelete(cmsDataDir());
	$fromCopy ? recursiveCopy($kept, rtrim(cmsDataDir(), '/')) : restoreFixtures();
	$app = bootstrap();
	test()->setUpApp($app);
	test()->keptApp = $app;

	return !$fromCopy;
}

/** Keep the site's data as it is now under $name, for the tests that follow in this worker. */
function keepSite(string $name): void
{
	// Close the collection databases, so their write-ahead logs are in the
	// files that are copied. The app opens them again on its next query.
	CollectionDatabases::resetAll();
	$dir = keptSiteDir($name);
	recursiveDelete($dir);
	recursiveCopy(rtrim(cmsDataDir(), '/'), $dir);
	keptSites()[$name] = true;
}

/**
 * False while bin/build-test-map.php builds the test map: every test then
 * builds its own site, kept site, commerce store and scene alike, so the
 * coverage of that setup is charged to every test that needs it rather than
 * to whichever test happened to build the copy in its worker.
 */
function keepingSites(): bool
{
	return getenv('TCMS_TEST_KEEP_SITES') !== '0';
}

/**
 * The sites this process has kept.
 *
 * @return array<string,true>
 */
function &keptSites(): array
{
	static $kept = [];

	return $kept;
}

function keptSiteDir(string $name): string
{
	return rtrim(tcmsTestTmpDir(), '/') . '/kept-site-' . $name;
}

/**
 * Boot a site with the `parity` collection in it, for the query parity tests,
 * and return its container. See bootKeptSite().
 */
function bootParitySite(): ContainerInterface
{
	$build     = bootKeptSite('parity');
	$container = test()->keptApp->getContainer();
	if ($build) {
		saveParityCollection($container);
		keepSite('parity');
	}

	return $container;
}

/**
 * Says that the doubles this Pest file's shared setup makes are mocks only
 * some of its tests set expectations on. PHPUnit 13 raises a notice for a
 * mock a test expects nothing of, and a notice fails the run.
 *
 * A double no test in the file sets an expectation on should be a stub
 * (createStub), and needs none of this. This is for a beforeEach or a
 * harness whose mocks serve tests that do and tests that do not.
 *
 * A class-style test says the same with the attribute on its class. Pest has
 * no call for an attribute of its own, so this adds it to the class Pest
 * generates for the file. Call it as the file's last statement: that class
 * is described only once the file's first test has been read.
 */
function allowMocksWithoutExpectations(): void
{
	$file = TestSuite::getInstance()->tests->get(Backtrace::testFile());
	if (!$file instanceof TestCaseFactory) {
		throw new LogicException('allowMocksWithoutExpectations() goes after the tests of the file it is for.');
	}

	$file->attributes[] = new PestAttribute(AllowMockObjectsWithoutExpectations::class, []);
}

/**
 * One pixel of an image as [red, green, blue, alpha], each 0 to 255, with
 * alpha 0 for clear and 255 for solid. $frame picks a frame of an animation.
 *
 * The one place the tests ask the image library for a pixel: how it names
 * that, and the scale it gives alpha on, have changed between its versions.
 *
 * @return array{int,int,int,int}
 */
function pixelAt(ImageInterface $image, int $x, int $y, int $frame = 0): array
{
	// Read from the driver's own image, not through the library: its
	// colorAt() refuses some pixels of a turned image on Imagick, whose alpha
	// comes back a hair over 1.
	$native = $image->core()->frame($frame)->native();

	if ($native instanceof GdImage) {
		$pixel = imagecolorsforindex($native, (int)imagecolorat($native, $x, $y));

		// GD's alpha runs the other way, on 7 bits: 0 solid, 127 clear.
		return [$pixel['red'], $pixel['green'], $pixel['blue'], (int)round((127 - $pixel['alpha']) / 127 * 255)];
	}

	if ($native instanceof Imagick) {
		$pixel = $native->getImagePixelColor($x, $y);
		$alpha = $native->getImageAlphaChannel() ? $pixel->getColorValue(Imagick::COLOR_ALPHA) : 1.0;

		return [
			(int)round($pixel->getColorValue(Imagick::COLOR_RED) * 255),
			(int)round($pixel->getColorValue(Imagick::COLOR_GREEN) * 255),
			(int)round($pixel->getColorValue(Imagick::COLOR_BLUE) * 255),
			(int)round(max(0.0, min(1.0, $alpha)) * 255),
		];
	}

	throw new LogicException('pixelAt() reads GD and Imagick images.');
}

/**
 * The image library's manager on a driver ('gd' or 'imagick'). With
 * blankTestImage() and decodeTestImage(), the one place the tests ask the
 * library to make or read an image.
 */
function testImageManager(string $driver): ImageManagerInterface
{
	return ImageManager::usingDriver($driver === 'imagick' ? ImagickDriver::class : GdDriver::class);
}

/** A clear image of that size. */
function blankTestImage(string $driver, int $width, int $height): ImageInterface
{
	return testImageManager($driver)->createImage($width, $height);
}

/** The image in those bytes, read as the pipeline reads a source. */
function decodeTestImage(string $driver, string $bytes): ImageInterface
{
	return testImageManager($driver)->decode($bytes);
}

/** One pixel's color as six hex digits, without its alpha. */
function pixelHex(ImageInterface $image, int $x, int $y): string
{
	return sprintf('%02x%02x%02x', ...array_slice(pixelAt($image, $x, $y), 0, 3));
}

/**
 * An animated GIF of those frames, encoded and read back as the pipeline
 * reads an animated source.
 *
 * @param list<ImageInterface> $frames
 */
function animatedTestImage(string $driver, array $frames, float $delay = 0.1): ImageInterface
{
	$manager   = testImageManager($driver);
	$animation = $manager->createImage($frames[0]->width(), $frames[0]->height(), static function (AnimationFactoryInterface $animation) use ($frames, $delay): void {
		foreach ($frames as $frame) {
			$animation->add(imageAsPng($frame), $delay);
		}
	});

	return $manager->decode($animation->encodeUsingFormat(Format::GIF)->toString());
}

/** An image as PNG bytes, for a test that reads it with GD or compares files. */
function imageAsPng(ImageInterface $image): string
{
	return $image->encodeUsingFormat(Format::PNG)->toString();
}

/**
 * A 600×400 JPEG whose top-left quarter is red and the rest white, with an
 * EXIF Orientation tag: what a phone writes for a photo taken with the camera
 * turned. 6 means "turn me a quarter clockwise to show me", 3 half a turn,
 * 8 a quarter counter-clockwise, 1 upright.
 */
function jpegWithOrientation(int $orientation): string
{
	$image = imagecreatetruecolor(600, 400);
	imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
	imagefilledrectangle($image, 0, 0, 299, 199, imagecolorallocate($image, 255, 0, 0));
	ob_start();
	imagejpeg($image, null, 95);
	$jpeg = (string)ob_get_clean();

	// One IFD with the one tag: Orientation (0x0112), a SHORT.
	$tiff = "MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $orientation) . "\x00\x00\x00\x00\x00\x00";
	$exif = "Exif\x00\x00" . $tiff;

	return "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
}

/**
 * Makes ImagickSupport answer as if ImageMagick had exactly these coders
 * ('JPEG', 'PNG', 'JXL'…). Undo it with ImagickSupport::reset() in afterEach.
 * For what depends on a coder most servers lack.
 *
 * @param list<string> $formats
 */
function pretendImagickWrites(array $formats): void
{
	(new ReflectionProperty(ImagickSupport::class, 'formats'))->setValue(null, $formats);
}

/**
 * Makes VipsSupport answer as if the server had libvips (writing these
 * formats) or did not have it at all. Undo it with VipsSupport::reset() in
 * afterEach.
 *
 * @param list<string>|null $writes null: no libvips here
 */
function pretendVipsWrites(?array $writes): void
{
	(new ReflectionProperty(VipsSupport::class, 'usable'))->setValue(null, $writes !== null);
	(new ReflectionProperty(VipsSupport::class, 'writes'))->setValue(null, array_fill_keys($writes ?? [], true) + ['jxl' => false]);
}

/**
 * Point PathResolver::projectRoot() at $dir, for code that reads or writes the
 * project folder itself (the agent skill, the starter export, the setup
 * wizard's rewrite rules). Without it such a test works on this checkout.
 * The real root is cached in a static, so the file calls restoreProjectRoot()
 * in afterEach; the next test in the process would see $dir otherwise.
 */
function useProjectRoot(string $dir): void
{
	$property = new ReflectionProperty(PathResolver::class, 'projectRoot');
	$saved    = &savedProjectRoot();
	if ($saved === []) {
		$saved = [$property->getValue()];
	}
	$property->setValue(null, rtrim($dir, '/'));
}

/** Put back the project root useProjectRoot() replaced. Safe to call when it replaced nothing. */
function restoreProjectRoot(): void
{
	$saved = &savedProjectRoot();
	if ($saved === []) {
		return;
	}
	(new ReflectionProperty(PathResolver::class, 'projectRoot'))->setValue(null, $saved[0]);
	$saved = [];
}

/** @return array{0?: ?string} */
function &savedProjectRoot(): array
{
	static $saved = [];

	return $saved;
}

/**
 * A CommandTester for the tcms command $class, built as CliApplication builds
 * it: on the TotalCMS facade of $app, the test site booted by bootstrap().
 * The facade builds a container of its own, as `tcms` does: the two share the
 * data folder, but a setting changed on $app's Config does not reach the
 * command. Change it on $app->getContainer()->get(TotalCMS::class)->container().
 *
 * @param class-string<BaseCommand> $class
 */
function siteCommandTester(object $app, string $class): CommandTester
{
	$command     = new $class($app->getContainer()->get(TotalCMSFacade::class));
	$application = new Application();
	$application->addCommand($command);

	return new CommandTester($command);
}

/**
 * A 2048-bit RSA key pair for license tests, one per $kid for the whole
 * process: making one costs about 50 ms.
 *
 * @return array{private:string, public:string}
 */
function licenseTestKeys(string $kid = 'test-kid'): array
{
	static $pairs = [];
	if (!isset($pairs[$kid])) {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
		openssl_pkey_export($key, $private);
		$pairs[$kid] = ['private' => $private, 'public' => (string)openssl_pkey_get_details($key)['key']];
	}

	return $pairs[$kid];
}

/** A keyring that trusts licenseTestKeys() for each $kid, and nothing else. */
function licenseTestKeyring(string ...$kids): LicenseKeyring
{
	$keys = [];
	foreach ($kids === [] ? ['test-kid'] : $kids as $kid) {
		$keys[$kid] = licenseTestKeys($kid)['public'];
	}

	return new LicenseKeyring($keys);
}

/**
 * A license token as the license manager signs it (RS256, with a kid), good
 * for example.com unless the arguments change it.
 *
 * @param array<string,mixed> $claims   merged over the defaults; a claim set to null is left out
 * @param array<string,mixed> $data     merged over a valid Pro license
 * @param string|null         $kid      the header's kid; null leaves it out
 * @param string|null         $signWith the licenseTestKeys() pair that signs it; default is $kid's
 */
function signedLicenseToken(array $claims = [], array $data = [], ?string $kid = 'test-kid', ?string $signWith = null): string
{
	$now     = time();
	$payload = array_merge([
		'iss'  => 'totalcms.co',
		'aud'  => 'example.com',
		'kind' => 'license',
		'iat'  => $now,
		'exp'  => $now + 1209600,
		'data' => array_merge([
			'valid'              => true,
			'trial'              => false,
			'edition'            => 'pro',
			'updatesValid'       => true,
			'updatesExpireDate'  => '2027-06-01 00:00:00',
			'allowedVersion'     => null,
			'versionAuthorized'  => true,
			'dnsVerified'        => true,
			'registered'         => true,
			'entitlements'       => [],
			'licenseKeyHint'     => 'ABCD',
			'mainDomain'         => 'example.com',
			'testingDomains'     => ['dev.example.com'],
			'testingDomainLimit' => 2,
		], $data),
	], $claims);
	$payload = array_filter($payload, static fn (mixed $value): bool => $value !== null);

	return JWT::encode($payload, licenseTestKeys($signWith ?? $kid ?? 'test-kid')['private'], 'RS256', $kid);
}

/**
 * A token as the old license server signs it: HS256 with the secret Total CMS
 * ships. $secret signs it with another one, which a site must refuse.
 *
 * @param array<string,mixed> $claims merged over the defaults
 */
function legacyLicenseToken(array $claims = [], ?string $secret = null): string
{
	$secret ??= (new ReflectionClassConstant(LicenseValidator::class, 'JWT_SECRET'))->getValue();

	return JWT::encode(array_merge([
		'mainDomain' => 'example.com',
		'edition'    => 'pro',
		'issuedAt'   => date(DATE_ATOM),
		'expiresAt'  => date(DATE_ATOM, time() + 1209600),
	], $claims), $secret, 'HS256');
}

/**
 * An app whose license is $license instead of the Pro license every other
 * test boots with. A closure is given the container and returns the
 * validator, for one that needs the app's own config or cache.
 *
 * The validator has to be bound before the container is built: services
 * resolved while the app boots keep the one they were given. The override is
 * process-wide, so it is put back at once; the container just built keeps
 * the license it was built with.
 *
 * @param LicenseValidator|\Closure(\Psr\Container\ContainerInterface): LicenseValidator $license
 */
function bootstrapWithLicense(LicenseValidator|Closure $license): App
{
	ContainerFactory::override([LicenseValidator::class => $license instanceof Closure ? $license : static fn (): LicenseValidator => $license]);

	try {
		return bootstrap();
	} finally {
		ContainerFactory::override([LicenseValidator::class => \DI\autowire(FakeLicenseValidator::class)]);
	}
}

/**
 * The real LicenseValidator with the parts a test does not care about filled
 * in: no offline license file, no log, and a token verifier that trusts $keys
 * (licenseTestKeyring() by default).
 */
function licenseValidatorWith(
	Config $config,
	CacheManager $cache,
	HttpClientInterface $http,
	?LicenseKeyring $keys = null,
	?OfflineLicenseValidator $offline = null,
): LicenseValidator {
	if (!$offline instanceof OfflineLicenseValidator) {
		$offline = test()->createStub(OfflineLicenseValidator::class);
		$offline->method('validate')->willReturn(null);
		$offline->method('hasOfflineLicense')->willReturn(false);
	}

	$loggerFactory = test()->createStub(LoggerFactory::class);
	$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

	return new LicenseValidator(
		$config,
		$cache,
		$http,
		$offline,
		$loggerFactory,
		new LicenseTokenVerifier($keys ?? licenseTestKeyring()),
	);
}

/**
 * Make Version report $version, released on $date, with a valid signature,
 * and return what it held before, for restoreTotalCmsVersion().
 *
 * Version keeps what it read in static properties for the life of the
 * process, so a test that compares against the running version must set it:
 * version.json changes with every release, and another test in the same
 * worker can leave the cache holding "unknown" with no date. Either one turns
 * a version or updates check into a pass.
 *
 * Pass $date null for data with no date and no signature, as a bare
 * `['version' => ...]` reads.
 *
 * @return array{data:mixed, valid:mixed}
 */
function pinTotalCmsVersion(string $version, ?string $date = '2026-01-15'): array
{
	$data  = new ReflectionProperty(Version::class, 'data');
	$valid = new ReflectionProperty(Version::class, 'valid');
	$saved = ['data' => $data->getValue(), 'valid' => $valid->getValue()];

	$data->setValue(null, $date === null ? ['version' => $version] : [
		'version'   => $version,
		'build'     => 'test',
		'date'      => $date,
		'signature' => Version::generateSignature($version, $date),
	]);
	$valid->setValue(null, null);

	return $saved;
}

/** @param array{data:mixed, valid:mixed} $saved what pinTotalCmsVersion() returned */
function restoreTotalCmsVersion(array $saved): void
{
	(new ReflectionProperty(Version::class, 'data'))->setValue(null, $saved['data']);
	(new ReflectionProperty(Version::class, 'valid'))->setValue(null, $saved['valid']);
}

/**
 * Put a menu on the site the way somebody would have built it: a schema with
 * media fields, a secret and a card, a collection with access settings, and
 * one drink with its pictures.
 */
function buildShareMenu(PackageInstaller $installer, string $photo, string $id): void
{
	$schema               = packageMediaSchema($id);
	$schema['properties'] += [
		'apikey' => ['type' => 'string', 'field' => 'secret', 'label' => 'API key'],
		'badge'  => ['$ref' => 'https://www.totalcms.co/schemas/properties/card.json', 'field' => 'card', 'schemaref' => "https://www.totalcms.co/schemas/{$id}-badge.json"],
	];
	$schema['inheritFrom'] = ["{$id}-base"];

	$badge               = packageSchema("{$id}-badge");
	$badge['properties'] = [
		'label' => ['type' => 'string', 'field' => 'text', 'label' => 'Label'],
		'token' => ['type' => 'string', 'field' => 'secret', 'label' => 'Token'],
		'icon'  => ['$ref' => 'https://www.totalcms.co/schemas/properties/image.json', 'field' => 'image', 'label' => 'Icon'],
	];
	$base                        = packageSchema("{$id}-base");
	$base['properties']['origin'] = ['type' => 'string', 'field' => 'text', 'label' => 'Origin'];

	$zip = jumpStartPackage([
		'schemas'     => [$base, $badge, $schema],
		'collections' => ['custom' => [packageCollection($id, $id) + ['url' => "/{$id}/{id}", 'groups' => ['staff'], 'publicOperations' => ['read', 'create']]]],
		'objects'     => [[
			'collection' => $id,
			'id'         => 'latte',
			'data'       => ['id' => 'latte', 'title' => 'Latte', 'origin' => 'Italy', 'apikey' => 'top-secret', 'badge' => ['label' => 'Gold', 'token' => 'card-secret']],
		]],
		'files' => [
			['collection' => $id, 'id' => 'latte', 'property' => 'image', 'file' => 'files/latte.jpg', 'meta' => ['alt' => 'A latte', 'credit' => ['author' => 'Nadin']]],
			['collection' => $id, 'id' => 'latte', 'property' => 'gallery', 'file' => 'files/one.jpg'],
			['collection' => $id, 'id' => 'latte', 'property' => 'gallery', 'file' => 'files/two.jpg', 'meta' => ['alt' => 'Second']],
			['collection' => $id, 'id' => 'latte', 'property' => 'depot', 'file' => 'files/allergens.txt', 'folder' => 'guides'],
			['collection' => $id, 'id' => 'latte', 'property' => 'badge', 'file' => 'files/icon.jpg', 'child' => 'icon'],
		],
	], ['name' => 'Menu'], [
		'files/latte.jpg'     => $photo,
		'files/one.jpg'       => $photo,
		'files/two.jpg'       => $photo,
		'files/allergens.txt' => 'Milk',
		'files/icon.jpg'      => $photo,
	]);

	// The collection arrives open to public writing, which is the installer's to allow.
	$result = $installer->install($zip, '', ImportTrust::Code);
	if (!$result->succeeded()) {
		throw new RuntimeException('The fixture did not install: ' . json_encode($result->import->data['errors'] ?? []));
	}
}

/** @return array{manifest: array<string,mixed>, jumpstart: array<string,mixed>, names: list<string>} */
function readShare(string $zipPath): array
{
	$zip = new ZipArchive();
	$zip->open($zipPath);
	$names = [];
	for ($i = 0; $i < $zip->numFiles; $i++) {
		$names[] = (string)$zip->getNameIndex($i);
	}
	sort($names);
	$read = [
		'manifest'  => json_decode((string)$zip->getFromName('manifest.json'), true),
		'jumpstart' => json_decode((string)$zip->getFromName('jumpstart.json'), true),
		'names'     => $names,
	];
	$zip->close();

	return $read;
}

/** The token of the file waiting on a review page (Packages, JumpStart). */
function stagedToken(string $html): string
{
	preg_match('/name="token" value="([0-9a-f]{32})"/', $html, $m);

	return $m[1] ?? '';
}

/**
 * The decoded JSON body of a test response.
 *
 * @return array<string,mixed>
 */
function responseJson(ResponseInterface|TestResponse $response): array
{
	return (array)json_decode((string)$response->getBody(), true);
}

const ENGAGEMENT_PRODUCT_UPDATED = '2020-01-02T03:04:05+00:00';

/**
 * A site with something to rate and comment on, for the engagement tests:
 * `products` (schema `product`) has a `rating` property, a `reviews` field
 * kept from `product-reviews` on a scale of 5, and a `comments` field kept from
 * `product-comments`. `p1` and `p2` are published, `hidden` is a draft; all
 * three were last updated on ENGAGEMENT_PRODUCT_UPDATED. `other-reviews` is
 * a reviews collection no field names. `articles` (schema `article`) has
 * `likes`, a `like` field kept from `article-likes`, and `stars`, a `rating`
 * field kept from `article-stars` on a scale of 5; `a1` is its one object.
 *
 * Built once per worker and copied back for each test (see bootKeptSite());
 * the admin is signed in when it returns. Every engagement test file starts
 * from this one site, so the name is shared between them on purpose.
 */
function bootEngagementSite(): void
{
	$build = bootKeptSite('engagement');
	signInAs(test()->keptApp, 'admin-user-test-com', 'auth');

	// The per-IP limits count across the tests of a worker (the cache is the
	// worker's), so they are off here; the tests of the limits set their own.
	$config             = test()->keptApp->getContainer()->get(Config::class);
	$config->rateLimits = ['ratings' => ['max' => 0], 'comments' => ['max' => 0]] + $config->rateLimits;

	if (!$build) {
		return;
	}

	foreach (['product-reviews' => 'reviews', 'other-reviews' => 'reviews', 'product-comments' => 'comments', 'article-likes' => 'reviews', 'article-stars' => 'reviews'] as $id => $schema) {
		TotalCMS\Slim\Pest\postJson('/api/collections', ['id' => $id, 'schema' => $schema])->assertOk();
	}

	TotalCMS\Slim\Pest\postJson('/api/schemas', [
		'id'          => 'product',
		'description' => 'Things members rate and comment on',
		'properties'  => [
			'id'       => ['$ref' => 'https://www.totalcms.co/schemas/properties/slug.json', 'label' => 'ID', 'help' => 'Slug', 'field' => 'id'],
			'title'    => ['type' => 'string', 'label' => 'Title', 'help' => 'Name', 'field' => 'text'],
			'draft'    => ['type' => 'boolean', 'label' => 'Draft', 'help' => 'Not yet public', 'field' => 'toggle', 'default' => false],
			'locked'   => ['type' => 'boolean', 'label' => 'Locked', 'help' => 'No more comments', 'field' => 'toggle', 'default' => false],
			'updated'  => ['$ref' => 'https://www.totalcms.co/schemas/properties/date.json', 'label' => 'Updated', 'help' => 'When the product last changed', 'field' => 'datetime', 'settings' => ['onUpdate' => true]],
			'rating'   => ['$ref' => 'https://www.totalcms.co/schemas/properties/rating.json', 'label' => 'Rating', 'help' => 'Kept from the reviews', 'field' => 'reviews', 'settings' => ['max' => 5, 'reviews' => 'product-reviews']],
			'comments' => ['$ref' => 'https://www.totalcms.co/schemas/properties/comments.json', 'label' => 'Comments', 'help' => 'Kept from the comments', 'field' => 'comments', 'settings' => ['collection' => 'product-comments']],
		],
		'required' => ['id'],
		'index'    => ['id', 'title', 'draft', 'updated', 'rating', 'comments'],
	])->assertOk();
	TotalCMS\Slim\Pest\postJson('/api/collections', ['id' => 'products', 'schema' => 'product'])->assertOk();

	// The two fields that take a value and nothing else: a like, whose scale
	// is always one, and a rating, which is stars without words.
	TotalCMS\Slim\Pest\postJson('/api/schemas', [
		'id'          => 'article',
		'description' => 'Things members like and rate',
		'properties'  => [
			'id'    => ['$ref' => 'https://www.totalcms.co/schemas/properties/slug.json', 'label' => 'ID', 'help' => 'Slug', 'field' => 'id'],
			'title' => ['type' => 'string', 'label' => 'Title', 'help' => 'Name', 'field' => 'text'],
			'likes' => ['$ref' => 'https://www.totalcms.co/schemas/properties/rating.json', 'label' => 'Likes', 'help' => 'Kept from the likes', 'field' => 'like', 'settings' => ['reviews' => 'article-likes']],
			'stars' => ['$ref' => 'https://www.totalcms.co/schemas/properties/rating.json', 'label' => 'Stars', 'help' => 'Kept from the ratings', 'field' => 'rating', 'settings' => ['max' => 5, 'reviews' => 'article-stars']],
		],
		'required' => ['id'],
		'index'    => ['id', 'title', 'likes', 'stars'],
	])->assertOk();
	TotalCMS\Slim\Pest\postJson('/api/collections', ['id' => 'articles', 'schema' => 'article'])->assertOk();

	// Saved with a date in the past, so a test can tell a save that moved
	// `updated` from one that left it alone.
	$saver = test()->keptApp->getContainer()->get(ObjectSaver::class);
	foreach (['p1' => ['title' => 'Pro Pack'], 'p2' => ['title' => 'Starter Pack'], 'hidden' => ['title' => 'Not out yet', 'draft' => true]] as $id => $fields) {
		$saver->saveObject('products', ['id' => $id, 'updated' => ENGAGEMENT_PRODUCT_UPDATED] + $fields, preserveDates: true);
	}
	$saver->saveObject('articles', ['id' => 'a1', 'title' => 'First Post']);

	keepSite('engagement');
}

/** A service of the engagement site's container. */
function engagementService(string $class): mixed
{
	return test()->keptApp->getContainer()->get($class);
}

/**
 * Store a review or comment on the engagement site the way the routes do: as
 * the system, which is the only actor that may set who wrote it and what it
 * is about. Returns the stored object.
 *
 * @param array<string,mixed> $fields
 *
 * @return array<string,mixed>
 */
function seedEngagement(string $collection, array $fields): array
{
	$c = test()->keptApp->getContainer();

	return $c->get(ActorContext::class)
		->runAs(Actor::system(), fn () => $c->get(ObjectSaver::class)->saveObject($collection, $fields, preserveDates: true))
		->toArray();
}

/**
 * The stored file of an object on the test site, or null when there is none.
 *
 * @return array<string,mixed>|null
 */
function storedObject(string $collection, string $id): ?array
{
	$file = cmsDataDir() . "{$collection}/{$id}.json";

	return is_file($file) ? (array)json_decode((string)file_get_contents($file), true) : null;
}

/**
 * A review on the engagement site, stored as the routes store one. $fields
 * overrides: `target` (a product id, default p1), `user`, `value`, `status`
 * and any field of the reviews schema.
 *
 * @param array<string,mixed> $fields
 *
 * @return array<string,mixed>
 */
function seedReview(string $id, array $fields = []): array
{
	$target = (string)($fields['target'] ?? 'p1');
	$user   = (string)($fields['user'] ?? 'blogger-user-test-com');
	unset($fields['target'], $fields['user']);

	return seedEngagement('product-reviews', $fields + [
		'id'               => $id,
		'targetCollection' => 'products',
		'targetId'         => $target,
		'userCollection'   => 'auth',
		'userId'           => $user,
		'name'             => 'A Member',
		'value'            => 5,
		'status'           => 'approved',
	]);
}

/** The stored review of a member on a product of the engagement site, or null. */
function memberReview(string $product = 'p1', string $user = 'editor-user-test-com'): ?array
{
	return storedObject('product-reviews', ReviewId::derive('products', $product, 'auth', $user));
}

/**
 * A member's own review of a product, stored under the id the routes give
 * it, so it is the one `mine` finds.
 *
 * @param array<string,mixed> $fields as for seedReview()
 *
 * @return array<string,mixed>
 */
function seedMemberReview(array $fields = [], string $user = 'editor-user-test-com'): array
{
	return seedReview(ReviewId::derive('products', (string)($fields['target'] ?? 'p1'), 'auth', $user), ['user' => $user] + $fields);
}

/**
 * A comment on the engagement site, stored as the routes store one.
 *
 * @param array<string,mixed> $fields
 *
 * @return array<string,mixed>
 */
function seedComment(string $id, array $fields = []): array
{
	$target = (string)($fields['target'] ?? 'p1');
	unset($fields['target']);

	return seedEngagement('product-comments', $fields + [
		'id'               => $id,
		'targetCollection' => 'products',
		'targetId'         => $target,
		'name'             => 'A Visitor',
		'body'             => 'Nice.',
		'status'           => 'approved',
	]);
}

/**
 * The rating aggregate stored on a product of the engagement site.
 *
 * @return array<string,mixed>
 */
function productRating(string $id): array
{
	return (array)(storedObject('products', $id)['rating'] ?? []);
}

/**
 * The comments aggregate stored on a product of the engagement site.
 *
 * @return array<string,mixed>
 */
function productComments(string $id): array
{
	return (array)(storedObject('products', $id)['comments'] ?? []);
}

/**
 * Make the engagement site write its Twig log into the list this returns,
 * as "level: message". Call before the first `cms.rating` / `cms.comments`
 * helper of the test is used.
 *
 * @return ArrayObject<int,string>
 */
function recordTwigLog(): ArrayObject
{
	$records = new ArrayObject();
	$logger  = new class ($records) extends Psr\Log\AbstractLogger {
		/** @param ArrayObject<int,string> $records */
		public function __construct(private readonly ArrayObject $records)
		{
		}

		public function log($level, string|Stringable $message, array $context = []): void
		{
			$this->records->append($level . ': ' . $message);
		}
	};

	test()->keptApp->getContainer()->set(LoggerFactory::class, new class ($logger) extends LoggerFactory {
		public function __construct(private readonly LoggerInterface $recording)
		{
		}

		public function channelLogger(LogChannel $channel, ?Level $level = null): LoggerInterface
		{
			return $channel === LogChannel::Twig ? $this->recording : new NullLogger();
		}
	});

	return $records;
}

/** The engagement site on an edition that has no ratings. */
function withoutRatingsEdition(): void
{
	$editions = test()->createStub(EditionFeatureService::class);
	$editions->method('can')->willReturnCallback(static fn (EditionFeature $feature): bool => $feature !== EditionFeature::RATINGS);
	test()->keptApp->getContainer()->set(EditionFeatureService::class, $editions);
}

/** The `error.message` of a JSON answer, or '' when it has none. */
function engagementError(mixed $response): string
{
	return (string)(responseJson($response)['error']['message'] ?? '');
}

/** Change fields of a product of the engagement site, as the site. */
function changeProduct(string $id, array $fields): void
{
	asTheSite(static function () use ($id, $fields): void {
		$stored = engagementService(ObjectFetcher::class)->fetchObject('products', $id)->toArray();
		engagementService(ObjectUpdater::class)->updateObject('products', $id, $fields + $stored);
	});
}

/** Run $fn as the site itself, on the engagement site. */
function asTheSite(Closure $fn): mixed
{
	return engagementService(ActorContext::class)->runAs(Actor::system(), $fn);
}

/** Sign a member of the default auth collection in on the engagement site. */
function signInMember(string $userId = 'editor-user-test-com'): void
{
	signInAs(test()->keptApp, $userId, '');

	// As the start of a request does, so a helper called outside one (a Twig
	// adapter) sees the member too.
	$c = test()->keptApp->getContainer();
	$c->get(ActorContext::class)->reset($c->get(ActorResolver::class)->fromSession(...));
}

/** Nobody is signed in on the engagement site, and signing in is required. */
function signOutOfEngagementSite(): void
{
	$c       = test()->keptApp->getContainer();
	$session = $c->get(PhpSession::class);
	if (!$session->isStarted()) {
		$session->start();
	}
	$session->delete(SessionKeys::AUTH_USER);
	$session->delete(SessionKeys::AUTH_COLLECTION);
	// Written out, because the next request opens the session again from
	// what was last saved: the requests that built the site saved the admin.
	$session->save();
	$c->get(ActorContext::class)->reset();
}

/**
 * Change the settings of the engagement site's rating or comments field,
 * for the `products` collection.
 *
 * @param array<string,mixed> $settings
 */
function engagementFieldSettings(string $property, array $settings): void
{
	$defaults = ['rating' => ['max' => 5, 'reviews' => 'product-reviews'], 'comments' => ['collection' => 'product-comments']];

	engagementService(CollectionSaver::class)->patchCollection('products', [
		'properties' => [$property => ['field' => $property, 'settings' => $settings + $defaults[$property]]],
	]);
}

/** Set the status of a stored review or comment, as a moderator's save would. Call inside asTheSite(). */
function seedEngagementStatus(string $collection, string $id, string $status): void
{
	engagementService(ObjectUpdater::class)
		->updateObject($collection, $id, ['status' => $status] + (array)storedObject($collection, $id));
}
