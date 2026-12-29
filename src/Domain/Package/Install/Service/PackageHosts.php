<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Install\Service;

use TotalCMS\Support\Config;

/**
 * The hosts the admin may download a package from: totalcms.co, its
 * subdomains, and whatever the operator adds in `packages.allowHosts`.
 *
 * The admin's install page can be opened by a link with the package's address
 * already filled in. Without this list, a link on any website could walk a
 * signed-in admin into installing a package its author chose. The command
 * line is not held to it: a person with a shell is already trusted.
 *
 * The setting is read on each call, not when the service is built, so a
 * change takes effect at once.
 */
readonly class PackageHosts
{
	/** Always allowed, with every subdomain. */
	public const string STORE = 'totalcms.co';

	public function __construct(private Config $config)
	{
	}

	/** @return list<string> the operator's own hosts, lower case */
	public function added(): array
	{
		$hosts = [];
		foreach ((array)($this->config->packages['allowHosts'] ?? []) as $host) {
			$host = is_string($host) ? strtolower(trim(trim($host), '[]')) : '';
			if ($host !== '') {
				$hosts[] = $host;
			}
		}

		return array_values(array_unique($hosts));
	}

	/** Whether the admin may download this address. https only. */
	public function allows(string $url): bool
	{
		$parts = parse_url($url);
		if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
			return false;
		}

		$host = self::host($url);
		if ($host === '') {
			return false;
		}

		return $host === self::STORE
			|| str_ends_with($host, '.' . self::STORE)
			|| in_array($host, $this->added(), true);
	}

	/** The address's host in lower case, or '' when it has none. */
	public static function host(string $url): string
	{
		$host = parse_url($url, PHP_URL_HOST);

		return is_string($host) ? strtolower(trim($host, '[]')) : '';
	}
}
