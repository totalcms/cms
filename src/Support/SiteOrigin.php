<?php

declare(strict_types=1);

namespace TotalCMS\Support;

/**
 * The site's origin (scheme + domain) as web requests saw it, kept in a file
 * so the CLI can use it.
 *
 * The domain is auto-detected from the request Host header, and the CLI has
 * neither that nor SERVER_NAME, so it used to run as the literal 'unknown':
 * the license API had no record for it, and `tcms info` reported a licensed
 * Pro site as an invalid trial. Web requests now record their origin (same
 * mechanism as the `.docroot` file next to it) and the CLI reads it back.
 * With nothing on record the CLI still runs as 'unknown', and LicenseValidator
 * then asks the license server nothing.
 * An operator who needs something else sets `domain` in config/tcms.php,
 * which overrides both.
 */
final class SiteOrigin
{
	public static function remember(string $file, string $domain, bool $https): void
	{
		if ($domain === '' || $domain === 'unknown' || self::isQuickTunnel($domain)) {
			return;
		}

		if (Config::isNonRoutableHost($domain) && !self::mayRememberLocalHost($file, $domain)) {
			return;
		}

		$origin = ($https ? 'https://' : 'http://') . $domain;

		// The latest routable domain wins (a site moved from staging to its
		// live domain follows along), but an unchanged origin costs no write
		if (is_file($file) && @file_get_contents($file) === $origin) {
			return;
		}

		@file_put_contents($file, $origin);
	}

	/**
	 * A site under development is loaded at `localhost`, a `.localhost` name
	 * or `127.0.0.1`, and is licensed as that domain (the free Development
	 * license), so the CLI has to run as it too. When none of these was
	 * remembered, every license check on the command line of a development
	 * site was made for the domain 'unknown'.
	 *
	 * Behind Docker or a proxy that does not forward Host, the same names are
	 * what a live site's requests look like from the inside. So one is kept
	 * only while no real domain is on record, and never replaces one. Any
	 * other address (a bridge or network IP) is not a development domain and
	 * is never kept: that site has to set `domain` in config/tcms.php.
	 */
	private static function mayRememberLocalHost(string $file, string $domain): bool
	{
		$host = strtolower((string)preg_replace('/:\d+$/', '', $domain));

		if ($host !== 'localhost' && $host !== '127.0.0.1' && !str_ends_with($host, '.localhost')) {
			return false;
		}

		$known = self::recall($file);

		return $known === null || Config::isNonRoutableHost($known['domain']);
	}

	/**
	 * A Cloudflare quick tunnel (a Total CMS Studio share link) gets a new
	 * random host on every start, so it can't be where the CLI points.
	 */
	private static function isQuickTunnel(string $domain): bool
	{
		$host = strtolower((string)preg_replace('/:\d+$/', '', $domain));

		return str_ends_with($host, '.trycloudflare.com');
	}

	/**
	 * The origin a command line run uses in place of what its environment
	 * gave it, or null to keep that.
	 *
	 * With no host at all it is the remembered site. With the remembered
	 * site's own host, named for one run (`HTTP_HOST=example.com tcms …`),
	 * it is the remembered scheme too: a host says nothing about http or
	 * https, and a link built without it went out as http:// on a site that
	 * answers on https. Any other host is somebody's choice and is left
	 * alone, as is one already marked https.
	 *
	 * @return array{domain: string, https: bool}|null
	 */
	public static function forCommandLine(string $file, string $domain, bool $https): ?array
	{
		$known = self::recall($file);
		if ($known === null) {
			return null;
		}

		if ($domain === 'unknown') {
			return $known;
		}

		return !$https && $known['https'] && strcasecmp($domain, $known['domain']) === 0 ? $known : null;
	}

	/**
	 * @return array{domain: string, https: bool}|null
	 */
	public static function recall(string $file): ?array
	{
		if (!is_file($file)) {
			return null;
		}

		$origin = trim((string)@file_get_contents($file));
		$parts  = parse_url($origin);
		if (!is_array($parts) || !isset($parts['host']) || $parts['host'] === '') {
			return null;
		}

		$domain = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

		return [
			'domain' => $domain,
			'https'  => ($parts['scheme'] ?? 'http') === 'https',
		];
	}
}
