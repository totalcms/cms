<?php

declare(strict_types=1);

namespace TotalCMS\Domain\OAuth\Service;

use TotalCMS\Domain\OAuth\Data\ClientMetadata;
use TotalCMS\Domain\OAuth\Data\OAuthClientData;
use TotalCMS\Domain\OAuth\Exception\ClientMetadataException;
use TotalCMS\Domain\OAuth\Repository\OAuthClientRepository;
use TotalCMS\Domain\Security\RateLimit\RateLimiter;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpResponse;
use TotalCMS\Support\PublicHttpClient;

/**
 * Clients that identify themselves with a Client ID Metadata Document (CIMD,
 * draft-ietf-oauth-client-id-metadata-document): the client id is an https
 * URL, and the JSON there names the client and its redirect URIs. Claude,
 * ChatGPT and VS Code prefer it to registering (RFC 7591) where a server
 * offers it.
 *
 * The client a document describes is stored under its URL like any other, so
 * the token endpoint, the bearer check and the admin pages need no fetch.
 * Only {@see resolve()} reads a document, and only OAuthAuthorizeAction calls
 * it, for a signed-in user: a stranger cannot make this server fetch a URL or
 * store a client.
 *
 * These clients hold no secret. `private_key_jwt` is not supported, so a
 * document must allow `none`; PKCE and the redirect URIs protect the code.
 */
final readonly class ClientMetadataDocuments
{
	/**
	 * How long a stored copy is used before the document is read again. The
	 * HTTP client does not hand over cache headers, so this is the shortest
	 * lifetime seen in practice (claude.ai sends max-age=300).
	 */
	private const int FRESH_SECONDS = 300;

	/** Far above a real document (claude.ai's is 342 bytes); the draft suggests 5 KB. */
	private const int MAX_BYTES = 16_384;

	/** Documents one user may have read per hour. */
	private const int READS_PER_HOUR = 60;

	public function __construct(
		private OAuthClientRepository $clients,
		private OAuthScopeRegistry $scopes,
		private PublicHttpClient $http,
		private RateLimiter $limiter,
		private OAuthActivityLogger $activityLogger,
		private Config $config,
	) {
	}

	public function enabled(): bool
	{
		return (bool)($this->config->oauth['clientMetadataDocuments'] ?? true);
	}

	/**
	 * The client a document describes, read again when the stored copy is old.
	 *
	 * @param string $user who asks, for the limit on reads
	 *
	 * @throws ClientMetadataException when it cannot be read or is not acceptable
	 */
	public function resolve(string $url, string $user): OAuthClientData
	{
		if (!OAuthClientData::isDocumentUrl($url)) {
			throw new ClientMetadataException('The client ID is not a valid metadata document URL.');
		}

		$stored = $this->clients->find($url);
		if ($stored instanceof OAuthClientData && $this->isFresh($stored)) {
			return $stored;
		}

		if (!$this->limiter->attempt('oauth-client-metadata', $user, self::READS_PER_HOUR, 3600)->allowed) {
			throw new ClientMetadataException('Too many apps were looked up from this account. Try again in an hour.');
		}

		$now    = gmdate('c');
		$client = $this->clientFrom($this->read($url), $url, $stored instanceof OAuthClientData ? $stored->createdAt : $now, $now);
		$this->clients->save($client);
		if (!$stored instanceof OAuthClientData) {
			$this->activityLogger->clientCreated($client->id, $client->name, $client->isDynamic, $client->createdBy);
		}

		return $client;
	}

	private function isFresh(OAuthClientData $client): bool
	{
		$refreshed = strtotime($client->refreshedAt);

		return $refreshed !== false && $refreshed > time() - self::FRESH_SECONDS;
	}

	/**
	 * Redirects are not followed: the document must be at the URL that names it.
	 *
	 * @return array<string,mixed>
	 */
	private function read(string $url): array
	{
		try {
			$response = $this->http->get($url, [
				'timeout'       => 5,
				'max_bytes'     => self::MAX_BYTES,
				'max_redirects' => 0,
				'headers'       => ['Accept' => 'application/json'],
			]);
		} catch (\RuntimeException $e) {
			throw $this->unreadable($url, $e->getMessage());
		}

		$document = $this->decode($response);
		if ($document === null) {
			throw $this->unreadable($url, 'HTTP ' . $response->statusCode . ', ' . strlen($response->body) . ' bytes, not a JSON document');
		}

		return $document;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private function decode(HttpResponse $response): ?array
	{
		return $response->statusCode === 200 && strlen($response->body) < self::MAX_BYTES ? $response->json() : null;
	}

	/**
	 * @param array<string,mixed> $document
	 */
	private function clientFrom(array $document, string $url, string $createdAt, string $now): OAuthClientData
	{
		if (($document['client_id'] ?? null) !== $url) {
			throw $this->unacceptable($url, 'its client_id is not its own URL');
		}

		$name = ClientMetadata::name($document['client_name'] ?? null);
		if ($name === '') {
			throw $this->unacceptable($url, 'it has no client_name');
		}

		if (isset($document['client_secret']) || !$this->allowsNoSecret($document)) {
			throw $this->unacceptable($url, 'it does not allow the token endpoint auth method "none"');
		}

		try {
			$redirectUris = ClientMetadata::redirectUris($document['redirect_uris'] ?? null);
		} catch (\InvalidArgumentException) {
			throw $this->unacceptable($url, 'it lists no redirect_uris, or one that is not allowed');
		}

		return new OAuthClientData(
			id: $url,
			name: $name,
			secretHash: '',
			redirectUris: $redirectUris,
			scopes: $this->scopes->allowedFor(ClientMetadata::scope($document['scope'] ?? null)),
			isDynamic: true,
			isConfidential: false,
			createdAt: $createdAt,
			createdBy: 'client-id-metadata-document',
			refreshedAt: $now,
		);
	}

	/**
	 * ChatGPT names `private_key_jwt` as its method and lists `none` in the
	 * plural field, so both are read.
	 *
	 * @param array<string,mixed> $document
	 */
	private function allowsNoSecret(array $document): bool
	{
		return ($document['token_endpoint_auth_method'] ?? 'none') === 'none'
			|| in_array('none', (array)($document['token_endpoint_auth_methods_supported'] ?? []), true);
	}

	/**
	 * The reason goes to the log only. Shown to the user, it would tell them
	 * which hosts this server can reach.
	 */
	private function unreadable(string $url, string $reason): ClientMetadataException
	{
		$this->activityLogger->clientMetadataRejected($url, $reason);

		return new ClientMetadataException(sprintf(
			'This site could not read the app\'s details from %s. If the server blocks outgoing requests, an admin can turn off Client ID Metadata Documents in Settings → OAuth Server.',
			(string)parse_url($url, PHP_URL_HOST),
		));
	}

	private function unacceptable(string $url, string $reason): ClientMetadataException
	{
		$this->activityLogger->clientMetadataRejected($url, $reason);

		return new ClientMetadataException(sprintf('The app\'s details at %s cannot be used: %s.', (string)parse_url($url, PHP_URL_HOST), $reason));
	}
}
