<?php

declare(strict_types=1);

namespace TotalCMS\Domain\OAuth\Service;

use TotalCMS\Domain\OAuth\Data\OAuthScopeData;
use TotalCMS\Support\Config;

/**
 * Emits RFC 8414 OAuth 2.0 Authorization Server Metadata.
 *
 * Read by AI clients (Claude, Cursor) before initiating an OAuth
 * flow to discover endpoints + supported scopes + supported grant
 * types.
 */
final readonly class OAuthDiscoveryProvider
{
	public function __construct(
		private Config $config,
		private OAuthScopeRegistry $scopes,
	) {
	}

	/**
	 * `$issuer` lets the caller pin the advertised issuer — used by the
	 * RFC 8414 §3.1 path-suffixed well-known route, whose clients verify the
	 * returned `issuer` matches the one they queried. Callers MUST have
	 * validated it as a base path this install actually answers at (see
	 * OAuthDiscoveryAction); every endpoint below is built from it, so an
	 * unchecked value would let a caller point them anywhere on this host.
	 * Defaults to this install's own resolved issuer when omitted.
	 *
	 * @return array<string,mixed>
	 */
	public function metadata(?string $issuer = null): array
	{
		$issuer ??= $this->resolveIssuer();
		$grantTypes = (array)($this->config->oauth['allowedGrantTypes'] ?? ['authorization_code', 'refresh_token']);
		$dynamic    = (bool)($this->config->oauth['dynamicRegistration'] ?? false);

		$meta = [
			'issuer'                                => $issuer,
			'authorization_endpoint'                => $issuer . '/oauth/authorize',
			'token_endpoint'                        => $issuer . '/oauth/token',
			'revocation_endpoint'                   => $issuer . '/oauth/revoke',
			'jwks_uri'                              => $issuer . '/.well-known/jwks.json',
			'scopes_supported'                      => array_map(fn (OAuthScopeData $s): string => $s->identifier, $this->scopes->all()),
			'response_types_supported'              => ['code'],
			'grant_types_supported'                 => array_values($grantTypes),
			'code_challenge_methods_supported'      => (array)($this->config->oauth['pkceMethods'] ?? ['S256']),
			'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
		];

		// Clients take both lines together: with them Claude and ChatGPT name
		// themselves by URL and stop registering. Such a client has no secret,
		// so `none` must be on the list.
		if ((bool)($this->config->oauth['clientMetadataDocuments'] ?? true)) {
			$meta['client_id_metadata_document_supported']   = true;
			$meta['token_endpoint_auth_methods_supported'][] = 'none';
		}

		if ($dynamic) {
			$meta['registration_endpoint'] = $issuer . '/oauth/register';
		}

		return $meta;
	}

	/**
	 * RFC 9728 OAuth 2.0 Protected Resource Metadata.
	 *
	 * Served at `/.well-known/oauth-protected-resource` and pointed to by the MCP
	 * endpoint's `WWW-Authenticate: ... resource_metadata="..."` challenge, so a
	 * client that hits a 401 can discover which authorization server protects this
	 * resource. T3 is its own authorization server, so `authorization_servers`
	 * lists this issuer.
	 *
	 * Built here, like metadata(), rather than through the MCP SDK's
	 * ProtectedResourceMetadata: from mcp/sdk 0.9 that object refuses a
	 * plain-http resource or issuer outside loopback (so dev and test installs
	 * on http://*.test could not serve it at all) and drops
	 * `bearer_methods_supported`.
	 *
	 * `$resource` lets callers override the advertised resource identifier —
	 * used by the RFC 9728 §3 path-suffixed well-known route, whose clients
	 * verify the returned `resource` matches the identifier they queried.
	 * Defaults to T3's own API root when omitted.
	 */
	/**
	 * @return array<string,mixed>
	 */
	public function protectedResourceMetadata(?string $resource = null): array
	{
		$resource ??= rtrim($this->config->url, '/') . rtrim($this->config->api, '/');

		$meta = [
			'bearer_methods_supported' => ['header'],
			'authorization_servers'    => [$this->resolveIssuer()],
		];

		$scopes = array_values(array_unique(array_map(fn (OAuthScopeData $s): string => $s->identifier, $this->scopes->all())));
		if ($scopes !== []) {
			$meta['scopes_supported'] = $scopes;
		}

		$meta['resource'] = $resource;

		return $meta;
	}

	private function resolveIssuer(): string
	{
		// Prefer explicit oauth.jwtIssuer (operator supplies a full URL); fall
		// back to $config->url which holds T3's canonical scheme+host.
		$issuer = (string)($this->config->oauth['jwtIssuer'] ?? '');
		if ($issuer !== '') {
			return rtrim($issuer, '/');
		}

		// $config->url is scheme+host only — it does NOT carry the subpath the
		// app is mounted under. On a subpath install (e.g. /tcms) the OAuth
		// routes live at {host}/tcms/oauth/*, so the discovery document must
		// advertise that base or clients hit 404s. $config->api is that mount
		// prefix ('' for a root install, '/tcms' for a subfolder install).
		return rtrim($this->config->url, '/') . rtrim($this->config->api, '/');
	}
}
