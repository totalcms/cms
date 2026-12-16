<?php

declare(strict_types=1);

namespace TotalCMS\Domain\OAuth\Data;

/**
 * What an app says about itself (RFC 7591 §2), read the same way whether it
 * registers or names itself with a metadata document. The consent screen
 * shows these values, and anyone can send them.
 */
final readonly class ClientMetadata
{
	private const int MAX_NAME_LENGTH = 100;

	/** This computer. parse_url() leaves the brackets on an IPv6 host. */
	public const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

	/** One printable line, or '' when there is no usable name. */
	public static function name(mixed $name): string
	{
		if (!is_string($name)) {
			return '';
		}

		return trim(mb_substr(trim((string)preg_replace('/\p{C}+/u', '', $name)), 0, self::MAX_NAME_LENGTH));
	}

	/**
	 * @throws \InvalidArgumentException when there is none, or one is not allowed
	 *
	 * @return list<string>
	 */
	public static function redirectUris(mixed $uris): array
	{
		if (!is_array($uris) || $uris === []) {
			throw new \InvalidArgumentException('redirect_uris is required and must be non-empty');
		}

		$valid = [];
		foreach ($uris as $uri) {
			$uri = is_string($uri) ? $uri : '';
			self::assertRedirectUri($uri);
			$valid[] = $uri;
		}

		return $valid;
	}

	/** The space-separated scopes as sent; OAuthScopeRegistry decides which are allowed. */
	public static function scope(mixed $scope): string
	{
		return is_string($scope) ? $scope : '';
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public static function assertRedirectUri(string $uri): void
	{
		$parts = parse_url($uri);
		if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
			throw new \InvalidArgumentException("Invalid redirect URI: {$uri}");
		}

		// Any scheme but http is fine: https, and the custom schemes
		// (claude://, cursor://) of apps on the user's own computer.
		if (strtolower($parts['scheme']) === 'http' && !in_array(strtolower($parts['host']), self::LOOPBACK_HOSTS, true)) {
			throw new \InvalidArgumentException("Redirect URI must be HTTPS (or http://localhost for dev): {$uri}");
		}
	}
}
