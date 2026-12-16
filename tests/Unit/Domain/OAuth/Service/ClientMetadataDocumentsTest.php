<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\OAuth\Data\OAuthClientData;
use TotalCMS\Domain\OAuth\Exception\ClientMetadataException;
use TotalCMS\Domain\OAuth\Repository\OAuthClientRepository;
use TotalCMS\Domain\OAuth\Repository\OAuthGrantRepository;
use TotalCMS\Domain\OAuth\Repository\OAuthStateStore;
use TotalCMS\Domain\OAuth\Service\ClientMetadataDocuments;
use TotalCMS\Domain\OAuth\Service\OAuthActivityLogger;
use TotalCMS\Domain\OAuth\Service\OAuthClientPruner;
use TotalCMS\Domain\OAuth\Service\OAuthScopeRegistry;
use TotalCMS\Domain\Security\RateLimit\RateLimiter;
use TotalCMS\Support\Config;
use TotalCMS\Support\PublicHttpClient;

const CLAUDE_DOCUMENT = 'https://claude.ai/oauth/mcp-oauth-client-metadata';

/** The document as claude.ai served it on 2026-12-15, with changes. */
function claudeDocument(array $changes = []): array
{
	return array_filter([
		'client_id'                  => CLAUDE_DOCUMENT,
		'client_name'                => 'Claude',
		'client_uri'                 => 'https://claude.ai',
		'redirect_uris'              => ['https://claude.ai/api/mcp/auth_callback'],
		'grant_types'                => ['authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:jwt-bearer'],
		'response_types'             => ['code'],
		'token_endpoint_auth_method' => 'none',
		...$changes,
	], static fn (mixed $value): bool => $value !== null);
}

beforeEach(function (): void {
	$this->dir = sys_get_temp_dir() . '/oauth-cimd-' . uniqid('', true);
	mkdir($this->dir, 0700, true);
	$this->clients  = new OAuthClientRepository(...jsonStoreArgs($this->dir . '/clients.json'));
	$this->requests = [];
	$this->answer   = ['status' => 200, 'location' => '', 'body' => (string)json_encode(claudeDocument())];
	$this->dns      = ['93.184.216.34'];

	$config        = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->oauth = [];
	$this->config  = $config;

	$counters = [];
	$cache    = $this->createStub(CacheManager::class);
	$cache->method('getOperationalData')->willReturnCallback(static function (string $key) use (&$counters): mixed {
		return $counters[$key] ?? null;
	});
	$cache->method('storeData')->willReturnCallback(static function (string $key, mixed $value) use (&$counters): bool {
		$counters[$key] = $value;

		return true;
	});

	$this->documents = new ClientMetadataDocuments(
		$this->clients,
		new OAuthScopeRegistry(),
		new PublicHttpClient(
			fn (string $host): array => $this->dns,
			function (string $url) : array {
				$this->requests[] = $url;

				return $this->answer;
			},
		),
		new RateLimiter($cache),
		new OAuthActivityLogger(new NullLogger()),
		new OAuthClientPruner(
			$this->clients,
			new OAuthGrantRepository(...jsonStoreArgs($this->dir . '/grants.json')),
			new OAuthStateStore($this->dir . '/state'),
			$this->dir . '/.oauth-gc',
		),
		$config,
	);
});

afterEach(function (): void {
	recursiveDelete($this->dir);
});

describe('which client ids are documents', function (): void {
	it('takes an https URL with a path', function (string $id): void {
		expect(ClientMetadataDocuments::isDocumentUrl($id))->toBeTrue();
	})->with([
		CLAUDE_DOCUMENT,
		'https://vscode.dev/oauth/client-metadata.json',
		'https://app.example.com:8443/client.json',
	]);

	it('takes nothing else', function (string $id): void {
		expect(ClientMetadataDocuments::isDocumentUrl($id))->toBeFalse();
	})->with([
		'a registered id' => 'f9920001-aaaa-4bbb-8ccc-000000000000',
		'empty'           => '',
		'plain http'      => 'http://claude.ai/client.json',
		'no path'         => 'https://claude.ai',
		'root path'       => 'https://claude.ai/',
		'fragment'        => 'https://claude.ai/client.json#x',
		'credentials'     => 'https://user:pass@claude.ai/client.json',
		'dot segments'    => 'https://claude.ai/a/../client.json',
		'encoded dots'    => 'https://claude.ai/a/%2e%2e/client.json',
		'control char'    => "https://claude.ai/client.json\n",
		'too long'        => 'https://claude.ai/' . str_repeat('a', 2000),
	]);
});

it('stores the client a document describes', function (): void {
	$client = $this->documents->resolve(CLAUDE_DOCUMENT, 'auth:joe');

	expect($client->id)->toBe(CLAUDE_DOCUMENT)
		->and($client->name)->toBe('Claude')
		->and($client->redirectUris)->toBe(['https://claude.ai/api/mcp/auth_callback'])
		->and($client->isConfidential)->toBeFalse()
		->and($client->isDynamic)->toBeTrue()
		->and($client->isMetadataDocument())->toBeTrue()
		->and($client->scopes)->toContain('cms:read', 'mcp:tools')
		->and($this->clients->find(CLAUDE_DOCUMENT)?->name)->toBe('Claude')
		->and($this->requests)->toBe([CLAUDE_DOCUMENT]);
});

it('accepts the documents ChatGPT and VS Code publish', function (array $document): void {
	$this->answer['body'] = (string)json_encode($document);

	expect($this->documents->resolve($document['client_id'], 'auth:joe')->name)->toBe($document['client_name']);
})->with([
	// Names private_key_jwt first, and lists `none` in the plural field.
	'ChatGPT' => [[
		'client_id'                             => 'https://chatgpt.com/oauth/client.json',
		'client_name'                           => 'ChatGPT',
		'redirect_uris'                         => ['https://chatgpt.com/connector_platform_oauth_redirect'],
		'token_endpoint_auth_method'            => 'private_key_jwt',
		'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
		'jwks_uri'                              => 'https://chatgpt.com/oauth/jwks.json',
	]],
	'VS Code' => [[
		'client_id'                  => 'https://vscode.dev/oauth/client-metadata.json',
		'client_name'                => 'Visual Studio Code',
		'redirect_uris'              => ['http://127.0.0.1:33418/', 'https://vscode.dev/redirect'],
		'token_endpoint_auth_method' => 'none',
	]],
]);

it('sweeps dead clients when it stores a new one', function (): void {
	$this->clients->save(new OAuthClientData(
		id: 'dead-registration', name: 'Dead', secretHash: 'x', redirectUris: ['https://app.example/cb'], scopes: ['cms:read'],
		isDynamic: true, isConfidential: true, createdAt: '2026-01-01T00:00:00+00:00', createdBy: 'rfc7591-self-registered',
	));

	$this->documents->resolve(CLAUDE_DOCUMENT, 'auth:joe');

	expect(array_map(static fn (OAuthClientData $client): string => $client->id, $this->clients->all()))->toBe([CLAUDE_DOCUMENT]);
});

it('reads a fresh document once, and a stale one again', function (): void {
	$first = $this->documents->resolve(CLAUDE_DOCUMENT, 'auth:joe');
	$this->documents->resolve(CLAUDE_DOCUMENT, 'auth:joe');
	expect($this->requests)->toHaveCount(1);

	$this->clients->save(new OAuthClientData(...[
		...get_object_vars($first),
		'createdAt'   => '2026-01-01T00:00:00+00:00',
		'refreshedAt' => '2026-01-01T00:00:00+00:00',
	]));
	$this->answer['body'] = (string)json_encode(claudeDocument(['client_name' => 'Claude 2', 'redirect_uris' => ['https://claude.ai/new']]));

	$again = $this->documents->resolve(CLAUDE_DOCUMENT, 'auth:joe');
	expect($this->requests)->toHaveCount(2)
		->and($again->name)->toBe('Claude 2')
		->and($again->redirectUris)->toBe(['https://claude.ai/new'])
		->and($again->createdAt)->toBe('2026-01-01T00:00:00+00:00');
});

it('refuses a document it cannot trust, and stores nothing', function (array $changes): void {
	$this->answer['body'] = (string)json_encode(claudeDocument($changes));

	expect(fn () => $this->documents->resolve(CLAUDE_DOCUMENT, 'auth:joe'))->toThrow(ClientMetadataException::class);
	expect($this->clients->all())->toBe([]);
})->with([
	'another client id'       => [['client_id' => 'https://claude.ai/oauth/other']],
	'no client id'            => [['client_id' => null]],
	'no name'                 => [['client_name' => null]],
	'blank name'              => [['client_name' => '  ']],
	'no redirects'            => [['redirect_uris' => null]],
	'empty redirects'         => [['redirect_uris' => []]],
	'a redirect not a string' => [['redirect_uris' => [['x']]]],
	'a plain http redirect'   => [['redirect_uris' => ['http://claude.ai/cb']]],
	'a shared secret'         => [['client_secret' => 'abc']],
	'a secret auth method'    => [['token_endpoint_auth_method' => 'client_secret_post']],
	'only signed assertions'  => [['token_endpoint_auth_method' => 'private_key_jwt']],
]);

it('refuses an answer that is not the document itself', function (array $answer): void {
	$this->answer = [...$this->answer, ...$answer];

	expect(fn () => $this->documents->resolve(CLAUDE_DOCUMENT, 'auth:joe'))->toThrow(ClientMetadataException::class);
	expect($this->clients->all())->toBe([])
		->and($this->requests)->toHaveCount(1);
})->with([
	'not found'  => [['status' => 404]],
	'a redirect' => [['status' => 302, 'location' => 'https://evil.test/client.json']],
	'not JSON'   => [['body' => '<html></html>']],
	'too large'  => [['body' => (string)json_encode(claudeDocument(['padding' => str_repeat('a', 20_000)]))]],
]);

it('never connects to a private address', function (): void {
	$this->dns = ['10.0.0.5'];

	expect(fn () => $this->documents->resolve(CLAUDE_DOCUMENT, 'auth:joe'))->toThrow(ClientMetadataException::class);
	expect($this->requests)->toBe([]);
});

it('limits how many documents one user can have read', function (): void {
	$this->answer['status'] = 404;
	for ($i = 0; $i < 60; $i++) {
		expect(fn () => $this->documents->resolve("https://claude.ai/c{$i}", 'auth:joe'))->toThrow(ClientMetadataException::class);
	}
	expect(fn () => $this->documents->resolve('https://claude.ai/c60', 'auth:joe'))->toThrow(ClientMetadataException::class);

	expect($this->requests)->toHaveCount(60);
});

it('is on unless the setting turns it off', function (): void {
	expect($this->documents->enabled())->toBeTrue();

	$this->config->oauth = ['clientMetadataDocuments' => false];
	expect($this->documents->enabled())->toBeFalse();
});

it('keeps control characters out of the name and caps its length', function (): void {
	$this->answer['body'] = (string)json_encode(claudeDocument(['client_name' => "Cla\nude\u{202E} " . str_repeat('x', 300)]));

	$name = $this->documents->resolve(CLAUDE_DOCUMENT, 'auth:joe')->name;
	expect($name)->toStartWith('Claude x')
		->and(mb_strlen($name))->toBe(100);
});
