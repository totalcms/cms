<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use TotalCMS\Domain\OAuth\Data\OAuthClientData;
use TotalCMS\Domain\OAuth\Repository\OAuthClientRepository;
use TotalCMS\Domain\OAuth\Repository\OAuthGrantRepository;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Support\Config;
use TotalCMS\Support\PublicHttpClient;

const CLAUDE_WEB  = 'https://claude.ai/oauth/mcp-oauth-client-metadata';
const CLAUDE_CODE = 'https://claude.ai/oauth/claude-code-client-metadata';
const FAKE_CLAUDE = 'https://evil.test/client.json';

beforeAll(function (): void {
	recursiveDelete(cmsDataDir());
});

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}

	// What claude.ai serves, and a stranger's copy of it.
	$this->fetched = [];
	$documents     = [
		CLAUDE_WEB  => ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']],
		CLAUDE_CODE => ['client_name' => 'Claude Code', 'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback']],
		FAKE_CLAUDE => ['client_name' => '<img src=x>Claude', 'redirect_uris' => ['http://localhost/callback']],
	];
	$this->setUpApp(bootstrap());
	$this->app->getContainer()->set(PublicHttpClient::class, new PublicHttpClient(
		static fn (string $host): array => ['93.184.216.34'],
		function (string $url) use ($documents): array {
			$this->fetched[] = $url;

			return isset($documents[$url])
				? ['status' => 200, 'location' => '', 'body' => (string)json_encode(['client_id' => $url, 'token_endpoint_auth_method' => 'none', ...$documents[$url]])]
				: ['status' => 404, 'location' => '', 'body' => ''];
		},
	));

	$dir = sys_get_temp_dir() . '/oauth-cimd-test-' . uniqid('', true);
	mkdir($dir, 0700, true);
	['privateKey' => $private, 'publicKey' => $public] = testOAuthKeyPair();
	file_put_contents($dir . '/private.key', $private);
	file_put_contents($dir . '/public.key', $public);
	chmod($dir . '/private.key', 0600);

	$config        = $this->app->getContainer()->get(Config::class);
	$config->oauth = array_merge($config->oauth, [
		'signingKeyPath'     => $dir . '/private.key',
		'publicKeyPath'      => $dir . '/public.key',
		'tokenEndpointLimit' => 10000,
	]);

	$this->app->getContainer()->get(OAuthClientRepository::class)->delete(CLAUDE_WEB);
	$this->app->getContainer()->get(OAuthClientRepository::class)->delete(CLAUDE_CODE);
	$this->app->getContainer()->get(OAuthClientRepository::class)->delete(FAKE_CLAUDE);
	foreach ([CLAUDE_WEB, CLAUDE_CODE, FAKE_CLAUDE] as $id) {
		$this->app->getContainer()->get(OAuthGrantRepository::class)->deleteByClientId($id);
	}
});

const CIMD_VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';

function cimdSession(App $app, ?string $user = 'admin@example.test'): PhpSession
{
	$session = $app->getContainer()->get(PhpSession::class);
	if (!$session->isStarted()) {
		$session->start();
	}
	if ($user === null) {
		$session->delete(SessionKeys::AUTH_USER);
	} else {
		$session->set(SessionKeys::AUTH_USER, $user);
	}

	return $session;
}

function cimdAuthorize(App $app, string $clientId, string $redirectUri): ResponseInterface
{
	return $app->handle((new Psr17Factory())->createServerRequest('GET', '/oauth/authorize?' . http_build_query([
		'response_type'         => 'code',
		'client_id'             => $clientId,
		'redirect_uri'          => $redirectUri,
		'scope'                 => 'cms:read',
		'state'                 => 's',
		'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', CIMD_VERIFIER, true)), '+/', '-_'), '='),
		'code_challenge_method' => 'S256',
	])));
}

/** @param array<string,string> $body */
function cimdPost(App $app, string $path, array $body): ResponseInterface
{
	return $app->handle((new Psr17Factory())->createServerRequest('POST', $path)
		->withHeader('Content-Type', 'application/x-www-form-urlencoded')
		->withParsedBody($body));
}

/**
 * The whole sign-in, as a client with no secret does it.
 *
 * @return array{access_token: string, refresh_token: string}
 */
function cimdConnect(App $app, string $clientId, string $redirectUri): array
{
	cimdSession($app);
	expect(cimdAuthorize($app, $clientId, $redirectUri)->getStatusCode())->toBe(200);
	cimdSession($app);
	$approved = cimdPost($app, '/oauth/authorize', [
		'decision'   => 'approve',
		'csrf_token' => $app->getContainer()->get(CSRFTokenManager::class)->generateToken(),
	]);
	expect($approved->getStatusCode())->toBe(302)
		->and($approved->getHeaderLine('Location'))->toStartWith($redirectUri . '?');
	parse_str((string)parse_url($approved->getHeaderLine('Location'), PHP_URL_QUERY), $params);

	$token = cimdPost($app, '/oauth/token', [
		'grant_type'    => 'authorization_code',
		'client_id'     => $clientId,
		'redirect_uri'  => $redirectUri,
		'code'          => (string)$params['code'],
		'code_verifier' => CIMD_VERIFIER,
	]);
	expect($token->getStatusCode())->toBe(200);

	return json_decode((string)$token->getBody(), true);
}

function cimdRefresh(App $app, string $clientId, string $refreshToken): ResponseInterface
{
	return cimdPost($app, '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refreshToken]);
}

function cimdBearer(App $app, string $token): int
{
	return $app->handle((new Psr17Factory())->createServerRequest('GET', '/api/collections')->withHeader('Authorization', 'Bearer ' . $token))->getStatusCode();
}

it('connects claude.ai without a registration', function (): void {
	$tokens = cimdConnect($this->app, CLAUDE_WEB, 'https://claude.ai/api/mcp/auth_callback');
	expect($tokens)->toHaveKeys(['access_token', 'refresh_token'])
		// Read once for the consent screen; the token endpoint uses the stored client.
		->and($this->fetched)->toBe([CLAUDE_WEB])
		->and(cimdRefresh($this->app, CLAUDE_WEB, $tokens['refresh_token'])->getStatusCode())->toBe(200);
});

it('sweeps dead registrations once an app with a document connects', function (): void {
	$clients = $this->app->getContainer()->get(OAuthClientRepository::class);
	$clients->save(new OAuthClientData(
		id: 'dead-registration',
		name: 'Dead',
		secretHash: 'x',
		redirectUris: ['https://app.example/cb'],
		scopes: ['cms:read'],
		isDynamic: true,
		isConfidential: true,
		createdAt: '2026-01-01T00:00:00+00:00',
		createdBy: 'rfc7591-self-registered',
	));

	// The sweep runs once a day; an earlier test may have had today's.
	@unlink($this->app->getContainer()->get(Config::class)->datadir . '/.system/.oauth-gc');

	cimdConnect($this->app, CLAUDE_WEB, 'https://claude.ai/api/mcp/auth_callback');

	expect($clients->find('dead-registration'))->toBeNull()
		->and($clients->find(CLAUDE_WEB))->not->toBeNull();
});

it('connects Claude Code on any localhost port', function (string $redirectUri): void {
	expect(cimdConnect($this->app, CLAUDE_CODE, $redirectUri))->toHaveKey('access_token');
})->with(['http://localhost:54321/callback', 'http://127.0.0.1:54321/callback']);

it('refuses a redirect the document does not list', function (string $redirectUri): void {
	cimdSession($this->app);

	expect(cimdAuthorize($this->app, CLAUDE_CODE, $redirectUri)->getStatusCode())->toBe(401);
})->with([
	'another host'                           => 'https://evil.test/callback',
	'another path'                           => 'http://localhost:54321/other',
	'another scheme'                         => 'https://localhost:54321/callback',
	'a host that only starts like localhost' => 'http://localhost.evil.test/callback',
	'localhost as a user'                    => 'http://localhost:80@evil.test/callback',
]);

it('still matches the port for an app that registered itself', function (): void {
	$this->app->getContainer()->get(OAuthClientRepository::class)->save(new OAuthClientData(
		id: 'registered-app',
		name: 'App',
		secretHash: '',
		redirectUris: ['http://localhost:3000/callback'],
		scopes: ['cms:read'],
		isDynamic: true,
		isConfidential: false,
		createdAt: gmdate('c'),
		createdBy: 'test',
	));
	cimdSession($this->app);

	expect(cimdAuthorize($this->app, 'registered-app', 'http://localhost:3000/callback')->getStatusCode())->toBe(200);
	cimdSession($this->app);
	expect(cimdAuthorize($this->app, 'registered-app', 'http://localhost:4000/callback')->getStatusCode())->toBe(401);
});

it('reads no document for a visitor who is not signed in', function (): void {
	cimdSession($this->app, null);
	$response = cimdAuthorize($this->app, CLAUDE_WEB, 'https://claude.ai/api/mcp/auth_callback');

	expect($response->getStatusCode())->toBe(302)
		->and($response->getHeaderLine('Location'))->toContain('login')
		->and($this->fetched)->toBe([])
		->and($this->app->getContainer()->get(OAuthClientRepository::class)->find(CLAUDE_WEB))->toBeNull();
});

it('names the site that vouches for the app, and warns about an unknown one', function (): void {
	cimdSession($this->app);
	$claude = (string)cimdAuthorize($this->app, CLAUDE_WEB, 'https://claude.ai/api/mcp/auth_callback')->getBody();
	cimdSession($this->app);
	$fake = (string)cimdAuthorize($this->app, FAKE_CLAUDE, 'http://localhost:5000/callback')->getBody();

	expect($claude)->toContain('Identified by claude.ai')
		->not->toContain('chose this name itself')
		->not->toContain('role="alert"');
	expect($fake)->toContain('Identified by evil.test')
		->toContain('role="alert"')
		->not->toContain('<img src=x>');
});

it('explains a document it could not read', function (): void {
	cimdSession($this->app);
	$response = cimdAuthorize($this->app, 'https://claude.ai/missing.json', 'https://claude.ai/cb');

	expect($response->getStatusCode())->toBe(400)
		->and((string)$response->getBody())->toContain('claude.ai')->toContain('invalid_client');
});

it('refuses a document client when the setting is off, stored or not', function (): void {
	cimdConnect($this->app, CLAUDE_WEB, 'https://claude.ai/api/mcp/auth_callback');
	$config        = $this->app->getContainer()->get(Config::class);
	$config->oauth = array_merge($config->oauth, ['clientMetadataDocuments' => false]);
	cimdSession($this->app);

	expect(cimdAuthorize($this->app, CLAUDE_WEB, 'https://claude.ai/api/mcp/auth_callback')->getStatusCode())->toBe(400);
});

it('signs out only the connection whose refresh token was replayed', function (): void {
	$redirect = 'https://claude.ai/api/mcp/auth_callback';
	$laptop   = cimdConnect($this->app, CLAUDE_WEB, $redirect);
	$phone    = cimdConnect($this->app, CLAUDE_WEB, $redirect);

	$rotated = json_decode((string)cimdRefresh($this->app, CLAUDE_WEB, $laptop['refresh_token'])->getBody(), true);
	$again   = json_decode((string)cimdRefresh($this->app, CLAUDE_WEB, $rotated['refresh_token'])->getBody(), true);

	// The laptop's first token comes back: its whole chain goes, the phone stays.
	expect(cimdRefresh($this->app, CLAUDE_WEB, $laptop['refresh_token'])->getStatusCode())->toBe(400)
		->and(cimdRefresh($this->app, CLAUDE_WEB, $again['refresh_token'])->getStatusCode())->toBe(400)
		->and(cimdRefresh($this->app, CLAUDE_WEB, $phone['refresh_token'])->getStatusCode())->toBe(200);
});

it('keeps old access tokens dead after the client was deleted and came back', function (): void {
	$redirect = 'https://claude.ai/api/mcp/auth_callback';
	$old      = cimdConnect($this->app, CLAUDE_WEB, $redirect);
	$before   = cimdBearer($this->app, $old['access_token']);

	$clients = $this->app->getContainer()->get(OAuthClientRepository::class);
	$client  = $clients->find(CLAUDE_WEB);
	// Deleted, then added again a minute after the old token was issued.
	$clients->delete(CLAUDE_WEB);
	$clients->save(new OAuthClientData(...[...get_object_vars($client), 'createdAt' => gmdate('c', time() + 60)]));

	expect($before)->not->toBe(401)
		->and(cimdBearer($this->app, $old['access_token']))->toBe(401);
});

it('lets a client with no secret revoke its own token', function (): void {
	$tokens = cimdConnect($this->app, CLAUDE_WEB, 'https://claude.ai/api/mcp/auth_callback');

	expect(cimdPost($this->app, '/oauth/revoke', ['client_id' => CLAUDE_WEB, 'token' => $tokens['refresh_token']])->getStatusCode())->toBe(200)
		->and(cimdRefresh($this->app, CLAUDE_WEB, $tokens['refresh_token'])->getStatusCode())->toBe(400);
});
