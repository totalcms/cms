<?php

declare(strict_types=1);

namespace TotalCMS\Middleware\Security;

use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TotalCMS\Domain\ApiKey\Service\ApiKeyCreator;
use TotalCMS\Domain\OAuth\Data\OAuthClientData;
use TotalCMS\Domain\OAuth\Data\OAuthClientKind;
use TotalCMS\Domain\OAuth\Repository\OAuthClientRepository;
use TotalCMS\Domain\OAuth\Repository\OAuthRevocationList;
use TotalCMS\Domain\OAuth\Service\OAuthServerFactory;

/**
 * Validates Authorization: Bearer <jwt> headers via league's ResourceServer
 * and sets oauth_* request attributes (jti, user_id, scopes, client_id) for
 * downstream consumers (McpAuth, OAuthScopeEvaluator).
 *
 * League's BearerTokenValidator sets these attributes on the validated request:
 *   - oauth_access_token_id  — the JTI (used for revocation checks)
 *   - oauth_client_id        — the client identifier (aud[0])
 *   - oauth_user_id          — the user identifier (sub claim)
 *   - oauth_scopes           — array of scope strings
 *
 * Requests WITHOUT a Bearer header pass through unchanged — subsequent
 * middleware in the chain (ApiKeyAuthenticator, session auth) handle those.
 * The presence of the Bearer header is the sole trigger.
 *
 * On Bearer failure (invalid signature, expired, revoked jti, or a client
 * that has since been deleted), returns RFC 6750-compliant 401 with
 * WWW-Authenticate: Bearer realm="T3", error="invalid_token" and a JSON
 * error body.
 */
readonly class OAuthBearerMiddleware implements MiddlewareInterface
{
	public function __construct(
		private OAuthServerFactory $serverFactory,
		private OAuthRevocationList $revocationList,
		private OAuthClientRepository $clients,
	) {
	}

	#[\Override]
	public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		$auth = $request->getHeaderLine('Authorization');
		if ($auth === '' || !str_starts_with(strtolower($auth), 'bearer ')) {
			return $handler->handle($request);
		}

		// An API key sent as Bearer — the first way the API key docs show —
		// is not a JWT. Leave it to ApiKeyAuthenticator, which refuses an
		// unknown key with 401, so a bogus one never passes as anonymous.
		if (str_starts_with(substr($auth, 7), ApiKeyCreator::KEY_PREFIX)) {
			return $handler->handle($request);
		}

		// Build the resource server lazily — only when a Bearer header is
		// actually present. If OAuth keys haven't been generated on this
		// install (fresh deploy, no `tcms oauth:setup` yet), CryptKey throws
		// "Invalid key supplied". We can't validate the token without keys,
		// so the only correct response is 401 — but we must NOT 500 the
		// request when there's no Bearer header at all (the normal case).
		try {
			$resourceServer = $this->serverFactory->buildResourceServer();
		} catch (\Throwable) {
			return new Response(401)
				->withHeader('WWW-Authenticate', 'Bearer realm="T3", error="invalid_token"');
		}

		try {
			$validated = $resourceServer->validateAuthenticatedRequest($request);
		} catch (OAuthServerException $e) {
			$response = new Response(401)
				->withHeader('WWW-Authenticate', 'Bearer realm="T3", error="invalid_token"');

			return $e->generateHttpResponse($response);
		}

		$jti = (string)$validated->getAttribute('oauth_access_token_id', '');
		if ($jti !== '' && $this->revocationList->isRevoked($jti)) {
			return $this->invalidToken('token revoked', 'The access token has been revoked.');
		}

		// Deleting a client drops its grants, so its refresh token stops
		// working, but an access token is a self-contained JWT and would
		// otherwise stay good until it expires (an hour by default).
		$clientId = (string)$validated->getAttribute('oauth_client_id', '');
		$client   = $this->clients->find($clientId);
		if (!$client instanceof OAuthClientData || $this->predates(substr($auth, 7), $client)) {
			return $this->invalidToken('client removed', 'The OAuth client this token was issued to no longer exists.');
		}

		return $handler->handle($validated);
	}

	/**
	 * A client with a metadata document comes back under the same id after it
	 * was deleted, once someone connects it again. Tokens from before that
	 * must stay dead, so one issued before the client was stored is refused.
	 *
	 * @param string $jwt already validated, so its payload can be trusted
	 */
	private function predates(string $jwt, OAuthClientData $client): bool
	{
		if ($client->kind() !== OAuthClientKind::Document) {
			return false;
		}

		$payload = json_decode((string)base64_decode(strtr(explode('.', trim($jwt))[1] ?? '', '-_', '+/'), true), true);
		$issued  = is_array($payload) && is_numeric($payload['iat'] ?? null) ? (float)$payload['iat'] : 0.0;

		return $issued < (float)strtotime($client->createdAt);
	}

	private function invalidToken(string $reason, string $description): ResponseInterface
	{
		return new Response(401)
			->withHeader('Content-Type', 'application/json')
			->withHeader(
				'WWW-Authenticate',
				sprintf('Bearer realm="T3", error="invalid_token", error_description="%s"', $reason),
			)
			->withBody(Stream::create(json_encode([
				'error'             => 'invalid_token',
				'error_description' => $description,
			]) ?: '{}'));
	}
}
