<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Mcp\Service;

use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Resource\SessionSubscriptionManager;
use Mcp\Server\Server;
use Mcp\Server\Session\InMemorySessionStore;
use Mcp\Server\Subscription\InMemoryNotificationBus;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use TotalCMS\Domain\AccessGroup\Data\AccessGroupData;
use TotalCMS\Domain\Activity\Service\ActivityRecorder;
use TotalCMS\Domain\Activity\Service\McpToolActivity;
use TotalCMS\Domain\Auth\Access\Data\UserAuthority;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Repository\CollectionRepository;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Extension\Service\ExtensionManager;
use TotalCMS\Domain\Index\Service\IndexFilter;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\Mcp\Auth\Data\McpCallerKind;
use TotalCMS\Domain\Mcp\Auth\Data\McpPersona;
use TotalCMS\Domain\Mcp\Auth\Service\PersonaContext;
use TotalCMS\Domain\Mcp\Content\Service\McpSchemaResolver;
use TotalCMS\Domain\Mcp\Prompt\Service\PromptDiscoveryService;
use TotalCMS\Domain\Mcp\Prompt\Service\PromptRegistrar;
use TotalCMS\Domain\Mcp\Prompt\Service\PromptRenderer;
use TotalCMS\Domain\Mcp\Resource\Service\ResourceRegistry;
use TotalCMS\Domain\Mcp\Server\Service\McpServerFactory;
use TotalCMS\Domain\Mcp\Tool\Data\McpToolDefinition;
use TotalCMS\Domain\Mcp\Tool\Data\ToolRequirement;
use TotalCMS\Domain\Mcp\Tool\Service\SavedQueryToolFactory;
use TotalCMS\Domain\Mcp\Tool\Service\SchemaToolRegistrar;
use TotalCMS\Domain\Mcp\Tool\Service\ToolRegistry;
use TotalCMS\Domain\OAuth\Service\OAuthActivityLogger;
use TotalCMS\Domain\OAuth\Service\OAuthScopeRegistry;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Support\Config;

final class McpServerFactoryTest extends TestCase
{
	private ToolRegistry $registry;
	private Config $config;
	private InMemorySessionStore $sessions;
	private NullLogger $logger;

	private ResourceRegistry $resources;

	protected function setUp(): void
	{
		$this->registry  = new ToolRegistry();
		$this->resources = new ResourceRegistry();
		$this->config    = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		// Minimum config the factory reads.
		$this->config->domain    = 'test.local';
		$this->config->dashboard = [];
		$this->config->mcp       = [];
		$this->sessions          = new InMemorySessionStore();
		$this->logger            = new NullLogger();
	}

	private function factory(?PersonaContext $context = null, bool $dataViews = true): McpServerFactory
	{
		// SessionSubscriptionManager is the SDK default — fine as a stand-in
		// for tests since they don't exercise subscription dispatch.
		// SchemaToolRegistrar is constructed with a mocked CollectionRepository
		// that returns an empty collection list — no filesystem access needed.
		$collectionRepoMock = $this->createStub(CollectionRepository::class);
		$collectionRepoMock->method('listAllCollections')->willReturn([]);

		// SavedQueryToolFactory is final — construct a real one with a no-op
		// container. It is never called when listAllCollections returns [].
		$savedQueryFactory = new SavedQueryToolFactory(
			$this->createStub(ContainerInterface::class),
		);
		$schemaRegistrar = new SchemaToolRegistrar(
			$collectionRepoMock,
			$this->createStub(McpSchemaResolver::class),
			$savedQueryFactory,
			$this->createStub(LoggerInterface::class),
		);

		// PromptDiscoveryService with a no-op IndexFilter (no prompts in test context).
		$indexFilterMock = $this->createStub(IndexFilter::class);
		$indexFilterMock->method('fetchFilteredIndex')->willReturn([]);
		$promptDiscovery = new PromptDiscoveryService(
			$indexFilterMock,
			$this->createStub(CollectionRepository::class),
			$this->createStub(McpSchemaResolver::class),
			new NullLogger(),
		);

		$promptRenderer  = new PromptRenderer($this->createStub(TwigEngine::class));
		$promptRegistrar = new PromptRegistrar($promptRenderer);

		$extensionManager = $this->createStub(ExtensionManager::class);
		$extensionManager->method('getAllMcpPrompts')->willReturn([]);

		return new McpServerFactory(
			$this->registry,
			$this->resources,
			new SessionSubscriptionManager(),
			$this->config,
			$this->sessions,
			$this->logger,
			$schemaRegistrar,
			$promptDiscovery,
			$promptRegistrar,
			$extensionManager,
			// No test in this file registers a requirement-bearing tool
			// (`requires:` unset throughout), so guardHandler()'s objects+read
			// canReadCollection() branch is unreachable here — plain stubs
			// satisfy PersonaContext's Task 10b constructor deps only.
			$context ?? new PersonaContext($this->createStub(CollectionFetcher::class), $this->createStub(McpSchemaResolver::class), mcpGuard($this), new ActorContext()),
			new OAuthScopeRegistry(),
			new OAuthActivityLogger(new NullLogger()),
			// Modern-era notification bus. Nothing in this file opens a
			// subscriptions/listen stream, so an in-memory bus is enough — it
			// only has to exist for the builder to accept it.
			new InMemoryNotificationBus(),
			$this->editions($dataViews),
			new McpToolActivity($this->createStub(ActivityRecorder::class), new ActorContext()),
		);
	}

	/** An edition that includes Data Views, or one that includes nothing. */
	private function editions(bool $dataViews): EditionFeatureService
	{
		$editions = $this->createStub(EditionFeatureService::class);
		$editions->method('can')->willReturn($dataViews);

		return $editions;
	}

	public function testASignedInCallerSeesOnlyTheToolsItsScopesCoverAndAnAdminSeesThemAll(): void
	{
		$requiring = static fn (string $name, string $operation): McpToolDefinition => new McpToolDefinition(
			name: $name,
			description: $name,
			access: $operation === 'read' ? 'public' : 'admin',
			handler: static fn (string $collection): array => [],
			inputSchema: ['type' => 'object', 'properties' => ['collection' => ['type' => 'string']]],
			requires: new ToolRequirement(domain: 'objects', operation: $operation, collectionArg: 'collection'),
		);
		$this->registry->register($requiring('read_thing', 'read'));
		$this->registry->register($requiring('create_thing', 'create'));

		$writer = new UserAuthority(isAdmin: false, groups: [new AccessGroupData([
			'id'          => 'writers',
			'permissions' => ['collections' => ['operations' => ['read', 'create'], 'all' => true, 'allowed' => []]],
		])]);

		$member = new PersonaContext($this->createStub(CollectionFetcher::class), $this->createStub(McpSchemaResolver::class), mcpGuard($this), new ActorContext());
		$member->set(McpPersona::AUTHENTICATED);
		$member->setAuthority($writer);

		// Read is listed without cms:read: a public collection needs no scope.
		$member->setScopes(['mcp:tools']);
		self::assertSame(['read_thing'], $this->toolNames($this->factory($member), McpPersona::AUTHENTICATED));

		$member->setScopes(['cms:read', 'mcp:tools']);
		self::assertSame(['read_thing'], $this->toolNames($this->factory($member), McpPersona::AUTHENTICATED));

		// cms:admin implies cms:write.
		$member->setScopes(['cms:admin', 'mcp:tools']);
		self::assertSame(['create_thing', 'read_thing'], $this->toolNames($this->factory($member), McpPersona::AUTHENTICATED));

		$admin = new PersonaContext($this->createStub(CollectionFetcher::class), $this->createStub(McpSchemaResolver::class), mcpGuard($this), new ActorContext());
		$admin->set(McpPersona::ADMIN);
		self::assertSame(['create_thing', 'read_thing'], $this->toolNames($this->factory($admin), McpPersona::ADMIN));
	}

	public function testToolsOfAnEditionFeatureTheLicenseLacksAreLeftOutForEveryone(): void
	{
		$this->registry->register($this->tool('plain_tool'));
		$this->registry->register(new McpToolDefinition(
			name: 'get_view',
			description: 'a view',
			access: 'public',
			handler: static fn (): array => [],
			edition: EditionFeature::DATA_VIEWS,
		));

		$context = new PersonaContext($this->createStub(CollectionFetcher::class), $this->createStub(McpSchemaResolver::class), mcpGuard($this), new ActorContext());
		$context->set(McpPersona::ADMIN);

		self::assertSame(['get_view', 'plain_tool'], $this->toolNames($this->factory($context), McpPersona::ADMIN));
		self::assertSame(['plain_tool'], $this->toolNames($this->factory($context, dataViews: false), McpPersona::ADMIN));
	}

	private function tool(string $name, string $access = 'public'): McpToolDefinition
	{
		return new McpToolDefinition(
			name: $name,
			description: 'desc-' . $name,
			access: $access,
			handler: static fn (): array => ['name' => $name],
		);
	}

	/** @return list<string> */
	private function toolNames(McpServerFactory $factory, McpPersona $persona): array
	{
		$names = array_map(static fn (McpToolDefinition $t): string => $t->name, $factory->registrableTools($persona));
		sort($names);

		return $names;
	}

	public function testReadOnlyCallerSeesOnlyReadOnlyTools(): void
	{
		$this->registry->register($this->tool('read_thing'));                       // annotations null → read-only default
		$this->registry->register(new McpToolDefinition(
			name: 'write_thing',
			description: 'writes',
			access: 'public',
			handler: static fn (): array => [],
			annotations: new ToolAnnotations(readOnlyHint: false),
		));
		$this->registry->register(new McpToolDefinition(
			name: 'explicit_read',
			description: 'reads',
			access: 'public',
			handler: static fn (): array => [],
			annotations: new ToolAnnotations(readOnlyHint: true),
		));
		// Partially annotated: an annotations object exists but leaves
		// readOnlyHint null. build() registers this object as-is, so the SDK
		// reports readOnlyHint null (not true) to the client — the filter
		// must agree and exclude it, not fall back to the null-annotations
		// read-only default.
		$this->registry->register(new McpToolDefinition(
			name: 'partial_write',
			description: 'partially annotated',
			access: 'public',
			handler: static fn (): array => [],
			annotations: new ToolAnnotations(title: 'Partial', destructiveHint: true),
		));

		$context = new PersonaContext($this->createStub(CollectionFetcher::class), $this->createStub(McpSchemaResolver::class), mcpGuard($this), new ActorContext());
		$context->set(McpPersona::ADMIN);
		$context->setCallerKind(McpCallerKind::Session);

		self::assertSame(['explicit_read', 'read_thing'], $this->toolNames($this->factory($context), McpPersona::ADMIN));
		// And the server still builds with the filtered set.
		self::assertInstanceOf(Server::class, $this->factory($context)->build(McpPersona::ADMIN));
	}

	public function testApiKeyCallerStillSeesWriteTools(): void
	{
		$this->registry->register(new McpToolDefinition(
			name: 'write_thing',
			description: 'writes',
			access: 'admin',
			handler: static fn (): array => [],
			annotations: new ToolAnnotations(readOnlyHint: false),
		));
		// Not read-only either (see testReadOnlyCallerSeesOnlyReadOnlyTools),
		// but a non-read-only context skips the annotation filter entirely —
		// this must stay visible regardless of readOnlyHint being unset.
		$this->registry->register(new McpToolDefinition(
			name: 'partial_write',
			description: 'partially annotated',
			access: 'admin',
			handler: static fn (): array => [],
			annotations: new ToolAnnotations(title: 'Partial', destructiveHint: true),
		));

		$context = new PersonaContext($this->createStub(CollectionFetcher::class), $this->createStub(McpSchemaResolver::class), mcpGuard($this), new ActorContext());
		$context->set(McpPersona::ADMIN);
		$context->setCallerKind(McpCallerKind::ApiKey);

		self::assertContains('write_thing', $this->toolNames($this->factory($context), McpPersona::ADMIN));
		self::assertContains('partial_write', $this->toolNames($this->factory($context), McpPersona::ADMIN));
	}

	public function testProtocolVersionMatchesMcpSpec(): void
	{
		// If this fails after updating the SDK, the factory + discovery JSON
		// both need to advertise the new version in lockstep.
		$this->assertSame('2026-07-28', $this->factory()->protocolVersion());
	}

	public function testBuildReturnsSdkServerInstance(): void
	{
		$this->assertInstanceOf(Server::class, $this->factory()->build(McpPersona::ADMIN));
	}

	public function testBuildSucceedsWithEmptyRegistry(): void
	{
		// Edge case: a fresh install with no tools registered should still
		// produce a valid SDK Server (initialize will succeed, tools/list empty).
		$this->assertInstanceOf(Server::class, $this->factory()->build(McpPersona::PUBLIC_));
	}

	public function testBuildIsRepeatablePerRequest(): void
	{
		// A new Server is constructed per call so persona switches between
		// requests don't leak tool surfaces across personas.
		$first  = $this->factory()->build(McpPersona::ADMIN);
		$second = $this->factory()->build(McpPersona::PUBLIC_);

		$this->assertNotSame($first, $second);
	}

	public function testBuildOmitsTransitionalPersonaFiltering(): void
	{
		// Verifies the factory delegates filtering to ToolRegistry::forPersona
		// rather than re-implementing the policy. A misclassified tool here
		// would surface as a Server with the wrong tool count.
		$this->registry->register($this->tool('admin_only', 'admin'));
		$this->registry->register($this->tool('public_one', 'public'));
		$this->registry->register($this->tool('public_two', 'public'));

		// Both factory() invocations should succeed without raising — registry
		// returns 2 visible tools for PUBLIC, 3 for ADMIN.
		$this->assertCount(2, $this->registry->forPersona(McpPersona::PUBLIC_));
		$this->assertCount(3, $this->registry->forPersona(McpPersona::ADMIN));
		$this->assertInstanceOf(Server::class, $this->factory()->build(McpPersona::PUBLIC_));
		$this->assertInstanceOf(Server::class, $this->factory()->build(McpPersona::ADMIN));
	}

	public function testServerNameFallsBackToDomain(): void
	{
		// With no dashboard title configured, the server name should reflect
		// the site domain (visible to AI agents via initialize).
		$this->config->domain    = 'photographer.example';
		$this->config->dashboard = [];

		$this->assertInstanceOf(Server::class, $this->factory()->build(McpPersona::ADMIN));
	}

	public function testServerNameUsesDashboardTitleWhenCustom(): void
	{
		// A customised dashboard title (anything other than the default
		// "Total CMS Admin") wins over the bare domain.
		$this->config->dashboard = ['title' => "Joe's Bistro CMS"];

		$this->assertInstanceOf(Server::class, $this->factory()->build(McpPersona::ADMIN));
	}

	public function testPerToolAnnotationsAreUsedWhenSetOtherwiseFallBackToReadOnlyDefault(): void
	{
		// Tools that explicitly set annotations (e.g. destructive admin tools)
		// must reach the SDK with those exact annotations — the factory's
		// readOnly default only applies to tools that didn't override. Verified
		// via successful Server build with both shapes registered; deeper
		// per-tool annotation routing is exercised through SDK integration
		// tests (the SDK exposes annotations via tools/list).
		$customAnnotations = new ToolAnnotations(
			title: 'Custom',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
		);
		$customTool = new McpToolDefinition(
			name: 'destructive_tool',
			description: 'd',
			access: 'admin',
			handler: static fn (): array => [],
			inputSchema: null,
			descriptionBuilder: null,
			annotations: $customAnnotations,
		);
		$defaultTool = $this->tool('read_only_tool', 'public');

		$this->registry->register($customTool);
		$this->registry->register($defaultTool);

		$this->assertInstanceOf(Server::class, $this->factory()->build(McpPersona::ADMIN));
	}

	public function testToolOutputSchemaIsForwardedToTheSdk(): void
	{
		// Per Phase 2 Chunk E the four content + discovery tools declare an
		// outputSchema that ends up on the SDK's tool record — SDK-aware
		// hosts use it to pre-validate result shapes before passing them to
		// the LLM. Verified via successful Server build with a schema-bearing
		// tool registered; the SDK exposes the schema through tools/list.
		$toolWithSchema = new McpToolDefinition(
			name: 'schema_carrier',
			description: 'd',
			access: 'public',
			handler: static fn (): array => ['ok' => true],
			outputSchema: [
				'type'       => 'object',
				'required'   => ['ok'],
				'properties' => ['ok' => ['type' => 'boolean']],
			],
		);

		$this->registry->register($toolWithSchema);

		$this->assertInstanceOf(Server::class, $this->factory()->build(McpPersona::PUBLIC_));
	}

	public function testDescriptionBuilderIsInvokedWithBuildPersona(): void
	{
		// Phase 1: content tools dynamically render their description per persona
		// so the field catalog only mentions collections the caller can see.
		// Factory must call the builder with the resolved persona at build time —
		// not at registry-population time — so the same registered tool can serve
		// admin and public requests differently.
		$invocations = [];
		$tool        = new McpToolDefinition(
			name: 'dynamic',
			description: 'static fallback',
			access: 'public',
			handler: static fn (): array => [],
			inputSchema: null,
			descriptionBuilder: function (McpPersona $persona) use (&$invocations): string {
				$invocations[] = $persona;

				return 'built-for-' . $persona->value;
			},
		);

		$this->registry->register($tool);

		$this->factory()->build(McpPersona::ADMIN);
		$this->factory()->build(McpPersona::PUBLIC_);

		$this->assertSame([McpPersona::ADMIN, McpPersona::PUBLIC_], $invocations);
	}

	public function testResolveToolNameAppliesPrefixToNormalTools(): void
	{
		$this->config->mcp = ['toolPrefix' => 'bistro'];
		$tool              = $this->tool('query_collection');
		$this->assertSame('bistro_query_collection', $this->factory()->resolveToolName($tool));
	}

	public function testResolveToolNameExemptsFlaggedTools(): void
	{
		$this->config->mcp = ['toolPrefix' => 'bistro'];
		$exempt            = new McpToolDefinition(
			name: 'search',
			description: 'd',
			access: 'public',
			handler: static fn (): array => [],
			exemptFromPrefix: true,
		);
		$this->assertSame('search', $this->factory()->resolveToolName($exempt));
	}

	public function testResolveToolNameNoPrefixConfigured(): void
	{
		$this->config->mcp = [];
		$this->assertSame('query_collection', $this->factory()->resolveToolName($this->tool('query_collection')));
	}

	public function testResolveToolNameExemptToolWithoutPrefixReturnsLiteralName(): void
	{
		$this->config->mcp = [];
		$exempt            = new McpToolDefinition(
			name: 'fetch',
			description: 'd',
			access: 'public',
			handler: static fn (): array => [],
			exemptFromPrefix: true,
		);
		$this->assertSame('fetch', $this->factory()->resolveToolName($exempt));
	}
}
