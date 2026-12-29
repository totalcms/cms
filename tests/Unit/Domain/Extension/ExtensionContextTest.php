<?php

use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use TotalCMS\Domain\Automation\Service\AutomationQueue;
use TotalCMS\Domain\Extension\Data\AdminNavItem;
use TotalCMS\Domain\Extension\Data\DashboardWidget;
use TotalCMS\Domain\Extension\Data\ExtensionManifest;
use TotalCMS\Domain\Extension\ExtensionContext;
use TotalCMS\Domain\Extension\Service\ExtensionSettingsManager;
use TotalCMS\Domain\License\Data\Edition;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\Schema\Repository\SchemaRepository;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Domain\Storage\StorageFilesystemAdapter;
use Twig\TwigFilter;
use Twig\TwigFunction;

function createTestContext(string $extensionPath = '/path/to/extension'): ExtensionContext
{
	$manifest = ExtensionManifest::fromArray([
		'id'      => 'test-vendor/test-ext',
		'name'    => 'Test Extension',
		'version' => '1.0.0',
	]);

	$container = test()->createStub(ContainerInterface::class);
	$storage   = test()->createStub(StorageFilesystemAdapter::class);
	$storage->method('fileExists')->willReturn(false);
	$settings = new ExtensionSettingsManager($storage);

	return new ExtensionContext($manifest, $extensionPath, $container, $settings, new NullLogger());
}

describe('ExtensionContext', function (): void {
	test('exposes extension identity', function (): void {
		$ctx = createTestContext();

		expect($ctx->extensionId())->toBe('test-vendor/test-ext');
		expect($ctx->extensionPath())->toBe('/path/to/extension');
		expect($ctx->manifest()->name)->toBe('Test Extension');
	});

	test('registers and retrieves Twig functions', function (): void {
		$ctx = createTestContext();
		$fn  = new TwigFunction('test_func', fn (): string => 'hello');

		$ctx->addTwigFunction($fn);

		expect($ctx->getRegisteredTwigFunctions())->toHaveCount(1);
		expect($ctx->getRegisteredTwigFunctions()[0]->getName())->toBe('test_func');
	});

	test('registers and retrieves Twig filters', function (): void {
		$ctx    = createTestContext();
		$filter = new TwigFilter('test_filter', fn (string $v): string => $v);

		$ctx->addTwigFilter($filter);

		expect($ctx->getRegisteredTwigFilters())->toHaveCount(1);
		expect($ctx->getRegisteredTwigFilters()[0]->getName())->toBe('test_filter');
	});

	test('registers and retrieves Twig globals', function (): void {
		$ctx = createTestContext();

		$ctx->addTwigGlobal('testVar', 'testValue');

		expect($ctx->getRegisteredTwigGlobals())->toBe(['testVar' => 'testValue']);
	});

	test('registers and retrieves commands', function (): void {
		$ctx = createTestContext();
		$cmd = new Command('test:cmd');

		$ctx->addCommand($cmd);

		expect($ctx->getRegisteredCommands())->toHaveCount(1);
		expect($ctx->getRegisteredCommands()[0]->getName())->toBe('test:cmd');
	});

	test('registers and retrieves routes', function (): void {
		$ctx    = createTestContext();
		$called = false;

		$ctx->addRoutes(function () use (&$called): void {
			$called = true;
		});

		$routes = $ctx->getRegisteredRoutes();
		expect($routes)->toHaveCount(1);

		$routes[0]();
		expect($called)->toBeTrue();
	});

	test('registers and retrieves admin nav items', function (): void {
		$ctx  = createTestContext();
		$item = new AdminNavItem(label: 'Test', icon: 'test', url: '/test');

		$ctx->addAdminNavItem($item);

		expect($ctx->getRegisteredAdminNavItems())->toHaveCount(1);
		expect($ctx->getRegisteredAdminNavItems()[0]->label)->toBe('Test');
	});

	test('registers and retrieves dashboard widgets', function (): void {
		$ctx    = createTestContext();
		$widget = new DashboardWidget(id: 'test-widget', label: 'Test', template: 'test.twig');

		$ctx->addDashboardWidget($widget);

		expect($ctx->getRegisteredDashboardWidgets())->toHaveCount(1);
		expect($ctx->getRegisteredDashboardWidgets()[0]->id)->toBe('test-widget');
	});

	test('registers and retrieves field types', function (): void {
		$ctx = createTestContext();

		$ctx->addFieldType('myfield', 'App\\Fields\\MyField');

		expect($ctx->getRegisteredFieldTypes())->toBe(['myfield' => 'App\\Fields\\MyField']);
	});

	test('registers and retrieves event listeners', function (): void {
		$ctx      = createTestContext();
		$listener = fn (array $payload): null => null;

		$ctx->addEventListener('object.created', $listener, 10);

		$listeners = $ctx->getRegisteredEventListeners();
		expect($listeners)->toHaveKey('object.created');
		expect($listeners['object.created'])->toHaveCount(1);
		expect($listeners['object.created'][0][1])->toBe(10);
	});

	test('registers and retrieves container definitions', function (): void {
		$ctx     = createTestContext();
		$factory = fn (): stdClass => new stdClass();

		$ctx->addContainerDefinition('App\\Service', $factory);

		$defs = $ctx->getRegisteredContainerDefinitions();
		expect($defs)->toHaveKey('App\\Service');
	});

	test('registers and retrieves public routes', function (): void {
		$ctx    = createTestContext();
		$called = false;

		$ctx->addPublicRoutes(function () use (&$called): void {
			$called = true;
		});

		$routes = $ctx->getRegisteredPublicRoutes();
		expect($routes)->toHaveCount(1);

		$routes[0]();
		expect($called)->toBeTrue();
	});

	test('registers and retrieves admin routes', function (): void {
		$ctx    = createTestContext();
		$called = false;

		$ctx->addAdminRoutes(function () use (&$called): void {
			$called = true;
		});

		$routes = $ctx->getRegisteredAdminRoutes();
		expect($routes)->toHaveCount(1);

		$routes[0]();
		expect($called)->toBeTrue();
	});

	test('keeps API, public, and admin routes separate', function (): void {
		$ctx = createTestContext();

		$ctx->addRoutes(fn (): null => null);
		$ctx->addRoutes(fn (): null => null);
		$ctx->addPublicRoutes(fn (): null => null);
		$ctx->addAdminRoutes(fn (): null => null);
		$ctx->addAdminRoutes(fn (): null => null);
		$ctx->addAdminRoutes(fn (): null => null);

		expect($ctx->getRegisteredRoutes())->toHaveCount(2);
		expect($ctx->getRegisteredPublicRoutes())->toHaveCount(1);
		expect($ctx->getRegisteredAdminRoutes())->toHaveCount(3);
	});

	test('admin nav item encodes raw SVG icon', function (): void {
		$item = new AdminNavItem(
			label: 'Test',
			icon: '<svg viewBox="0 0 32 32"><circle cx="16" cy="16" r="12" fill="black"/></svg>',
			url: '/admin/ext/test/dashboard',
		);

		expect($item->icon)->toContain('<svg');
		expect($item->label)->toBe('Test');
		expect($item->slug())->toBe('admin/ext/test/dashboard');
	});

	test('admin nav item defaults to empty icon', function (): void {
		$item = new AdminNavItem(label: 'Test');

		expect($item->icon)->toBe('');
	});

	test('detects capabilities from registrations', function (): void {
		$ctx = createTestContext();

		$ctx->addTwigFunction(new TwigFunction('fn', fn (): string => ''));
		$ctx->addCommand(new Command('test:cmd'));
		$ctx->addEventListener('object.created', fn (): null => null);

		$caps = $ctx->getCapabilities();

		expect($caps)->toHaveKey('twig:functions');
		expect($caps)->toHaveKey('cli:commands');
		expect($caps)->toHaveKey('events:listen');
		expect($caps)->not->toHaveKey('twig:filters');
		expect($caps)->not->toHaveKey('routes:api');
		expect($caps)->not->toHaveKey('admin:nav');
		expect($caps)->not->toHaveKey('fields');
	});

	test('detects all capability types', function (): void {
		$ctx = createTestContext();

		$ctx->addTwigFunction(new TwigFunction('fn', fn (): string => ''));
		$ctx->addTwigFilter(new TwigFilter('fl', fn (string $v): string => $v));
		$ctx->addTwigGlobal('g', 'val');
		$ctx->addCommand(new Command('cmd'));
		$ctx->addRoutes(fn (): null => null);
		$ctx->addPublicRoutes(fn (): null => null);
		$ctx->addAdminRoutes(fn (): null => null);
		$ctx->addAdminNavItem(new AdminNavItem(label: 'Nav'));
		$ctx->addDashboardWidget(new DashboardWidget(id: 'w', label: 'W', template: 't'));
		$ctx->addAdminAsset('css', 'style.css');
		$ctx->addEventListener('e', fn (): null => null);
		$ctx->addFieldType('ft', 'FT');
		$ctx->addContainerDefinition('svc', fn (): stdClass => new stdClass());

		$caps = $ctx->getCapabilities();

		expect($caps)->toHaveCount(13);
	});

	test('returns empty capabilities when nothing registered', function (): void {
		$ctx = createTestContext();

		expect($ctx->getCapabilities())->toBe([]);
	});

	test('registers an extension automation in memory', function (): void {
		$ctx = createTestContext();
		$ctx->addAutomation('check-subs', 'Check subscriptions', [['type' => 'schedule', 'cron' => '0 */6 * * *']], fn ($c): null => null);

		$registered = $ctx->getRegisteredAutomations();
		expect($registered)->toHaveCount(1);
		expect($registered[0]->id)->toBe('check-subs');
		expect($registered[0]->label)->toBe('Check subscriptions');
		expect($registered[0]->triggers[0]['cron'])->toBe('0 */6 * * *');
		expect(($registered[0]->handler)('x'))->toBeNull();
	});

	test('addAutomation surfaces the automations capability', function (): void {
		$ctx = createTestContext();
		expect($ctx->getCapabilities())->not->toHaveKey('automations');

		$ctx->addAutomation('a', 'A', [], fn ($c): null => null);
		expect($ctx->getCapabilities())->toHaveKey('automations');
	});

	test('detects schemas capability when schemas directory exists', function (): void {
		$tmpPath = sys_get_temp_dir() . '/tcms-ext-test-' . uniqid();
		mkdir($tmpPath . '/schemas', 0o777, true);

		try {
			$ctx = createTestContext($tmpPath);

			expect($ctx->getCapabilities())->toHaveKey('schemas');
		} finally {
			rmdir($tmpPath . '/schemas');
			rmdir($tmpPath);
		}
	});

	test('does not detect schemas capability when schemas directory missing', function (): void {
		$ctx = createTestContext();

		expect($ctx->getCapabilities())->not->toHaveKey('schemas');
	});

	test('installSchema is blocked below Pro edition', function (): void {
		$schemaSaver = test()->createMock(SchemaSaver::class);
		$schemaSaver->expects(test()->never())->method('saveSchema');

		$schemaRepo = test()->createStub(SchemaRepository::class);
		$schemaRepo->method('schemaExists')->willReturn(false);

		$editionService = test()->createStub(EditionFeatureService::class);
		$editionService->method('getEdition')->willReturn(Edition::LITE);

		$container = test()->createStub(ContainerInterface::class);
		$container->method('has')->willReturnMap([
			[SchemaSaver::class, true],
			[EditionFeatureService::class, true],
		]);
		$container->method('get')->willReturnMap([
			[SchemaSaver::class, $schemaSaver],
			[SchemaRepository::class, $schemaRepo],
			[EditionFeatureService::class, $editionService],
		]);

		$manifest = ExtensionManifest::fromArray(['id' => 'v/x', 'name' => 'X', 'version' => '1.0.0']);
		$storage  = test()->createStub(StorageFilesystemAdapter::class);
		$storage->method('fileExists')->willReturn(false);
		$ctx = new ExtensionContext($manifest, '/tmp', $container, new ExtensionSettingsManager($storage), new NullLogger());

		$ctx->installSchema(['id' => 'demo', 'properties' => []]);
	});

	test('installSchema proceeds at Pro edition', function (): void {
		$schemaSaver = test()->createMock(SchemaSaver::class);
		$schemaSaver->expects(test()->once())->method('saveSchema');

		$schemaRepo = test()->createStub(SchemaRepository::class);
		$schemaRepo->method('schemaExists')->willReturn(false);

		$editionService = test()->createStub(EditionFeatureService::class);
		$editionService->method('getEdition')->willReturn(Edition::PRO);

		$container = test()->createStub(ContainerInterface::class);
		$container->method('has')->willReturnMap([
			[SchemaSaver::class, true],
			[EditionFeatureService::class, true],
		]);
		$container->method('get')->willReturnMap([
			[SchemaSaver::class, $schemaSaver],
			[SchemaRepository::class, $schemaRepo],
			[EditionFeatureService::class, $editionService],
		]);

		$manifest = ExtensionManifest::fromArray(['id' => 'v/x', 'name' => 'X', 'version' => '1.0.0']);
		$storage  = test()->createStub(StorageFilesystemAdapter::class);
		$storage->method('fileExists')->willReturn(false);
		$ctx = new ExtensionContext($manifest, '/tmp', $container, new ExtensionSettingsManager($storage), new NullLogger());

		$ctx->installSchema(['id' => 'demo', 'properties' => []]);
	});

	test('installSchema proceeds when edition service is unavailable', function (): void {
		$schemaSaver = test()->createMock(SchemaSaver::class);
		$schemaSaver->expects(test()->once())->method('saveSchema');

		$schemaRepo = test()->createStub(SchemaRepository::class);
		$schemaRepo->method('schemaExists')->willReturn(false);

		$container = test()->createStub(ContainerInterface::class);
		$container->method('has')->willReturnMap([
			[SchemaSaver::class, true],
			[EditionFeatureService::class, false],
		]);
		$container->method('get')->willReturnMap([
			[SchemaSaver::class, $schemaSaver],
			[SchemaRepository::class, $schemaRepo],
		]);

		$manifest = ExtensionManifest::fromArray(['id' => 'v/x', 'name' => 'X', 'version' => '1.0.0']);
		$storage  = test()->createStub(StorageFilesystemAdapter::class);
		$storage->method('fileExists')->willReturn(false);
		$ctx = new ExtensionContext($manifest, '/tmp', $container, new ExtensionSettingsManager($storage), new NullLogger());

		$ctx->installSchema(['id' => 'demo', 'properties' => []]);
	});

	test('capability labels covers all detectable capabilities', function (): void {
		$labels = ExtensionContext::capabilityLabels();

		expect($labels)->toHaveKey('twig:functions');
		expect($labels)->toHaveKey('twig:filters');
		expect($labels)->toHaveKey('twig:globals');
		expect($labels)->toHaveKey('routes:api');
		expect($labels)->toHaveKey('routes:public');
		expect($labels)->toHaveKey('routes:admin');
		expect($labels)->toHaveKey('cli:commands');
		expect($labels)->toHaveKey('admin:nav');
		expect($labels)->toHaveKey('admin:widgets');
		expect($labels)->toHaveKey('admin:assets');
		expect($labels)->toHaveKey('events:listen');
		expect($labels)->toHaveKey('fields');
		expect($labels)->toHaveKey('schemas');
		expect($labels)->toHaveKey('container');
	});

	test('registers an MCP tool with an outputSchema', function (): void {
		$ctx = createTestContext();

		$ctx->registerMcpTool(
			name: 'acme_search',
			description: 'Search acme inventory.',
			access: 'public',
			handler: fn (string $query): array => ['items' => []],
			inputSchema: ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]],
			outputSchema: ['type' => 'object', 'properties' => ['items' => ['type' => 'array']]],
		);

		$tools = $ctx->getRegisteredMcpTools();
		expect($tools)->toHaveCount(1);
		expect($tools[0]->name)->toBe('acme_search');
		expect($tools[0]->outputSchema)->toBe(['type' => 'object', 'properties' => ['items' => ['type' => 'array']]]);
	});

	test('registers an MCP tool without an outputSchema as null', function (): void {
		$ctx = createTestContext();

		$ctx->registerMcpTool(
			name: 'acme_ping',
			description: 'Ping acme.',
			access: 'public',
			handler: fn (): array => ['ok' => true],
		);

		$tools = $ctx->getRegisteredMcpTools();
		expect($tools)->toHaveCount(1);
		expect($tools[0]->outputSchema)->toBeNull();
	});

	test('starts with empty registrations', function (): void {
		$ctx = createTestContext();

		expect($ctx->getRegisteredTwigFunctions())->toBe([]);
		expect($ctx->getRegisteredTwigFilters())->toBe([]);
		expect($ctx->getRegisteredTwigGlobals())->toBe([]);
		expect($ctx->getRegisteredCommands())->toBe([]);
		expect($ctx->getRegisteredRoutes())->toBe([]);
		expect($ctx->getRegisteredPublicRoutes())->toBe([]);
		expect($ctx->getRegisteredAdminRoutes())->toBe([]);
		expect($ctx->getRegisteredAdminNavItems())->toBe([]);
		expect($ctx->getRegisteredDashboardWidgets())->toBe([]);
		expect($ctx->getRegisteredFieldTypes())->toBe([]);
		expect($ctx->getRegisteredEventListeners())->toBe([]);
		expect($ctx->getRegisteredContainerDefinitions())->toBe([]);
	});
});

describe('ExtensionContext settings', function (): void {
	/**
	 * A context for an extension with a settings schema on disk.
	 *
	 * @param array<string,mixed>|null $saved what the admin saved, or null when the form was never saved
	 */
	function contextWithSettingsSchema(?array $saved, ?string $schemaJson = null): ExtensionContext
	{
		$dir = tcmsTestTempDir('ext-settings');
		mkdir($dir, 0o755, true);
		file_put_contents($dir . '/settings.json', $schemaJson ?? json_encode(['properties' => [
			'width'  => ['type' => 'integer', 'default' => 1600],
			'kid'    => ['type' => 'string', 'default' => 'tcms-2026-a'],
			'secret' => ['type' => 'string'],
		]]));

		$storage = test()->createStub(StorageFilesystemAdapter::class);
		$storage->method('fileExists')->willReturn($saved !== null);
		$storage->method('read')->willReturn((string)json_encode($saved ?? []));

		$manifest = ExtensionManifest::fromArray(['id' => 'test-vendor/test-ext', 'name' => 'Test', 'version' => '1.0.0', 'settings_schema' => 'settings.json']);

		$context = new ExtensionContext($manifest, $dir, test()->createStub(ContainerInterface::class), new ExtensionSettingsManager($storage), new NullLogger());

		// The schema is read once, on the first read of a setting: read it, then
		// take the file away so the test leaves nothing behind.
		$context->settings();
		unlink($dir . '/settings.json');
		rmdir($dir);

		return $context;
	}

	it('reads a setting nobody saved as its default in the settings schema', function (): void {
		$ctx = contextWithSettingsSchema(null);

		expect($ctx->setting('width'))->toBe(1600)
			->and($ctx->setting('kid', 'in-code'))->toBe('tcms-2026-a')
			->and($ctx->settings())->toBe(['width' => 1600, 'kid' => 'tcms-2026-a']);
	});

	it('gives the saved value over the schema default, and the caller\'s default last', function (): void {
		$ctx = contextWithSettingsSchema(['width' => 800]);

		expect($ctx->setting('width'))->toBe(800)
			->and($ctx->setting('kid'))->toBe('tcms-2026-a')
			->and($ctx->setting('secret', 'fallback'))->toBe('fallback')
			->and($ctx->setting('unknown'))->toBeNull()
			->and($ctx->settings())->toBe(['width' => 800, 'kid' => 'tcms-2026-a']);
	});

	it('keeps a value the admin saved as empty', function (): void {
		expect(contextWithSettingsSchema(['kid' => ''])->setting('kid'))->toBe('');
	});

	it('has no defaults when the schema cannot be read', function (): void {
		expect(contextWithSettingsSchema(null, '{not json')->settings())->toBe([])
			->and(createTestContext()->setting('width', 5))->toBe(5);
	});
});

describe('ExtensionContext::queueAutomation', function (): void {
	it('queues a run of the extension\'s own automation under its full id', function (): void {
		$files     = test()->createMock(StorageAdapterInterface::class);
		$written   = [];
		$files->expects(test()->once())->method('write')->willReturnCallback(function (string $path, string $json) use (&$written): bool {
			$written = json_decode($json, true);

			return true;
		});
		$container = test()->createStub(ContainerInterface::class);
		$container->method('get')->willReturn(new AutomationQueue($files));

		$manifest = ExtensionManifest::fromArray(['id' => 'test-vendor/test-ext', 'name' => 'Test', 'version' => '1.0.0']);
		$ctx      = new ExtensionContext($manifest, '/tmp', $container, new ExtensionSettingsManager(test()->createStub(StorageFilesystemAdapter::class)), new NullLogger());
		$ctx->addAutomation('capture', 'Capture', [], fn (): null => null);

		$runId = $ctx->queueAutomation('capture', ['attempt' => 2], ['collection' => 'pages']);

		expect($written)->toMatchArray([
			'runId'   => $runId,
			'id'      => 'test-vendor/test-ext:capture',
			'trigger' => ['type' => 'queued'],
			'args'    => ['attempt' => 2],
			'event'   => ['collection' => 'pages'],
		]);
	});

	it('refuses an automation the extension did not register', function (): void {
		expect(fn () => createTestContext()->queueAutomation('nope'))->toThrow(InvalidArgumentException::class, "has no automation 'nope'");
	});
});
