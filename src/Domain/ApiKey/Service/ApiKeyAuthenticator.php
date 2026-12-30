<?php

declare(strict_types=1);

namespace TotalCMS\Domain\ApiKey\Service;

use Psr\Http\Message\ServerRequestInterface;
use Slim\Interfaces\RouteInterface;
use Slim\Routing\RouteContext;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Support\Config;

/**
 * API Key Authenticator Service.
 *
 * Centralized service for extracting and validating API keys from requests.
 * Used by both ApiKeyAuthMiddleware and DualAuthMiddleware.
 */
readonly class ApiKeyAuthenticator
{
	public function __construct(
		private ApiKeyFetcher $apiKeyFetcher,
		private Config $config,
		private ApiKeyReach $reach,
	) {
	}

	/**
	 * Check if the request has an API key header (Authorization: Bearer or X-API-Key).
	 */
	public function hasApiKeyHeader(ServerRequestInterface $request): bool
	{
		$authHeader = $request->getHeaderLine('Authorization');

		// Check for Authorization: Bearer header
		if ($authHeader !== '' && str_starts_with($authHeader, 'Bearer ')) {
			return true;
		}

		// Check for X-API-Key header
		return $request->hasHeader('X-API-Key');
	}

	/**
	 * Authenticate request using API key from Authorization header or X-API-Key header.
	 *
	 * @return ApiKeyData|null Returns the API key data if valid, null otherwise
	 */
	public function authenticate(ServerRequestInterface $request): ?ApiKeyData
	{
		$apiKey = $this->extractApiKey($request);

		// No API key found in either header
		if ($apiKey === '') {
			return null;
		}

		// Get the route path by stripping the API base path from the full URL
		$path = $this->stripBasePath($request);

		// Validate the API key with method and path permissions
		$method = $request->getMethod();

		return $this->onlyWhereAllowed($this->reachingRoute($this->apiKeyFetcher->validateKey($apiKey, $method, $path), $request), $request);
	}

	/**
	 * The key, when it reaches the collection the route is about. A route's
	 * collection is always its `collection` argument, wherever it sits in
	 * the path (`/upload/{collection}/...`), so a key allowed the path is
	 * still asked whether it reaches a collection of users
	 * ({@see ApiKeyReach}).
	 */
	private function reachingRoute(?ApiKeyData $apiKey, ServerRequestInterface $request): ?ApiKeyData
	{
		$route      = $request->getAttribute(RouteContext::ROUTE);
		$collection = $route instanceof RouteInterface ? (string)$route->getArgument('collection', '') : '';

		return $apiKey instanceof ApiKeyData && $collection !== '' && !$this->reach->reaches($apiKey, $collection) ? null : $apiKey;
	}

	/**
	 * Whether $request carries a key this site knows and accepts from here,
	 * whatever the key grants. After authenticate() has refused a request,
	 * this tells a wrong key (answer 401) from a right key that does not
	 * grant the call (answer 403), which the caller fixes in a different place.
	 */
	public function carriesKnownKey(ServerRequestInterface $request): bool
	{
		$apiKey = $this->extractApiKey($request);

		return $apiKey !== '' && $this->onlyWhereAllowed($this->apiKeyFetcher->findKey($apiKey), $request) instanceof ApiKeyData;
	}

	/**
	 * The key on $request, checked against its path but not its HTTP method:
	 * for surfaces where every call is one method whatever it does (MCP is
	 * always POST). The surface applies the key's methods per operation
	 * instead ({@see ApiKeyGrants}).
	 */
	public function authenticateIgnoringMethod(ServerRequestInterface $request): ?ApiKeyData
	{
		$apiKey = $this->extractApiKey($request);

		return $apiKey === '' ? null : $this->onlyWhereAllowed($this->reachingRoute($this->apiKeyFetcher->validateKeyForPath($apiKey, $this->stripBasePath($request)), $request), $request);
	}

	/** Headers a proxy adds when it passes a request on from elsewhere. */
	private const array FORWARDING_HEADERS = ['X-Forwarded-For', 'X-Forwarded-Host', 'X-Real-IP', 'Forwarded', 'Via', 'CF-Connecting-IP'];

	/**
	 * Whether $request may use a local-only key. All of these must hold:
	 *
	 * - The server accepts local-only keys: it sets TCMS_LOCAL_KEYS=1, as
	 *   Total CMS Studio's does. A live server behind a proxy on the same
	 *   machine sees a loopback peer and often a Host of localhost, so the
	 *   request alone can't tell it apart; the server has to opt in.
	 * - No proxy forwarded it.
	 * - The socket peer is loopback AND the Host names this computer. The
	 *   peer alone passes a Studio share, where cloudflared connects from
	 *   loopback carrying the public Host; the Host alone is the caller's to
	 *   choose.
	 */
	public static function isLocalRequest(ServerRequestInterface $request): bool
	{
		$server = $request->getServerParams();
		if ((string)($server['TCMS_LOCAL_KEYS'] ?? '') !== '1') {
			return false;
		}
		foreach (self::FORWARDING_HEADERS as $header) {
			if ($request->hasHeader($header)) {
				return false;
			}
		}
		$peer = (string)($server['REMOTE_ADDR'] ?? '');
		$host = $request->getHeaderLine('Host');
		$host = strtolower($host !== '' ? $host : $request->getUri()->getHost());

		return self::isLoopback($peer) && self::namesThisComputer($host);
	}

	private static function isLoopback(string $ip): bool
	{
		if ($ip === '::1') {
			return true;
		}

		return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && str_starts_with($ip, '127.');
	}

	private static function namesThisComputer(string $host): bool
	{
		// [::1]:8780 -> ::1, shop.localhost:8780 -> shop.localhost
		if (preg_match('/^\[(.+)\](?::\d+)?$/', $host, $match) === 1) {
			$host = $match[1];
		} elseif (substr_count($host, ':') === 1) {
			$host = substr($host, 0, (int)strpos($host, ':'));
		}

		return $host === 'localhost' || str_ends_with($host, '.localhost') || self::isLoopback($host);
	}

	/** The message for a known key that does not grant the request's method and path. */
	public static function notGrantedMessage(ServerRequestInterface $request): string
	{
		return 'This API key does not allow ' . $request->getMethod() . ' on this endpoint. Check its methods and endpoints in Utilities → API Keys.';
	}

	/** $apiKey, unless it is local-only and $request came from elsewhere. */
	private function onlyWhereAllowed(?ApiKeyData $apiKey, ServerRequestInterface $request): ?ApiKeyData
	{
		if ($apiKey instanceof ApiKeyData && $apiKey->localOnly && !self::isLocalRequest($request)) {
			return null;
		}

		return $apiKey;
	}

	/**
	 * The key in the request headers: Authorization: Bearer first, then
	 * X-API-Key. Empty when neither carries one.
	 */
	private function extractApiKey(ServerRequestInterface $request): string
	{
		// Try Authorization: Bearer first (standard)
		$authHeader = $request->getHeaderLine('Authorization');
		if ($authHeader !== '' && str_starts_with($authHeader, 'Bearer ')) {
			return substr($authHeader, 7); // Remove "Bearer " prefix
		}

		// Fallback to X-API-Key header if no valid Bearer token (convenience)
		if ($request->hasHeader('X-API-Key')) {
			return $request->getHeaderLine('X-API-Key');
		}

		return '';
	}

	/**
	 * Strip the API base path from the request path.
	 *
	 * Config->api contains the full URL (e.g., "https://demo.totalcms.test/rw_common/plugins/stacks/tcms")
	 * We parse it to get just the path part, then strip that from the request path.
	 */
	private function stripBasePath(ServerRequestInterface $request): string
	{
		$fullPath = $request->getUri()->getPath();
		$path     = $fullPath;

		// Parse the API URL to get just the path portion
		$parsedApi = parse_url($this->config->api);
		if (isset($parsedApi['path']) && $parsedApi['path'] !== '') {
			$apiPath = rtrim($parsedApi['path'], '/');
			// Strip the API base path from the request path
			if (str_starts_with($fullPath, $apiPath)) {
				$path = substr($fullPath, strlen($apiPath));
			}
		}

		return $path;
	}
}
