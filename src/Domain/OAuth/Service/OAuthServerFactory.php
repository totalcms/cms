<?php

declare(strict_types=1);

namespace TotalCMS\Domain\OAuth\Service;

use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;
use League\OAuth2\Server\ResourceServer;
use TotalCMS\Domain\OAuth\Adapter\LeagueAccessTokenRepository;
use TotalCMS\Domain\OAuth\Adapter\LeagueAuthCodeRepository;
use TotalCMS\Domain\OAuth\Adapter\LeagueClientRepository;
use TotalCMS\Domain\OAuth\Adapter\LeagueRefreshTokenRepository;
use TotalCMS\Domain\OAuth\Adapter\LeagueScopeRepository;
use TotalCMS\Domain\OAuth\Adapter\LoopbackAuthCodeGrant;
use TotalCMS\Support\Config;

/**
 * Assembles league's AuthorizationServer and ResourceServer wired with
 * T3's six adapter repositories and configuration from $config->oauth[].
 */
class OAuthServerFactory
{
	public function __construct(
		private readonly LeagueClientRepository $clients,
		private readonly LeagueAccessTokenRepository $accessTokens,
		private readonly LeagueRefreshTokenRepository $refreshTokens,
		private readonly LeagueAuthCodeRepository $authCodes,
		private readonly LeagueScopeRepository $scopes,
		private readonly Config $config,
	) {
	}

	public function buildAuthorizationServer(): AuthorizationServer
	{
		$privateKey    = $this->loadSigningKey();
		$encryptionKey = $this->encryptionKey();

		$server = new AuthorizationServer(
			$this->clients,
			$this->accessTokens,
			$this->scopes,
			$privateKey,
			$encryptionKey,
		);

		// Clients that send no `scope` parameter would otherwise be issued
		// scope-less tokens, which McpAuth rejects with insufficient_scope on
		// every MCP call — the caller authenticates fine and then hits a wall
		// of 403s. Default such grants to the read-only baseline so a spec-lax
		// client lands on a working least-privilege token. Operators override
		// (or disable with '') via oauth.defaultScope. Must be set on the
		// SERVER before enableGrantType(): league propagates the server value
		// onto every grant there, clobbering any per-grant setDefaultScope().
		// Refresh grants are unaffected either way — league defaults a refresh
		// request's scopes to the original token's scopes, not defaultScope.
		$defaultScope = (string)($this->config->oauth['defaultScope'] ?? 'cms:read mcp:tools mcp:resources mcp:prompts');
		if ($defaultScope !== '') {
			$server->setDefaultScope($defaultScope);
		}

		$authCodeGrant = new LoopbackAuthCodeGrant(
			$this->authCodes,
			$this->refreshTokens,
			new \DateInterval((string)$this->config->oauth['authCodeTtl']),
		);
		$authCodeGrant->setRefreshTokenTTL(new \DateInterval((string)$this->config->oauth['refreshTokenTtl']));

		// Strip the `plain` PKCE verifier. AuthCodeGrant's constructor
		// unconditionally registers both S256 and plain verifiers; the
		// codeChallengeVerifiers property is private so reflection is
		// the only way to remove plain after construction. We require
		// S256 only — `plain` would let an attacker who steals an
		// authorization code use it directly without the verifier.
		$verifiersProp = new \ReflectionClass(AuthCodeGrant::class)
			->getProperty('codeChallengeVerifiers');
		/** @var array<string,mixed> $verifiers */
		$verifiers = $verifiersProp->getValue($authCodeGrant);
		unset($verifiers['plain']);
		$verifiersProp->setValue($authCodeGrant, $verifiers);

		$server->enableGrantType(
			$authCodeGrant,
			new \DateInterval((string)$this->config->oauth['accessTokenTtl']),
		);

		$refreshGrant = new RefreshTokenGrant($this->refreshTokens);
		$refreshGrant->setRefreshTokenTTL(new \DateInterval((string)$this->config->oauth['refreshTokenTtl']));
		$server->enableGrantType(
			$refreshGrant,
			new \DateInterval((string)$this->config->oauth['accessTokenTtl']),
		);

		return $server;
	}

	public function buildResourceServer(): ResourceServer
	{
		// Public keys are public — operator-readable / world-readable is the
		// expected posture. league's CryptKey enforces a strict 0400/0440/
		// 0600/0640/0660 allowlist that doesn't accommodate the typical 0644
		// shipped by `tcms oauth:setup`. The third arg disables the check on
		// the public key only; the private key (in buildAuthorizationServer)
		// still gets the full league enforcement.
		$publicKey = new CryptKey((string)$this->config->oauth['publicKeyPath'], null, false);

		return new ResourceServer($this->accessTokens, $publicKey);
	}

	/**
	 * Load the OAuth signing key, translating league's cryptic
	 * `LogicException('Invalid key supplied')` into a clear operator-facing
	 * error. That exception fires when the signing key is missing, unreadable,
	 * or malformed — i.e. the operator never ran `tcms oauth:setup` — and as a
	 * raw LogicException it surfaced in Sentry as an unactionable crash on
	 * `/oauth/authorize`. Rethrowing as a RuntimeException with guidance lets
	 * SentryMiddleware classify it as operator misconfiguration, not a bug.
	 */
	private function loadSigningKey(): CryptKey
	{
		try {
			return new CryptKey((string)$this->config->oauth['signingKeyPath']);
		} catch (\LogicException $e) {
			throw new \RuntimeException(
				'OAuth signing key is missing or invalid. Run `tcms oauth:setup` to generate the OAuth keypair.',
				0,
				$e,
			);
		}
	}

	/**
	 * The deterministic symmetric key League encrypts auth-code and refresh
	 * token payloads with (Defuse\Crypto\Crypto::encryptWithPassword): the hex
	 * SHA-256 of the signing PEM, printable and stable as long as the key file
	 * does not change. TokenRevoker decrypts refresh tokens with the same key,
	 * so the derivation lives here and nowhere else.
	 */
	public function encryptionKey(): string
	{
		$keyPath = (string)$this->config->oauth['signingKeyPath'];
		if (!is_file($keyPath)) {
			return '';
		}

		return hash('sha256', (string)file_get_contents($keyPath));
	}
}
