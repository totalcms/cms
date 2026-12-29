<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Mcp\Auth\Service;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Service\ApiKeyAuthenticator;
use TotalCMS\Domain\Auth\Access\Service\AccessControlService;
use TotalCMS\Domain\Auth\Access\Service\AccessManager;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\Mcp\Auth\Data\McpCaller;
use TotalCMS\Domain\Mcp\Auth\Data\McpCallerKind;
use TotalCMS\Domain\Mcp\Auth\Data\McpPersona;
use TotalCMS\Domain\Mcp\Auth\Exception\McpAuthException;
use TotalCMS\Domain\Mcp\Auth\Service\McpAuth;
use TotalCMS\Domain\Security\CSRF\RequestOriginValidator;
use TotalCMS\Support\Config;

#[AllowMockObjectsWithoutExpectations]
final class McpAuthTest extends TestCase
{
	private MockObject $authenticator;
	private MockObject $accessControl;
	private Stub $accessManager;
	private Config $config;

	protected function setUp(): void
	{
		$this->authenticator = $this->createMock(ApiKeyAuthenticator::class);
		$this->accessControl = $this->createMock(AccessControlService::class);
		$this->accessManager = $this->createStub(AccessManager::class);

		// Config can't be createMock'd reliably because its constructor expects
		// a fully-populated settings array; bypass it.
		$this->config         = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$this->config->mcp    = ['publicAccess' => true];
		$this->config->auth   = ['collection' => 'auth'];
		$this->config->domain = 'test.local';
	}

	/**
	 * @param list<EditionFeature> $denied Features this licence does NOT include
	 */
	private function auth(array $denied = []): McpAuth
	{
		$editions = $this->createStub(EditionFeatureService::class);
		$editions->method('can')->willReturnCallback(
			static fn (EditionFeature $f): bool => !in_array($f, $denied, true),
		);

		// RequestOriginValidator is final readonly: use the real one against
		// config->domain, and drive it through the Origin header.
		return new McpAuth(
			$this->authenticator,
			$this->accessControl,
			$this->config,
			$editions,
			$this->accessManager,
			new RequestOriginValidator($this->config),
		);
	}

	/** A cookie-carrying browser POST: no bearer attribute, no API key header. */
	private function sessionRequest(?string $origin = 'https://test.local'): ServerRequest
	{
		$request = new ServerRequest('POST', 'https://test.local/mcp');

		return $origin === null ? $request : $request->withHeader('Origin', $origin);
	}

	private function sessionUser(string $id, bool $superAdmin, string $collection = 'auth'): void
	{
		$this->accessManager->method('sessionHasUser')->willReturn(true);
		$this->accessManager->method('sessionIsSuperAdmin')->willReturn($superAdmin);
		$this->accessManager->method('userData')->willReturn(['id' => $id, 'collection' => $collection]);
	}

	/**
	 * Request mock carrying the attributes OAuthBearerMiddleware would set.
	 *
	 * @param list<string> $scopes
	 */
	private function bearerRequest(array $scopes, ?string $userId = null): ServerRequestInterface
	{
		$request = $this->createMock(ServerRequestInterface::class);
		$request->method('getAttribute')->willReturnCallback(
			static fn (string $name, mixed $default = null): mixed => match ($name) {
				'oauth_scopes'  => $scopes,
				'oauth_user_id' => $userId,
				default         => $default,
			},
		);

		return $request;
	}

	/**
	 * @param list<string> $paths
	 */
	private function makeApiKey(array $paths = ['*'], array $methods = ['GET', 'POST', 'PUT', 'DELETE']): ApiKeyData
	{
		return new ApiKeyData([
			'id'      => 'k1',
			'name'    => 'Test',
			'key'     => 'tcms_valid',
			'created' => '2025-01-01T00:00:00Z',
			'scopes'  => ['methods' => $methods, 'paths' => $paths],
		]);
	}

	private function keyCaller(ApiKeyData $apiKey): McpCaller
	{
		$request = $this->createMock(ServerRequestInterface::class);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(true);
		$this->authenticator->method('authenticateIgnoringMethod')->willReturn($apiKey);

		return $this->auth()->resolveCaller($request);
	}

	public function testNoKeyAndPublicAccessOnReturnsPublicPersona(): void
	{
		$this->config->mcp = ['publicAccess' => true];
		$request           = $this->createStub(ServerRequestInterface::class);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(false);

		$persona = $this->auth()->resolvePersona($request);

		$this->assertSame(McpPersona::PUBLIC_, $persona);
	}

	public function testNoKeyAndPublicAccessOffThrows(): void
	{
		$this->config->mcp = ['publicAccess' => false];
		$request           = $this->createStub(ServerRequestInterface::class);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(false);

		$this->expectException(McpAuthException::class);
		$this->expectExceptionMessage('Anonymous access is disabled');

		$this->auth()->resolvePersona($request);
	}

	public function testNoKeyAndPublicAccessMissingDefaultsToDeny(): void
	{
		// Defensive: an MCP block missing publicAccess entirely should deny,
		// not silently allow public.
		$this->config->mcp = [];
		$request           = $this->createStub(ServerRequestInterface::class);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(false);

		$this->expectException(McpAuthException::class);

		$this->auth()->resolvePersona($request);
	}

	public function testAStarKeyWithoutEveryMethodIsNotAnAdmin(): void
	{
		$caller = $this->keyCaller($this->makeApiKey(['*'], ['GET']));

		$this->assertSame(McpPersona::AUTHENTICATED, $caller->persona);
		$this->assertSame('k1', $caller->limitedKey?->id);
	}

	public function testAnUnlimitedKeyCarriesNoLimits(): void
	{
		$this->assertNull($this->keyCaller($this->makeApiKey(['*']))->limitedKey);
	}

	public function testAnUnlimitedKeyResolvesToAdmin(): void
	{
		// authenticate() returns ApiKeyData when the key is valid AND its
		// scopes cover the actual request method + path. A key whose paths
		// include `*` is the operator's admin key.
		$request = $this->createStub(ServerRequestInterface::class);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(true);
		$this->authenticator->expects($this->atLeastOnce())->method('authenticateIgnoringMethod')->with($request)->willReturn($this->makeApiKey());

		$persona = $this->auth()->resolvePersona($request);

		$this->assertSame(McpPersona::ADMIN, $persona);
	}

	// ──────────────────────────────────────────────────────────────────────────
	// Edition gating. MCP is available on every edition, but only the anonymous
	// persona comes with it: the ADMIN and AUTHENTICATED personas require
	// credentials that are Pro-only. A credential can outlive the licence that
	// created it — a lapsed trial, a downgrade, a restored backup, a copied
	// tcms-data — so the persona resolver has to check the edition itself
	// rather than trust that no key or token exists.
	// ──────────────────────────────────────────────────────────────────────────

	public function testValidApiKeyOnNonProResolvesPublicNotAdmin(): void
	{
		$request = $this->createStub(ServerRequestInterface::class);
		// A genuinely valid key: the authenticator would happily accept it.
		$this->authenticator->method('hasApiKeyHeader')->willReturn(true);
		$this->authenticator->method('authenticateIgnoringMethod')->willReturn($this->makeApiKey());

		$persona = $this->auth(denied: [EditionFeature::API_KEYS])->resolvePersona($request);

		// Treated as absent rather than invalid — the caller is anonymous and
		// still gets whatever the site exposes publicly.
		$this->assertSame(McpPersona::PUBLIC_, $persona);
	}

	public function testValidApiKeyOnNonProIsRefusedWhenPublicAccessIsOff(): void
	{
		$this->config->mcp = ['publicAccess' => false];
		$request           = $this->createStub(ServerRequestInterface::class);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(true);
		$this->authenticator->method('authenticateIgnoringMethod')->willReturn($this->makeApiKey());

		// No persona is available to this caller at all: the key cannot grant
		// ADMIN on this edition, and anonymous access is switched off.
		$this->expectException(McpAuthException::class);
		$this->auth(denied: [EditionFeature::API_KEYS])->resolvePersona($request);
	}

	public function testOauthTokenOnNonProResolvesPublicNotAuthenticated(): void
	{
		$request = $this->bearerRequest(['mcp:tools', 'cms:read']);

		$persona = $this->auth(denied: [EditionFeature::OAUTH_SERVER])->resolvePersona($request);

		$this->assertSame(McpPersona::PUBLIC_, $persona);
	}

	public function testApiKeyStillResolvesAdminWhenTheEditionIncludesIt(): void
	{
		// The control for the two above: nothing changes on Pro.
		$request = $this->createStub(ServerRequestInterface::class);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(true);
		$this->authenticator->method('authenticateIgnoringMethod')->willReturn($this->makeApiKey());

		$this->assertSame(McpPersona::ADMIN, $this->auth()->resolvePersona($request));
	}

	public function testInvalidKeyThrows(): void
	{
		// authenticate() returns null for both "key doesn't exist" and "valid
		// key without /mcp scope". McpAuth collapses both into one error since
		// they're functionally identical for the caller.
		$request = $this->createStub(ServerRequestInterface::class);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(true);
		$this->authenticator->expects($this->atLeastOnce())->method('authenticateIgnoringMethod')->with($request)->willReturn(null);

		$this->expectException(McpAuthException::class);
		$this->expectExceptionMessage('insufficient permissions for MCP access');

		$this->auth()->resolvePersona($request);
	}

	public function testAKeyLimitedToCollectionsIsAuthenticatedWithThoseGrants(): void
	{
		$caller = $this->keyCaller($this->makeApiKey(['/mcp', '/collections/blog']));

		$this->assertSame(McpPersona::AUTHENTICATED, $caller->persona);
		$this->assertSame(McpCallerKind::ApiKey, $caller->kind);
		$this->assertSame('k1', $caller->limitedKey?->id);
	}

	public function testAnMcpOnlyKeyReachesNoContent(): void
	{
		$caller = $this->keyCaller($this->makeApiKey(['/mcp']));

		$this->assertSame(McpPersona::AUTHENTICATED, $caller->persona);
		$this->assertSame('k1', $caller->limitedKey?->id);
	}

	public function testKeyWithoutMcpScopeIsRejected(): void
	{
		// A key scoped only to /collections/blog should not unlock MCP —
		// expressed via authenticate() returning null because the scope check
		// fails inside the standard pipeline.
		$request = $this->createStub(ServerRequestInterface::class);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(true);
		$this->authenticator->expects($this->atLeastOnce())->method('authenticateIgnoringMethod')->with($request)->willReturn(null);

		$this->expectException(McpAuthException::class);

		$this->auth()->resolvePersona($request);
	}

	public function testNoKeyAndPublicAccessOffCarriesLoginRequiredReason(): void
	{
		// The exception carries a `reason` so the endpoint action can emit the
		// correct WWW-Authenticate header: login_required for absent
		// credentials vs invalid_token for bad credentials. Lazy-auth UX in
		// Claude relies on the distinction.
		$this->config->mcp = ['publicAccess' => false];
		$request           = $this->createStub(ServerRequestInterface::class);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(false);

		try {
			$this->auth()->resolvePersona($request);
			$this->fail('Expected McpAuthException.');
		} catch (McpAuthException $e) {
			$this->assertSame('login_required', $e->reason);
		}
	}

	public function testInvalidKeyCarriesInvalidTokenReason(): void
	{
		$request = $this->createStub(ServerRequestInterface::class);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(true);
		$this->authenticator->expects($this->atLeastOnce())->method('authenticateIgnoringMethod')->with($request)->willReturn(null);

		try {
			$this->auth()->resolvePersona($request);
			$this->fail('Expected McpAuthException.');
		} catch (McpAuthException $e) {
			$this->assertSame('invalid_token', $e->reason);
		}
	}

	public function testValidKeyBypassesPublicAccessFlag(): void
	{
		// Even with publicAccess off, a valid key still authenticates as admin.
		$this->config->mcp = ['publicAccess' => false];
		$request           = $this->createStub(ServerRequestInterface::class);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(true);
		$this->authenticator->expects($this->atLeastOnce())->method('authenticateIgnoringMethod')->with($request)->willReturn($this->makeApiKey());

		$persona = $this->auth()->resolvePersona($request);

		$this->assertSame(McpPersona::ADMIN, $persona);
	}

	// ── Bearer / OAuth tests ────────────────────────────────────────────────────

	public function testBearerWithMcpToolsScopeResolvesToAuthenticated(): void
	{
		// OAuthBearerMiddleware upstream has already validated the JWT and set
		// oauth_scopes on the request. McpAuth reads the attribute directly.
		$persona = $this->auth()->resolvePersona($this->bearerRequest(['mcp:tools']));

		$this->assertSame(McpPersona::AUTHENTICATED, $persona);
	}

	public function testBearerWithMcpResourcesScopeResolvesToAuthenticated(): void
	{
		$persona = $this->auth()->resolvePersona($this->bearerRequest(['mcp:resources']));

		$this->assertSame(McpPersona::AUTHENTICATED, $persona);
	}

	public function testBearerWithMixedScopesResolvesToAuthenticatedWhenMcpPresent(): void
	{
		// A token that includes both non-MCP and MCP scopes is still valid for
		// MCP access — the presence of at least one mcp:* scope is sufficient.
		// No oauth_user_id on the request (and the access-control mock denies
		// by default), so cms:admin alone cannot elevate.
		$persona = $this->auth()->resolvePersona($this->bearerRequest(['cms:admin', 'mcp:tools']));

		$this->assertSame(McpPersona::AUTHENTICATED, $persona);
	}

	// ── super-admin elevation ──────────────────────────────────────────────

	public function testBearerElevatesToAdminForAdminGroupUserWithCmsAdminScope(): void
	{
		$this->accessControl->expects($this->atLeastOnce())->method('isAdmin')->with('joe')->willReturn(true);

		$persona = $this->auth()->resolvePersona($this->bearerRequest(['cms:admin', 'mcp:tools'], 'joe'));

		$this->assertSame(McpPersona::ADMIN, $persona);
	}

	public function testBearerStaysAuthenticatedForAdminUserWithoutCmsAdminScope(): void
	{
		// The consent screen never showed "Administer your site" — the admin
		// deliberately connected a read-only assistant.
		$this->accessControl->method('isAdmin')->willReturn(true);

		$persona = $this->auth()->resolvePersona($this->bearerRequest(['cms:read', 'mcp:tools'], 'joe'));

		$this->assertSame(McpPersona::AUTHENTICATED, $persona);
	}

	public function testBearerStaysAuthenticatedForNonAdminUserWithCmsAdminScope(): void
	{
		$this->accessControl->expects($this->atLeastOnce())->method('isAdmin')->with('member')->willReturn(false);

		$persona = $this->auth()->resolvePersona($this->bearerRequest(['cms:admin', 'mcp:tools'], 'member'));

		$this->assertSame(McpPersona::AUTHENTICATED, $persona);
	}

	public function testBearerWithNoMcpScopeThrowsInsufficientScope(): void
	{
		// A valid OAuth token that carries only non-MCP scopes must be rejected
		// with insufficient_scope — it reached the server but isn't authorised.
		$request = $this->createMock(ServerRequestInterface::class);
		$request->expects($this->atLeastOnce())->method('getAttribute')
			->with('oauth_scopes')
			->willReturn(['cms:read']);

		$this->expectException(McpAuthException::class);

		try {
			$this->auth()->resolvePersona($request);
			$this->fail('Expected McpAuthException.');
		} catch (McpAuthException $e) {
			$this->assertSame('insufficient_scope', $e->reason);
			throw $e;
		}
	}

	public function testBearerWithEmptyScopesArrayThrowsInsufficientScope(): void
	{
		// An empty scopes list from the middleware means the token carries no
		// scopes at all — should be rejected with insufficient_scope.
		$request = $this->createMock(ServerRequestInterface::class);
		$request->expects($this->atLeastOnce())->method('getAttribute')
			->with('oauth_scopes')
			->willReturn([]);

		$this->expectException(McpAuthException::class);

		try {
			$this->auth()->resolvePersona($request);
			$this->fail('Expected McpAuthException.');
		} catch (McpAuthException $e) {
			$this->assertSame('insufficient_scope', $e->reason);
			throw $e;
		}
	}

	public function testNoOauthScopesAttributeFallsThroughToApiKeyFlow(): void
	{
		// When oauth_scopes is null (no Bearer header / middleware didn't run),
		// McpAuth falls through to the existing API key + public flow unchanged.
		$request = $this->createMock(ServerRequestInterface::class);
		$request->expects($this->atLeastOnce())->method('getAttribute')
			->with('oauth_scopes')
			->willReturn(null);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(false);
		$this->config->mcp = ['publicAccess' => true];

		$persona = $this->auth()->resolvePersona($request);

		$this->assertSame(McpPersona::PUBLIC_, $persona);
	}

	// ── Session tests ───────────────────────────────────────────────────────

	public function testSuperAdminSessionIsAdminSessionCaller(): void
	{
		$this->sessionUser('admin-user-test-com', true);

		$caller = $this->auth()->resolveCaller($this->sessionRequest());

		self::assertSame(McpPersona::ADMIN, $caller->persona);
		self::assertSame(McpCallerKind::Session, $caller->kind);
		self::assertSame('auth:admin-user-test-com', $caller->userRef);
	}

	public function testOtherSessionUserIsAuthenticatedSessionCaller(): void
	{
		$this->sessionUser('member-1', false, 'members');

		$caller = $this->auth()->resolveCaller($this->sessionRequest());

		self::assertSame(McpPersona::AUTHENTICATED, $caller->persona);
		self::assertSame(McpCallerKind::Session, $caller->kind);
		self::assertSame('members:member-1', $caller->userRef);
	}

	public function testCrossOriginSessionIsAnonymous(): void
	{
		$this->sessionUser('admin-user-test-com', true);

		$caller = $this->auth()->resolveCaller($this->sessionRequest('https://evil.example'));

		self::assertSame(McpPersona::PUBLIC_, $caller->persona);
		self::assertSame(McpCallerKind::Anonymous, $caller->kind);
	}

	public function testOriginNullIsNotSameOrigin(): void
	{
		$this->sessionUser('admin-user-test-com', true);

		$caller = $this->auth()->resolveCaller($this->sessionRequest('null'));

		self::assertSame(McpCallerKind::Anonymous, $caller->kind);
		self::assertSame(McpPersona::PUBLIC_, $caller->persona);
		self::assertSame('', $caller->userRef);
	}

	public function testMissingOriginIsAnonymous(): void
	{
		$this->sessionUser('admin-user-test-com', true);

		$caller = $this->auth()->resolveCaller($this->sessionRequest(null));

		self::assertSame(McpCallerKind::Anonymous, $caller->kind);
		self::assertSame(McpPersona::PUBLIC_, $caller->persona);
		self::assertSame('', $caller->userRef);
	}

	public function testSessionNamingAnUnknownUserIsAnonymous(): void
	{
		$this->accessManager->method('sessionHasUser')->willReturn(true);
		$this->accessManager->method('sessionIsSuperAdmin')->willReturn(false);
		$this->accessManager->method('userData')->willReturn([]);

		$caller = $this->auth()->resolveCaller($this->sessionRequest());

		self::assertSame(McpCallerKind::Anonymous, $caller->kind);
	}

	public function testCrossOriginSessionWithPublicAccessOffIsLoginRequired(): void
	{
		$this->config->mcp = ['publicAccess' => false];
		$this->sessionUser('admin-user-test-com', true);

		$this->expectException(McpAuthException::class);
		$this->auth()->resolveCaller($this->sessionRequest('https://evil.example'));
	}

	public function testApiKeyBeatsSession(): void
	{
		$this->sessionUser('admin-user-test-com', true);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(true);
		$this->authenticator->method('authenticateIgnoringMethod')->willReturn($this->makeApiKey());

		$caller = $this->auth()->resolveCaller($this->sessionRequest());

		self::assertSame(McpPersona::ADMIN, $caller->persona);
		self::assertSame(McpCallerKind::ApiKey, $caller->kind);
		self::assertSame('k1', $caller->apiKeyId);
	}

	public function testBearerBeatsSessionEvenWhenOAuthIsNotLicensed(): void
	{
		// A bearer attribute makes this a credentialed request regardless of
		// whether the edition honors OAuth — it must not fall through to the
		// session branch just because the edition denies branch 1.
		$this->sessionUser('admin-user-test-com', true);
		$request = $this->sessionRequest()->withAttribute('oauth_scopes', ['mcp:tools']);

		$caller = $this->auth(denied: [EditionFeature::OAUTH_SERVER])->resolveCaller($request);

		self::assertSame(McpCallerKind::Anonymous, $caller->kind);
		self::assertSame(McpPersona::PUBLIC_, $caller->persona);
	}

	public function testApiKeyHeaderBeatsSessionEvenWhenApiKeysAreNotLicensed(): void
	{
		// Same as above for the API-key path: !$apiKeysAvailable alone must not
		// short-circuit past consulting hasApiKeyHeader() before the session
		// branch is allowed to run.
		$this->sessionUser('admin-user-test-com', true);
		$this->authenticator->method('hasApiKeyHeader')->willReturn(true);

		$caller = $this->auth(denied: [EditionFeature::API_KEYS])->resolveCaller($this->sessionRequest());

		self::assertSame(McpCallerKind::Anonymous, $caller->kind);
		self::assertSame(McpPersona::PUBLIC_, $caller->persona);
	}

	public function testResolvePersonaStillReturnsThePersona(): void
	{
		$this->sessionUser('admin-user-test-com', true);

		self::assertSame(McpPersona::ADMIN, $this->auth()->resolvePersona($this->sessionRequest()));
	}
}
