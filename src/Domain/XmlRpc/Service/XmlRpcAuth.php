<?php

declare(strict_types=1);

namespace TotalCMS\Domain\XmlRpc\Service;

use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Service\ApiKeyFetcher;
use TotalCMS\Domain\ApiKey\Service\ApiKeyGrants;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Auth\Login\Service\UserValidationService;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\XmlRpc\Data\XmlRpcIdentity;
use TotalCMS\Domain\XmlRpc\Transport\XmlRpcFault;
use TotalCMS\Support\Config;

/**
 * Authenticates XML-RPC calls.
 *
 * Credentials arrive inside the XML body, so no middleware can see them and
 * this runs per method instead. The `password` param is a T3 API key; the
 * `username` param is resolved to an auth user for author attribution ONLY —
 * no password is verified, which is deliberate: a password check at this path
 * would be a credential oracle at a URL bots probe by default, and T3 has no
 * login throttling to blunt it.
 */
readonly class XmlRpcAuth
{
	/**
	 * Scope path every call is checked against, regardless of which route
	 * served it. One "XML-RPC publishing" grant therefore covers both endpoint
	 * shapes and operators never reason about which URL their client uses.
	 */
	public const SCOPE_PATH = '/xmlrpc.php';

	public function __construct(
		private ApiKeyFetcher $apiKeyFetcher,
		private EditionFeatureService $editionFeatures,
		private UserValidationService $userValidation,
		private Config $config,
		private ActorContext $actors,
	) {
	}

	/**
	 * @param array<int,mixed> $params
	 * @param int              $userIndex Position of the username param
	 * @param int              $passIndex Position of the password param
	 */
	public function authenticate(array $params, int $userIndex = 1, int $passIndex = 2): XmlRpcIdentity
	{
		$username = is_string($params[$userIndex] ?? null) ? $params[$userIndex] : '';
		$password = is_string($params[$passIndex] ?? null) ? $params[$passIndex] : '';

		if ($password === '') {
			throw XmlRpcFault::badCredentials();
		}

		// The transport is always an HTTP POST regardless of which RPC operation
		// is being called, so authentication checks only the path grant here —
		// a method check at this point would consume the caller's POST grant on
		// every call (reads included) and make a GET-only key unable to
		// authenticate at all. `assertOperation()` is the sole gate on what the
		// caller may actually do.
		$apiKey = $this->apiKeyFetcher->validateKeyForPath($password, self::SCOPE_PATH);

		// A local-only key is for AI tools on the computer that made it
		// (Total CMS Studio). No desktop editor needs one, and this path
		// doesn't go through ApiKeyAuthenticator's locality check.
		if (!$apiKey instanceof ApiKeyData || $apiKey->localOnly) {
			throw XmlRpcFault::badCredentials();
		}

		if (!$this->editionFeatures->can(EditionFeature::EXTERNAL_REST_API)) {
			throw XmlRpcFault::forbidden('XML-RPC publishing requires the Pro edition or higher.');
		}

		// The endpoint has no access middleware; the key is the actor for
		// every write this call makes, limited to the collections its paths
		// name, so the storage layer refuses a write BlogRegistry let through.
		$this->actors->set(Actor::apiKey($apiKey->id, ApiKeyGrants::authority($apiKey)));

		return new XmlRpcIdentity($apiKey, $this->resolveAuthor($username, $apiKey->name));
	}

	/**
	 * The prelude of every method: who is calling, and may they perform this
	 * operation. `$httpMethod` is the REST verb the XML-RPC method maps to,
	 * checked against the API key's permitted methods.
	 *
	 * @param array<int,mixed> $params
	 */
	public function authorize(array $params, string $httpMethod, int $userIndex = 1, int $passIndex = 2): XmlRpcIdentity
	{
		$identity = $this->authenticate($params, $userIndex, $passIndex);
		$this->assertOperation($identity, $httpMethod);

		return $identity;
	}

	/**
	 * Map an RPC operation onto the key's HTTP method scopes, so a read-only key
	 * genuinely cannot delete a post.
	 */
	public function assertOperation(XmlRpcIdentity $identity, string $httpMethod): void
	{
		$allowed = $identity->apiKey->scopes['methods'] ?? [];

		if (!is_array($allowed) || !in_array(strtoupper($httpMethod), array_map(strtoupper(...), $allowed), true)) {
			throw XmlRpcFault::forbidden(sprintf(
				'This API key is not permitted to perform %s operations.',
				strtoupper($httpMethod)
			));
		}
	}

	/**
	 * Resolve a display name for the post author. A username that does not
	 * resolve must NOT fail the call — it is attribution, not authorization —
	 * and `validateUser()` throws on a miss, hence the catch.
	 */
	private function resolveAuthor(string $username, string $fallback): string
	{
		if ($username === '') {
			return $fallback;
		}

		try {
			$user = $this->userValidation->validateUser($username, (string)($this->config->auth['collection'] ?? ''));
		} catch (\Throwable) {
			return $fallback;
		}

		$name = is_string($user['name'] ?? null) ? trim($user['name']) : '';
		if ($name !== '') {
			return $name;
		}

		return is_string($user['id'] ?? null) && $user['id'] !== '' ? $user['id'] : $fallback;
	}
}
