<?php

declare(strict_types=1);

namespace TotalCMS\Domain\ApiKey\Service;

use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Which collections of users an API key reaches.
 *
 * "All collections" on a key (`*` with some methods, or the bare
 * `collections` path) means the site's content. A collection of users (one
 * on the `auth` schema or a schema that inherits from it) says who signs in
 * and who runs the site, so a key reaches one only when its paths name it
 * (`collections/auth`, `collections/members`), or when it is the operator's
 * own key (every path, every method). The operator decides it per collection.
 *
 * Asked where a key's paths are checked ({@see ApiKeyPermissionChecker}) and
 * of a route that carries its collection outside `/collections`
 * ({@see ApiKeyAuthenticator}).
 */
readonly class ApiKeyReach
{
	private const string AUTH_SCHEMA = 'auth';

	public function __construct(
		private CollectionFetcher $collections,
		private SchemaFetcher $schemas,
	) {
	}

	/**
	 * Whether the key reaches $collection as far as this rule goes. Whether
	 * its paths and methods cover the call is the path check's to say.
	 */
	public function reaches(ApiKeyData $apiKey, string $collection): bool
	{
		$collection = strtolower($collection);
		if (ApiKeyGrants::isUnlimited($apiKey) || !$this->holdsUsers($collection)) {
			return true;
		}

		$named = 'collections/' . $collection;
		foreach (ApiKeyGrants::paths($apiKey) as $path) {
			if ($path === $named || str_starts_with($path, $named . '/')) {
				return true;
			}
		}

		return false;
	}

	private function holdsUsers(string $collection): bool
	{
		$settings = $this->collections->fetchCollection($collection);

		return $settings instanceof CollectionData && $this->schemas->isOrInherits($settings->schema, self::AUTH_SCHEMA);
	}
}
