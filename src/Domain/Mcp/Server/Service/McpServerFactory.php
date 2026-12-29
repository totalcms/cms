<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mcp\Server\Service;

use Mcp\Schema\JsonRpc\MessageInterface;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use Mcp\Server\Capability\Registry\ElementReference;
use Mcp\Server\Capability\Registry\ReferenceHandler;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\Resource\SubscriptionManagerInterface;
use Mcp\Server\Server;
use Mcp\Server\Session\SessionStoreInterface;
use Mcp\Server\Subscription\NotificationBusInterface;
use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Activity\Service\McpToolActivity;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\Auth\Access\Data\UserAuthority;
use TotalCMS\Domain\Extension\Service\ExtensionManager;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\Mcp\Auth\Data\McpPersona;
use TotalCMS\Domain\Mcp\Auth\Service\PersonaContext;
use TotalCMS\Domain\Mcp\Prompt\Data\PromptData;
use TotalCMS\Domain\Mcp\Prompt\Service\PromptDiscoveryService;
use TotalCMS\Domain\Mcp\Prompt\Service\PromptRegistrar;
use TotalCMS\Domain\Mcp\Resource\Service\ResourceRegistry;
use TotalCMS\Domain\Mcp\Subscription\Service\PersonaNotificationBus;
use TotalCMS\Domain\Mcp\Tool\Data\McpToolDefinition;
use TotalCMS\Domain\Mcp\Tool\Data\ToolRequirement;
use TotalCMS\Domain\Mcp\Tool\Service\McpToolPrefix;
use TotalCMS\Domain\Mcp\Tool\Service\SchemaToolRegistrar;
use TotalCMS\Domain\Mcp\Tool\Service\ToolRegistry;
use TotalCMS\Domain\OAuth\Service\OAuthActivityLogger;
use TotalCMS\Domain\OAuth\Service\OAuthScopeRegistry;
use TotalCMS\Support\Config;
use TotalCMS\Support\Version;

/**
 * Builds a configured mcp/sdk Server for a given persona.
 *
 * The factory is the single integration point between T3 and the MCP SDK. It
 * filters the ToolRegistry and ResourceRegistry by persona so the tools/list
 * and resources/list responses never leak admin-only surface to an anonymous
 * caller, and wires the SDK to T3's logger, session storage, and server
 * metadata.
 *
 * A new Server is built per request because the registered tool/resource
 * surface depends on the resolved persona. The construction is cheap —
 * registries are already populated at container build time.
 *
 * Session storage and logger are constructed in the container and injected so
 * the factory stays narrow: given deps, build a configured Server.
 */
readonly class McpServerFactory
{
	/**
	 * List methods the scope gate lets through for a token that lacks the
	 * scope, because build() registers nothing of that kind for it and the
	 * list comes back empty. Refusing them answered 403 insufficient_scope,
	 * which claude.ai reads as a broken connector and asks the user to
	 * reconnect (a support case, 2026-11-11). Reading or getting an item still
	 * needs the scope.
	 *
	 * @var array<string,string> method => the scope build() registers it under
	 */
	public const LISTED_EMPTY_WHEN_UNGRANTED = [
		'resources/list'           => 'mcp:resources',
		'resources/templates/list' => 'mcp:resources',
		'prompts/list'             => 'mcp:prompts',
	];

	public function __construct(
		private ToolRegistry $toolRegistry,
		private ResourceRegistry $resourceRegistry,
		private SubscriptionManagerInterface $subscriptionManager,
		private Config $config,
		private SessionStoreInterface $sessionStore,
		private LoggerInterface $logger,
		private SchemaToolRegistrar $schemaToolRegistrar,
		private PromptDiscoveryService $promptDiscoveryService,
		private PromptRegistrar $promptRegistrar,
		private ExtensionManager $extensions,
		private PersonaContext $personaContext,
		private OAuthScopeRegistry $scopeRegistry,
		private OAuthActivityLogger $activityLogger,
		private NotificationBusInterface $notificationBus,
		private EditionFeatureService $editionFeatures,
		private McpToolActivity $toolActivity,
	) {
	}

	public function build(McpPersona $persona, bool $toolsOnly = false): Server
	{
		$readOnlyDefault = new ToolAnnotations(readOnlyHint: true);

		$builder = Server::builder()
			->setServerInfo(
				name: $this->config->displayName(),
				version: Version::number(),
				description: 'Total CMS site exposed as an MCP server.',
			)
			// Persona-aware: a read-only connection is not told how to write. The
			// text is the skill's judgment for clients that never install a skill —
			// see McpInstructions.
			->setInstructions(McpInstructions::for($persona, $this->personaContext->callerKind()))
			->setSession($this->sessionStore)
			->setLogger($this->logger)
			// Bound how long a modern-era `subscriptions/listen` stream holds a
			// PHP-FPM worker. The SDK default is 30s; see mcp.subscriptionStreamSeconds
			// in config/defaults.php for why T3 does not inherit it.
			->setSubscriptionLifetime($this->subscriptionStreamSeconds());

		// Forward MCP handler/SDK errors to Sentry. The SDK swallows every
		// Throwable into a JSON-RPC error response without rethrowing, so
		// without this hook tool bugs reach only mcp-activity.log, never Sentry.
		// Gated on config.sentry so a Sentry-disabled install keeps its exact
		// protocol surface — setting any SDK event dispatcher flips the
		// advertised listChanged capabilities to true.
		if ($this->config->sentry) {
			$builder->setEventDispatcher(new McpSentryErrorDispatcher());
		}

		// Resource subscriptions: when enabled, swap in T3's manager so subscribe/
		// unsubscribe also writes to the reverse URI→sessionIds index that the
		// McpResourceSubscriptionListener queries on object.* events. When the
		// kill switch is off the SDK falls back to its per-session-only default
		// — clients can still call resources/subscribe but no cross-session
		// push happens.
		// ChatGPT-compatibility tools-only mode. When $toolsOnly is set the server
		// advertises a tools-only capability set — no resources, no prompts, no
		// subscriptions — the minimal surface ChatGPT's connector importer accepts
		// (it rejects servers that advertise `resources` / `prompts`). The caller
		// (McpEndpointAction) sets this PER REQUEST from the client's identity:
		// ChatGPT/OpenAI clients get tools-only, everyone else (Claude, Cursor, …)
		// keeps the full surface. See ToolsOnlyClients.
		if (!$toolsOnly && ($this->config->mcp['subscriptionsEnabled'] ?? true) !== false) {
			$builder->setResourceSubscriptionManager($this->subscriptionManager);
		}

		// Auto-register schema-defined tools from all collection meta files.
		// Called once per request lifecycle. The registry is request-scoped so
		// previous-request schema tools don't carry over; if build() is ever
		// called twice on the same factory instance the second pass would
		// see the first pass's tools as collisions and skip them — don't do that.
		$this->schemaToolRegistrar->register($this->toolRegistry);

		foreach ($this->registrableTools($persona) as $tool) {
			// Persona-aware tools (Phase 1 content tools) expose a builder that
			// renders a per-persona description — e.g., the field catalog must
			// only list collections the caller can actually see. Static-string
			// tools (Phase 0 SiteInfoTool, admin tools) leave the builder unset
			// and use $tool->description verbatim.
			$description = $tool->descriptionBuilder !== null
				? ($tool->descriptionBuilder)($persona)
				: $tool->description;

			// Per-tool annotations win over the default. Destructive admin tools
			// (delete_schema, clear_cache) MUST opt out of the read-only default
			// — mandatory before Anthropic Directory submission.
			$annotations = $tool->annotations ?? $readOnlyDefault;

			$builder->addTool(
				handler: $this->recordingHandler($tool->name, $this->guardHandler($tool)),
				name: $this->resolveToolName($tool),
				description: $description,
				annotations: $annotations,
				inputSchema: $tool->inputSchema,
				outputSchema: $tool->outputSchema,
			);
		}

		// Tools-only mode stops here — registering no resources or prompts means
		// the SDK omits those capabilities from the initialize handshake.
		if ($toolsOnly) {
			return $builder->build();
		}

		// A token the user narrowed at consent gets nothing it was not granted,
		// the same way it gets no tool it cannot call, so listing an ungranted
		// kind answers an empty list (see LISTED_EMPTY_WHEN_UNGRANTED). The SDK
		// may still name the kind in its capabilities: it advertises every kind
		// once list-change notifications are on.
		if ($this->grantsCapability($persona, 'mcp:resources')) {
			$this->registerResources($builder, $persona);
		}
		if ($this->grantsCapability($persona, 'mcp:prompts')) {
			$this->registerPrompts($builder, $persona);
		}

		return $builder->build();
	}

	/**
	 * Whether the caller's connection was granted $scope. Only an
	 * AUTHENTICATED caller carries scopes; admin and anonymous callers are
	 * bounded by their persona instead.
	 */
	private function grantsCapability(McpPersona $persona, string $scope): bool
	{
		return $persona !== McpPersona::AUTHENTICATED
			|| in_array($scope, $this->scopeRegistry->expand($this->personaContext->getScopes()), true);
	}

	private function registerResources(Builder $builder, McpPersona $persona): void
	{
		// $this->personaContext->getAuthority() mirrors the ToolRegistry call
		// in build() (Task 10): an AUTHENTICATED caller's resolved UserAuthority
		// additionally narrows collection-scoped resources to what their
		// access groups grant `read` on, so resources/list matches the
		// call-time gate CollectionResource::read() enforces.
		$visibleUris = [];
		foreach ($this->resourceRegistry->forPersona($persona, $this->personaContext->getAuthority(), $this->personaContext->getLimitedKey()) as $resource) {
			if (!$this->licensed($resource->edition)) {
				continue;
			}
			$visibleUris[] = $resource->uri;
			$builder->addResource(
				handler: $resource->handler,
				uri: $resource->uri,
				name: $resource->name,
				description: $resource->description,
				mimeType: $resource->mimeType,
			);
		}

		// Modern-era (2026-07-28) subscriptions. That era dropped
		// resources/subscribe — and with it the SDK's only registry check on a
		// subscription URI. `subscriptions/listen` takes the URIs it wants as
		// plain strings and filters with a bare in_array, so without a gate an
		// anonymous caller could watch write activity on collections their
		// persona cannot read. PersonaNotificationBus is that gate, and it is
		// built from exactly the URIs registered for this persona above, so the
		// two can never disagree.
		//
		// Same kill switch as the handshake-era manager below: off means no
		// stream is fed, and resources/subscribe keeps the SDK's per-session
		// default.
		if (($this->config->mcp['subscriptionsEnabled'] ?? true) !== false) {
			$builder->setNotificationBus(new PersonaNotificationBus($this->notificationBus, $visibleUris));
		}

		foreach ($this->resourceRegistry->templatesForPersona($persona, $this->personaContext->getAuthority(), $this->personaContext->getLimitedKey()) as $template) {
			if (!$this->licensed($template->edition)) {
				continue;
			}
			$builder->addResourceTemplate(
				handler: $template->handler,
				uriTemplate: $template->uriTemplate,
				name: $template->name,
				description: $template->description,
				mimeType: $template->mimeType,
			);
		}
	}

	private function registerPrompts(Builder $builder, McpPersona $persona): void
	{
		// Register prompts (Phase 5 Chunk B).
		// discover() returns cached results on subsequent calls within one request.
		// The persona filter hides inaccessible prompts from prompts/list; the
		// handler closure in PromptRegistrar re-checks at prompts/get call time
		// to guard against name-guessing by lower-privilege callers.
		$prompts = $this->promptDiscoveryService->discover();
		$prompts = $this->filterPromptsForPersona($prompts, $persona);
		$this->promptRegistrar->registerAll($builder, $prompts, $persona);

		// Extension-registered prompts: collection-stored prompts always win a
		// name collision (soft deny), and the same persona filter applies.
		$this->promptRegistrar->registerExtensionPrompts($builder, $this->extensions->getAllMcpPrompts(), $prompts, $persona);
	}

	/**
	 * The tools the server built for this request registers: the persona's
	 * view of the registry, less any tool whose permission the caller's
	 * connection was not granted ({@see grantsScopeFor()}), and — for a
	 * browser session (WebMCP), which reads
	 * only — nothing that is not readOnlyHint: true. A tool with no
	 * annotations is read-only by default; an annotations object must
	 * declare readOnlyHint true (the same effective-annotations rule build()
	 * applies: null annotations fall back to the read-only default, but a
	 * present annotations object is taken exactly as declared — a partially
	 * annotated tool that leaves readOnlyHint unset is NOT read-only, matching
	 * what tools/list reports to the client via that same object).
	 * Omission, not a handler wrapper: tools/list never shows the tool and
	 * tools/call on it fails as unknown, and a wrapper would change the
	 * closure the SDK reflects on for tools that declare no inputSchema.
	 *
	 * @return list<McpToolDefinition>
	 */
	public function registrableTools(McpPersona $persona): array
	{
		$tools = array_values(array_filter(
			$this->toolRegistry->forPersona($persona, $this->personaContext->getAuthority(), $this->personaContext->getLimitedKey() instanceof ApiKeyData),
			fn (McpToolDefinition $tool): bool => $this->licensed($tool->edition) && $this->grantsScopeFor($persona, $tool),
		));
		if (!$this->personaContext->isReadOnly()) {
			return $tools;
		}

		return array_values(array_filter(
			$tools,
			static fn (McpToolDefinition $tool): bool => !$tool->annotations instanceof ToolAnnotations || $tool->annotations->readOnlyHint === true,
		));
	}

	/**
	 * Wraps $tool->handler with the call-time access-group + scope guard for
	 * requirement-bearing tools (McpToolDefinition::$requires, Task 6).
	 *
	 * Task 6 only gated tools/list VISIBILITY — an AUTHENTICATED caller whose
	 * groups satisfy the requirement for AT LEAST ONE target sees the tool
	 * (isSatisfiedForAny()). This is the enforcement half: re-check the
	 * requirement against the SPECIFIC target the caller is invoking with,
	 * on every call, using isSatisfiedFor() — being visible for "some
	 * collection" never implies authorized for "this collection". When
	 * $tool->requires is null this is a no-op — returns $tool->handler
	 * completely unchanged, so tools without a requirement (all of them
	 * until Task 8) pay zero overhead and behave exactly as before this
	 * task landed.
	 *
	 * ADMIN and PUBLIC_ personas skip the guard body: ADMIN's UserAuthority
	 * short-circuits every can*() check anyway, and PUBLIC_ callers never
	 * see a requirement-bearing tool in tools/list in the first place
	 * (McpToolDefinition::isVisibleTo() only offers the $requires branch to
	 * AUTHENTICATED) — there's no reachable path that calls a
	 * requirement-bearing tool as PUBLIC_ to defend against.
	 *
	 * --- Argument-binding note (see task-7-report.md for the full write-up) ---
	 * A naive wrapper — e.g. `fn (...$args) => ...` or `fn (array $args) =>
	 * ...` registered directly as the tool's handler — silently breaks the
	 * SDK's named-argument binding. Mcp\Server\Capability\Registry\ReferenceHandler
	 * ::prepareArguments() builds the call by reflecting on the HANDLER
	 * closure's OWN parameter list and looking each name up in the JSON-RPC
	 * argument bag; reflecting on a generic wrapper finds parameters named
	 * `args`/`arguments`, which never match real tool argument names like
	 * `collection`, so the inner call would receive defaults/nulls instead
	 * of the caller's actual input.
	 *
	 * The fix reuses an escape hatch the SDK itself relies on: when a
	 * registered handler Closure's *closure scope class* is
	 * ReferenceHandler::class, `ReferenceHandler::handle()` skips reflection
	 * entirely and invokes it with the raw argument array (see
	 * vendor/mcp/sdk/src/Capability/Registry/ReferenceHandler.php:39-43).
	 * The SDK's own ExplicitElementLoader uses exactly this trick
	 * (`Closure::bind($closure, null, ReferenceHandler::class)`) to hand
	 * ToolHandlerInterface-based tools the raw bag. We do the same here: the
	 * returned closure is bound to that scope, so it receives $arguments
	 * untouched (including `_session`/`_request`). On the allowed path we
	 * then dispatch to the REAL $tool->handler via a fresh ReferenceHandler
	 * + ElementReference — i.e. we replay the exact reflection-based,
	 * type-casting dispatch the SDK would have used with no guard installed
	 * at all, so per-tool argument binding (including inputSchema-declared
	 * types) is byte-for-byte unchanged. Proven in
	 * tests/Feature/McpToolGuardTest.php, which asserts a wrapped handler
	 * receives its arguments intact.
	 */
	/**
	 * Wrap a tool handler so each call lands in the activity log: tool, caller,
	 * target, outcome and duration ({@see McpToolActivity}). Outermost, so a
	 * call the guard refuses is recorded as a failure too.
	 */
	private function recordingHandler(string $toolName, \Closure $inner): \Closure
	{
		$activity = $this->toolActivity;

		$wrapped = static function (array $arguments) use ($inner, $toolName, $activity): mixed {
			$started = hrtime(true);
			$elapsed = static fn (): int => (int)((hrtime(true) - $started) / 1_000_000);

			try {
				$result = new ReferenceHandler()->handle(new ElementReference($inner), $arguments);
			} catch (\Throwable $e) {
				$activity->record($toolName, $arguments, false, $elapsed(), $e->getMessage());

				throw $e;
			}

			$failed = $result instanceof CallToolResult && $result->isError;
			$activity->record($toolName, $arguments, !$failed, $elapsed(), $failed ? 'tool returned an error' : null);

			return $result;
		};

		// Same argument-binding trick as guardHandler(): scoped to
		// ReferenceHandler so the SDK passes the raw argument bag through, and
		// the inner handler is replayed with the SDK's normal dispatch.
		return \Closure::bind($wrapped, null, ReferenceHandler::class);
	}

	private function guardHandler(McpToolDefinition $tool): \Closure
	{
		$requires = $tool->requires;
		if (!$requires instanceof ToolRequirement) {
			return $tool->handler;
		}

		$innerHandler     = $tool->handler;
		$toolName         = $tool->name;
		$isObjectsRead    = $requires->domain === 'objects' && $requires->operation === 'read';
		$isPublicReadTool = $tool->access === 'public' && $isObjectsRead;
		$personaContext   = $this->personaContext;
		$scopeRegistry    = $this->scopeRegistry;
		$activityLogger   = $this->activityLogger;

		$wrapped = static function (array $arguments) use ($requires, $innerHandler, $toolName, $isObjectsRead, $isPublicReadTool, $personaContext, $scopeRegistry, $activityLogger): mixed {
			$persona = $personaContext->current();

			// The objects+read + access:'public' combination (Task 10b —
			// query_collection/get_object/search_collection) stays FULLY open
			// to PUBLIC_, unguarded by $requires — mirrors
			// McpToolDefinition::isVisibleTo()'s PUBLIC_ carve-out (see its
			// docblock for the full rationale: $access:'public' IS the entire
			// grant for an anonymous caller on a READ tool; "public" has never
			// meant "writable/administrable by everyone", so this does NOT
			// extend to $access:'public' tools with any OTHER requirement
			// shape). Falls through to the real handler dispatch at the
			// bottom, completely unguarded by $requires — exactly as an
			// access:'public' tool with no $requires at all would behave; the
			// real handler still applies its own mcp.access exposure check.
			//
			// For every other tool (any requirement shape that ISN'T
			// objects+read+public), PUBLIC_ is denied outright. Defense in
			// depth: McpToolDefinition::isVisibleTo() already keeps such a
			// tool off the registered SDK surface for PUBLIC_ callers, so
			// this branch should be unreachable in practice. It stays here
			// anyway: PUBLIC_ has neither an OAuth token (no scopes) nor a
			// resolved UserAuthority, so if a misconfigured tool or a future
			// registration path ever slipped one through, falling into the
			// AUTHENTICATED branch below would either throw on a null
			// authority (fine) or — if that branch is ever loosened —
			// silently dispatch unguarded (not fine). Fail closed explicitly
			// instead of relying on that branch's incidental behavior.
			if ($persona === McpPersona::PUBLIC_ && !$isPublicReadTool) {
				$activityLogger->scopeRejected($personaContext->getClientId(), 'tools/call:' . $toolName, $personaContext->getScopes());

				throw new ToolCallException(sprintf(
					'%s requires an authenticated caller.',
					$toolName,
				));
			}

			if ($persona === McpPersona::AUTHENTICATED) {
				$clientId = $personaContext->getClientId();

				// Public-collection carve-out at the SCOPE tier too (Task 10b
				// fix round 1, finding #2). Without this, a token missing
				// cms:read was still denied below on an mcp.access:'public'
				// collection that an ANONYMOUS caller reads with zero
				// consent — authenticating subtracted reach, the identical
				// bug class the group-layer carve-out fixes, just one layer
				// up. Coherent rule: consent (scope) gates access to
				// non-public content; public content needs no consent
				// because anonymous callers already have it unconditionally.
				//
				// Uses PersonaContext::isCollectionExposedPublic() — EXPOSURE
				// ALONE — not canReadCollection(), which also returns true
				// for a real access-group grant. A real grant without
				// consent must still clear the scope check below; only
				// genuine public exposure skips straight to dispatch.
				if ($isObjectsRead && $requires->collectionArg !== null) {
					$target = $arguments[$requires->collectionArg] ?? null;
					if (is_string($target) && $target !== '' && $personaContext->isCollectionExposedPublic($target)) {
						return new ReferenceHandler()->handle(new ElementReference($innerHandler), $arguments);
					}
				}

				// Layer 1 — scope (consent). expand() lets a broader granted
				// scope (cms:admin) satisfy a narrower requirement
				// (cms:read/cms:write) via the implies graph, mirroring the
				// REST Bearer scope mapping.
				$requiredScope = $requires->requiredScope();
				if (!in_array($requiredScope, $scopeRegistry->expand($personaContext->getScopes()), true)) {
					$activityLogger->scopeRejected($clientId, 'tools/call:' . $toolName, $personaContext->getScopes());

					throw new ToolCallException(sprintf(
						'This connection was not granted the %s permission.',
						$requiredScope,
					));
				}

				// Layer 2 — access-group authority for the SPECIFIC target.
				// Fail closed when PersonaContext never resolved an
				// authority for this Bearer request.
				$authority = $personaContext->getAuthority();
				if (!$authority instanceof UserAuthority) {
					$activityLogger->groupRejected($clientId, $toolName, $personaContext->getUserId());

					throw new ToolCallException(sprintf(
						"Your account's groups do not grant %s.",
						$requires->operation,
					));
				}

				if ($requires->collectionArg !== null) {
					$target = $arguments[$requires->collectionArg] ?? null;
					if (!is_string($target) || $target === '') {
						$activityLogger->groupRejected($clientId, $toolName, $personaContext->getUserId());

						throw new ToolCallException(sprintf(
							"Your account's groups do not grant %s: no target was specified.",
							$requires->operation,
						));
					}
					// objects+read (Task 10b) routes through PersonaContext::
					// canReadCollection() instead of ToolRequirement::isSatisfiedFor()
					// — the single home for the "mcp.access:'public' collections stay
					// readable by everyone" carve-out that closes the privilege
					// inversion the Task 10 review found (an AUTHENTICATED caller
					// without a group grant must not be denied where an anonymous
					// caller succeeds). Every other domain/operation keeps the plain
					// group-grant check — that carve-out is read-only content
					// exposure, not a general "public" concept for writes/schemas/etc.
					// (The pure-exposure case already returned above, before the
					// scope check, so by this point canReadCollection() only ever
					// resolves true here via a real authority grant.)
					$satisfied = $isObjectsRead
						? $personaContext->canReadCollection($target)
						: $requires->isSatisfiedFor($authority, $target);
				} else {
					$target    = '';
					$satisfied = $requires->isSatisfiedForAny($authority);
				}

				if (!$satisfied) {
					$activityLogger->groupRejected($clientId, $toolName, $personaContext->getUserId(), $target);

					throw new ToolCallException(sprintf(
						"Your account's groups do not grant %s on '%s'.",
						$requires->operation,
						$target,
					));
				}
			}

			// Replay the SDK's normal reflection-based dispatch for the real
			// handler — see the argument-binding note above.
			return new ReferenceHandler()->handle(new ElementReference($innerHandler), $arguments);
		};

		// ReferenceHandler::class always exists, so Closure::bind() cannot
		// fail here — PHPStan's stubs agree the result is always Closure,
		// never null.
		return \Closure::bind($wrapped, null, ReferenceHandler::class);
	}

	/**
	 * Filters the prompt list to those accessible by the given persona.
	 * Fails closed: prompts with unrecognised access values are treated as admin-only.
	 *
	 * @param list<PromptData> $prompts
	 *
	 * @return list<PromptData>
	 */
	private function filterPromptsForPersona(array $prompts, McpPersona $persona): array
	{
		return array_values(array_filter(
			$prompts,
			static fn (PromptData $p): bool => PromptRegistrar::personaCanAccess($persona, $p->access),
		));
	}

	/**
	 * Final tools/list name for a tool: prefix-prepended unless the tool opts
	 * out via exemptFromPrefix. ChatGPT-compat tools (search/fetch) opt out so
	 * their literal names survive a configured mcp.toolPrefix.
	 */
	public function resolveToolName(McpToolDefinition $tool): string
	{
		if ($tool->exemptFromPrefix) {
			return $tool->name;
		}

		return $this->toolNamePrefix() . $tool->name;
	}

	private function toolNamePrefix(): string
	{
		return McpToolPrefix::fromConfig($this->config);
	}

	public function protocolVersion(): string
	{
		// Sourced from the SDK so the discovery document can never drift from
		// the version the transport actually negotiates.
		return MessageInterface::PROTOCOL_VERSION->value;
	}

	/**
	 * Records the connecting MCP client's self-reported identity in the
	 * mcp-activity log on initialize. Used to recognise specific clients (e.g.
	 * ChatGPT) when diagnosing or tuning compatibility. `clientInfo` is
	 * informational per the spec, so this is for observability only — never
	 * behaviour gating.
	 */
	public function logClientInfo(string $name, string $version): void
	{
		$this->logger->info('MCP client connected', [
			'client'  => $name !== '' ? $name : '(unknown)',
			'version' => $version,
		]);
	}

	/**
	 * Resolved, clamped lifetime of one `subscriptions/listen` stream, seconds.
	 *
	 * Mirrors McpListeningStream::seconds(): a mistyped or
	 * maliciously large value in tcms.php must not let one caller hold a worker
	 * indefinitely, so the ceiling lives in code rather than in config.
	 *
	 * The FLOOR matters more than the ceiling here, and is not symmetric with
	 * McpListeningStream::seconds() where zero is legal and cheap. StatelessProtocol
	 * reads its deadline as:
	 *
	 *     $deadline = 0.0 >= $lifetime ? \INF : microtime(true) + $lifetime;
	 *
	 * — so zero or negative means *never close*, not *close immediately*. A
	 * config value of 0 would pin one PHP-FPM worker per listen stream for the
	 * life of the process. Anything at or below zero therefore falls back to the
	 * default rather than being passed through.
	 *
	 * The 0.25 floor is the SDK's own poll interval (usleep(250_000)), below
	 * which a window cannot complete even one pass over the bus.
	 *
	 * Public because McpEndpointAction needs the same number to size its
	 * admission-counter window — the counter is only correct while the window it
	 * uses equals how long the stream it admits actually lives. One source of
	 * truth rather than two clamps that can drift apart.
	 */
	public function subscriptionStreamSeconds(): float
	{
		$configured = $this->config->mcp['subscriptionStreamSeconds'] ?? 1;

		if (!is_numeric($configured) || (float)$configured <= 0.0) {
			return 1.0;
		}

		return max(0.25, min(30.0, (float)$configured));
	}

	/**
	 * Whether the license includes $feature. A tool or resource that names
	 * one (the data view surface) is left out for every caller without it, as
	 * REST's edition middleware refuses its routes.
	 */
	private function licensed(?EditionFeature $feature): bool
	{
		return !$feature instanceof EditionFeature || $this->editionFeatures->can($feature);
	}

	/**
	 * Whether a signed-in caller's scopes cover the permission $tool needs,
	 * the same check the call-time guard makes ({@see guardHandler()}): a
	 * token approved for cms:read only does not see the write tools.
	 *
	 * Content read tools stay listed without cms:read, because a public
	 * collection needs no scope and the guard lets them through there. API
	 * keys and browser sessions carry fixed scope sets, so the same rule
	 * covers them.
	 */
	private function grantsScopeFor(McpPersona $persona, McpToolDefinition $tool): bool
	{
		$requires = $tool->requires;
		if ($persona !== McpPersona::AUTHENTICATED || !$requires instanceof ToolRequirement) {
			return true;
		}
		if ($requires->domain === 'objects' && $requires->operation === 'read') {
			return true;
		}

		return in_array($requires->requiredScope(), $this->scopeRegistry->expand($this->personaContext->getScopes()), true);
	}
}
