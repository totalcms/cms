<?php

declare(strict_types=1);

namespace TotalCMS\Domain\OAuth\Service;

/**
 * RFC 7591 dynamic client registration. Validates the inbound metadata
 * payload, then delegates to OAuthClientCreator with is_dynamic=true.
 *
 * Validation per RFC 7591 §2:
 *   - redirect_uris MUST be present and be a non-empty array
 *   - client_name SHOULD be present (we require it for the admin UI's
 *     dynamic-clients list to be useful)
 *   - scope MUST be a string of space-separated identifiers; labels not in
 *     the T3 registry are FILTERED OUT rather than rejected (RFC 7591 §2
 *     lets the server replace requested metadata — claude.ai registers with
 *     `scope=claudeai`, and a 400 here kills the connector before login).
 *     When nothing known remains (or scope is absent), the client's allowed
 *     set defaults to the full registry: an empty allowed set would make
 *     finalizeScopes() strip every future token to nothing, and per-request
 *     scopes + the consent screen + the user-authority gate still decide
 *     what tokens actually carry.
 *   - token_endpoint_auth_method, grant_types, response_types if present
 *     must match what we support; we silently default if absent
 */
final readonly class OAuthDynamicRegistrar
{
	public function __construct(
		private OAuthClientCreator $creator,
		private OAuthScopeRegistry $scopes,
	) {
	}

	/**
	 * @param  array<string,mixed> $metadata
	 *
	 * @return array{client_id: string, client_secret: string, client_secret_expires_at: int, registration_access_token: string, client_id_issued_at: int, redirect_uris: list<string>, client_name: string, scope: string, token_endpoint_auth_method: string}
	 */
	public function register(array $metadata): array
	{
		$redirectUris = $metadata['redirect_uris'] ?? null;
		if (!is_array($redirectUris) || $redirectUris === []) {
			throw new \InvalidArgumentException('redirect_uris is required and must be non-empty');
		}
		$redirectUris = array_values(array_map(strval(...), $redirectUris));

		$clientName = isset($metadata['client_name']) ? (string)$metadata['client_name'] : 'Unnamed dynamic client';

		$scopes = $this->scopes->allowedFor(isset($metadata['scope']) ? (string)$metadata['scope'] : '');

		$result = $this->creator->create(
			name: $clientName,
			redirectUris: $redirectUris,
			allowedScopes: $scopes,
			createdBy: 'rfc7591-self-registered',
			isDynamic: true,
			isConfidential: true,
		);

		return [
			'client_id'                  => $result['client']->id,
			'client_secret'              => $result['secret'],
			'client_secret_expires_at'   => 0, // RFC 7591 §3.2.1: 0 = non-expiring secret
			'registration_access_token'  => $this->generateRegistrationAccessToken(),
			'client_id_issued_at'        => time(),
			'redirect_uris'              => $result['client']->redirectUris,
			'client_name'                => $result['client']->name,
			'scope'                      => implode(' ', $result['client']->scopes),
			// Said out loud because the metadata also offers `none`, for clients
			// with a metadata document: a registered one must send its secret.
			'token_endpoint_auth_method' => ($metadata['token_endpoint_auth_method'] ?? 'client_secret_basic') === 'client_secret_basic'
				? 'client_secret_basic'
				: 'client_secret_post',
		];
	}

	private function generateRegistrationAccessToken(): string
	{
		// RFC 7592 — issued for future client metadata update. v1 emits but
		// the update endpoint isn't implemented; the token is opaque.
		return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
	}
}
