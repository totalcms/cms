<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Mcp\Service;

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use TotalCMS\Domain\Auth\Access\Data\UserAuthority;
use TotalCMS\Domain\Auth\Access\Service\AccessControlService;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Data\ActorKind;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Auth\Actor\Service\ActorResolver;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Mcp\Auth\Data\McpCaller;
use TotalCMS\Domain\Mcp\Auth\Data\McpCallerKind;
use TotalCMS\Domain\Mcp\Auth\Data\McpPersona;
use TotalCMS\Domain\Mcp\Auth\Exception\McpAuthException;
use TotalCMS\Domain\Mcp\Auth\Service\McpAuth;
use TotalCMS\Domain\Mcp\Auth\Service\McpRequestAuthorizer;
use TotalCMS\Domain\Mcp\Auth\Service\PersonaContext;
use TotalCMS\Domain\Mcp\Content\Service\McpSchemaResolver;
use TotalCMS\Domain\Mcp\Server\Data\McpRequestBody;
use TotalCMS\Domain\Mcp\Server\Service\McpUrlBuilder;
use TotalCMS\Domain\OAuth\Service\OAuthActivityLogger;
use TotalCMS\Domain\OAuth\Service\OAuthScopeEvaluator;
use TotalCMS\Domain\OAuth\Service\OAuthScopeRegistry;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Support\Config;

/**
 * The persona → PersonaContext → scope-gate pipeline the endpoint runs before
 * building the server. OAuthScopeEvaluator and OAuthActivityLogger are final
 * and are used for real; everything else is mocked. The 401/403 bodies and
 * headers are asserted byte-for-byte because MCP clients key their UX off
 * them.
 */
#[AllowMockObjectsWithoutExpectations]
final class McpRequestAuthorizerTest extends TestCase
{
	private Stub $mcpAuth;
	private PersonaContext $personaContext;
	private Stub $urlBuilder;
	private MockObject $accessControl;
	private OAuthScopeEvaluator $scopeEvaluator;
	private OAuthActivityLogger $activityLogger;
	private ActorContext $actors;

	protected function setUp(): void
	{
		$this->mcpAuth        = $this->createStub(McpAuth::class);
		$this->personaContext = new PersonaContext(
			$this->createStub(CollectionFetcher::class),
			$this->createStub(McpSchemaResolver::class),
			mcpGuard($this),
			new ActorContext(),
		);
		$this->urlBuilder     = $this->createStub(McpUrlBuilder::class);
		$this->urlBuilder->method('protectedResourceMetadataUrl')->willReturn('https://site.test/.well-known/oauth-protected-resource');
		$this->accessControl  = $this->createMock(AccessControlService::class);
		$this->actors         = new ActorContext();
		// Final classes: build the real ones. Check their constructors; the
		// evaluator takes the scope registry, the logger a PSR logger — see
		// the report for what each constructor actually needed.
		$this->scopeEvaluator = $this->realScopeEvaluator();
		$this->activityLogger = $this->realActivityLogger();
	}

	private function realScopeEvaluator(): OAuthScopeEvaluator
	{
		return new OAuthScopeEvaluator(new OAuthScopeRegistry());
	}

	private function realActivityLogger(): OAuthActivityLogger
	{
		return new OAuthActivityLogger(new NullLogger());
	}

	private function authorizer(): McpRequestAuthorizer
	{
		$config       = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->auth = ['collection' => 'auth'];

		return new McpRequestAuthorizer(
			$this->mcpAuth,
			$this->personaContext,
			$this->scopeEvaluator,
			$this->activityLogger,
			$this->urlBuilder,
			new ActorResolver($this->createStub(SessionInterface::class), $this->accessControl, $config),
			$this->actors,
			new JsonRenderer(),
		);
	}

	private function request(string $json = '{}'): ServerRequest
	{
		return new ServerRequest('POST', '/mcp', ['Content-Type' => 'application/json'], $json);
	}

	/** @param array<string,mixed> $params */
	private function body(string $method, array $params = []): McpRequestBody
	{
		$rpc = ['method' => $method];
		if ($params !== []) {
			$rpc['params'] = $params;
		}

		return McpRequestBody::from($this->request((string)json_encode($rpc)));
	}

	public function testAuthFailureIsA401WithTheReasonInWwwAuthenticate(): void
	{
		$this->mcpAuth->method('resolveCaller')->willThrowException(new McpAuthException('Login required', 'login_required'));
		$request = $this->request('{"method":"initialize"}');

		$result = $this->authorizer()->authorize($request, new Response(), McpRequestBody::from($request));

		self::assertInstanceOf(Response::class, $result);
		self::assertSame(401, $result->getStatusCode());
		self::assertSame(
			'Bearer realm="MCP", error="login_required", resource_metadata="https://site.test/.well-known/oauth-protected-resource"',
			$result->getHeaderLine('WWW-Authenticate'),
		);
		self::assertSame(['error' => ['message' => 'Login required']], json_decode((string)$result->getBody(), true));
		self::assertFalse($this->personaContext->isResolved());
	}

	public function testAdminPersonaSkipsTheScopeGateAndIsStashed(): void
	{
		$this->mcpAuth->method('resolveCaller')->willReturn(new McpCaller(McpPersona::ADMIN, McpCallerKind::ApiKey));
		$this->accessControl->expects($this->never())->method('authorityOf');
		$request = $this->request('{"method":"tools/call","params":{"name":"anything"}}');

		$result = $this->authorizer()->authorize($request, new Response(), McpRequestBody::from($request));

		self::assertSame(McpPersona::ADMIN, $result);
		self::assertSame(McpPersona::ADMIN, $this->personaContext->current());
		self::assertSame([], $this->personaContext->getScopes());
	}

	public function testBearerRequestCapturesScopesClientIdUserIdAndAuthority(): void
	{
		$this->mcpAuth->method('resolveCaller')->willReturn(new McpCaller(McpPersona::AUTHENTICATED, McpCallerKind::OAuth));
		$authority = new UserAuthority(isAdmin: false, groups: []);
		$this->accessControl->expects($this->once())->method('authorityOf')->willReturn($authority);
		$request = $this->request('{"method":"ping"}')
			->withAttribute('oauth_scopes', ['cms:read', new class {
				public function getIdentifier(): string
				{
					return 'mcp:tools';
				}
			}])
			->withAttribute('oauth_client_id', 'client-1')
			->withAttribute('oauth_user_id', 'joe@example.com');

		$result = $this->authorizer()->authorize($request, new Response(), McpRequestBody::from($request));

		self::assertSame(McpPersona::AUTHENTICATED, $result);
		self::assertSame(['cms:read', 'mcp:tools'], $this->personaContext->getScopes());
		self::assertSame('client-1', $this->personaContext->getClientId());
		self::assertSame('joe@example.com', $this->personaContext->getUserId());
		self::assertSame($authority, $this->personaContext->getAuthority());

		// The token's user is the actor every write a tool makes runs as.
		$actor = $this->actors->current();
		self::assertSame(ActorKind::Member, $actor->kind);
		self::assertSame('joe@example.com', $actor->userId);
		self::assertSame('auth', $actor->authCollection);
		self::assertSame(['cms:read', 'mcp:tools'], $actor->scopes);
	}

	public function testLifecycleMessagesBypassTheScopeGate(): void
	{
		$this->mcpAuth->method('resolveCaller')->willReturn(new McpCaller(McpPersona::AUTHENTICATED, McpCallerKind::OAuth));
		$request = $this->request('{"method":"notifications/initialized"}')->withAttribute('oauth_scopes', []);

		self::assertSame(McpPersona::AUTHENTICATED, $this->authorizer()->authorize($request, new Response(), McpRequestBody::from($request)));
	}

	public function testAScopeRejectionIsA403WithInsufficientScope(): void
	{
		$this->mcpAuth->method('resolveCaller')->willReturn(new McpCaller(McpPersona::AUTHENTICATED, McpCallerKind::OAuth));
		$request = $this->request('{"method":"tools/call","params":{"name":"create_object"}}')
			->withAttribute('oauth_scopes', ['cms:read'])
			->withAttribute('oauth_client_id', 'client-1');

		$result = $this->authorizer()->authorize($request, new Response(), McpRequestBody::from($request));

		self::assertInstanceOf(Response::class, $result);
		self::assertSame(403, $result->getStatusCode());
		self::assertSame(
			'Bearer realm="MCP", error="insufficient_scope", resource_metadata="https://site.test/.well-known/oauth-protected-resource"',
			$result->getHeaderLine('WWW-Authenticate'),
		);
		self::assertSame(
			['error' => ['message' => 'OAuth token scopes do not permit this MCP operation.', 'operation' => 'tools/call']],
			json_decode((string)$result->getBody(), true),
		);
	}

	public function testAnAllowedOperationPassesTheGate(): void
	{
		$this->mcpAuth->method('resolveCaller')->willReturn(new McpCaller(McpPersona::AUTHENTICATED, McpCallerKind::OAuth));
		$request = $this->request('{"method":"tools/list"}')->withAttribute('oauth_scopes', ['mcp:tools']);

		self::assertSame(McpPersona::AUTHENTICATED, $this->authorizer()->authorize($request, new Response(), McpRequestBody::from($request)));
	}

	public function testSessionCallerIsEquippedWithReadScopesAndAuthority(): void
	{
		$authority = new UserAuthority(isAdmin: false, groups: []);
		$this->mcpAuth->method('resolveCaller')->willReturn(
			new McpCaller(McpPersona::AUTHENTICATED, McpCallerKind::Session, 'members:member-1'),
		);
		$this->accessControl->expects(self::once())->method('authorityOf')
			->with('member-1', 'members')
			->willReturn($authority);

		$result = $this->authorizer()->authorize($this->request(), new Response(), $this->body('tools/list'));

		self::assertSame(McpPersona::AUTHENTICATED, $result);
		self::assertSame(McpCallerKind::Session, $this->personaContext->callerKind());
		self::assertTrue($this->personaContext->isReadOnly());
		self::assertSame(['cms:read', 'mcp:tools'], $this->personaContext->getScopes());
		self::assertSame('webmcp', $this->personaContext->getClientId());
		self::assertSame('members:member-1', $this->personaContext->getUserId());
		self::assertSame($authority, $this->personaContext->getAuthority());
		self::assertSame('members', $this->actors->current()->authCollection);
	}

	public function testAdminSessionCallerIsReadOnlyToo(): void
	{
		$this->mcpAuth->method('resolveCaller')->willReturn(
			new McpCaller(McpPersona::ADMIN, McpCallerKind::Session, 'auth:admin-user-test-com'),
		);
		$this->accessControl->method('authorityOf')->willReturn(new UserAuthority(isAdmin: true, groups: []));

		$this->authorizer()->authorize($this->request(), new Response(), $this->body('tools/list'));

		self::assertTrue($this->personaContext->isReadOnly());
		self::assertSame(['cms:read', 'mcp:tools'], $this->personaContext->getScopes());
	}

	public function testSessionCallerPassesTheTransportScopeGateForToolCalls(): void
	{
		// mcp:tools covers tools/list and tools/call generically at this gate;
		// write refusal happens by non-registration (Task 5), not here.
		$this->mcpAuth->method('resolveCaller')->willReturn(
			new McpCaller(McpPersona::AUTHENTICATED, McpCallerKind::Session, 'members:member-1'),
		);
		$this->accessControl->method('authorityOf')->willReturn(new UserAuthority(isAdmin: false, groups: []));

		$result = $this->authorizer()->authorize($this->request(), new Response(), $this->body('tools/call', ['name' => 'query_collection']));

		self::assertSame(McpPersona::AUTHENTICATED, $result);
	}

	public function testSessionCallerIsRefusedResourcesByScope(): void
	{
		$this->mcpAuth->method('resolveCaller')->willReturn(
			new McpCaller(McpPersona::AUTHENTICATED, McpCallerKind::Session, 'members:member-1'),
		);
		$this->accessControl->method('authorityOf')->willReturn(new UserAuthority(isAdmin: false, groups: []));

		// No mcp:resources scope for a session: reading one answers 403
		// insufficient_scope.
		$result = $this->authorizer()->authorize($this->request(), new Response(), $this->body('resources/read'));

		self::assertInstanceOf(ResponseInterface::class, $result);
		self::assertSame(403, $result->getStatusCode());
	}

	public function testSessionCallerListsNoResourcesInsteadOfARefusal(): void
	{
		$this->mcpAuth->method('resolveCaller')->willReturn(
			new McpCaller(McpPersona::AUTHENTICATED, McpCallerKind::Session, 'members:member-1'),
		);
		$this->accessControl->method('authorityOf')->willReturn(new UserAuthority(isAdmin: false, groups: []));

		// The list passes the gate: the server built for a caller without
		// mcp:resources registers none, so it comes back empty. A 403 here made
		// claude.ai ask the user to reconnect.
		$result = $this->authorizer()->authorize($this->request(), new Response(), $this->body('resources/list'));

		self::assertSame(McpPersona::AUTHENTICATED, $result);
	}

	public function testApiKeyCallerRecordsItsKindAndNothingElseChanges(): void
	{
		$this->mcpAuth->method('resolveCaller')->willReturn(new McpCaller(McpPersona::ADMIN, McpCallerKind::ApiKey));

		$result = $this->authorizer()->authorize($this->request(), new Response(), $this->body('tools/list'));

		self::assertSame(McpPersona::ADMIN, $result);
		self::assertSame(McpCallerKind::ApiKey, $this->personaContext->callerKind());
		self::assertFalse($this->personaContext->isReadOnly());
		self::assertSame([], $this->personaContext->getScopes());
		self::assertSame('', $this->personaContext->getClientId());
		self::assertSame(ActorKind::ApiKey, $this->actors->current()->kind);
	}

	public function testAnonymousCallerIsTheAnonymousActor(): void
	{
		$this->actors->set(new Actor(ActorKind::Admin, 'left-over'));
		$this->mcpAuth->method('resolveCaller')->willReturn(new McpCaller(McpPersona::PUBLIC_, McpCallerKind::Anonymous));

		$this->authorizer()->authorize($this->request(), new Response(), $this->body('tools/list'));

		self::assertSame(ActorKind::Anonymous, $this->actors->current()->kind);
	}
}
