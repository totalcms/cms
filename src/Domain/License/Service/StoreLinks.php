<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Service;

use TotalCMS\Support\Config;

/**
 * The totalcms.co pages a license is bought, renewed and managed on, for this
 * site's domain.
 *
 * Every purchase happens on totalcms.co, never in the admin. A link carries
 * the domain so the purchase lands on this domain's license, and nothing
 * else: no license key and no token. The host is Config::STORE_URL and no
 * setting changes it. The paths are the license manager's own (its
 * `StoreLinks`), so a change there is a change here.
 */
final readonly class StoreLinks
{
	public function __construct(private Config $config)
	{
	}

	/** The prices. A license bought from there goes on this domain. */
	public function pricing(): string
	{
		return $this->to('/pricing');
	}

	public function upgrade(): string
	{
		return $this->to('/buy/tcms-upgrade');
	}

	public function renew(): string
	{
		return $this->to('/buy/renew');
	}

	public function marketplace(): string
	{
		return $this->to('/marketplace');
	}

	/** This domain's license in the customer's account. It asks for a sign-in. */
	public function manage(): string
	{
		return $this->to('/account/licenses');
	}

	/**
	 * A product's page, from the address the catalog gives for it, with this
	 * domain added. An address that is not an https page of the store is not
	 * linked at all: the answer is `#`.
	 */
	public function product(string $url): string
	{
		if (!str_starts_with($url, Config::STORE_URL . '/') || preg_match('/[\s<>"\'\\\\]/', $url) === 1) {
			return '#';
		}

		$domain = $this->domain();
		if ($domain === '') {
			return $url;
		}

		$parts    = explode('#', $url, 2);
		$page     = $parts[0];
		$fragment = isset($parts[1]) ? '#' . $parts[1] : '';

		return $page . (str_contains($page, '?') ? '&' : '?') . 'domain=' . rawurlencode($domain) . $fragment;
	}

	/**
	 * Every link the License screen can show, by button name.
	 *
	 * @return array{buy:string, upgrade:string, renew:string, marketplace:string, manage:string}
	 */
	public function all(): array
	{
		return [
			'buy'         => $this->pricing(),
			'upgrade'     => $this->upgrade(),
			'renew'       => $this->renew(),
			'marketplace' => $this->marketplace(),
			'manage'      => $this->manage(),
		];
	}

	/**
	 * This site's domain as the license manager writes it, or nothing when
	 * the site does not know its own address (the command line before any
	 * page request).
	 */
	public function domain(): string
	{
		$domain = LicenseTokenVerifier::normalizeDomain($this->config->domain);

		return $domain === 'unknown' ? '' : $domain;
	}

	private function to(string $path): string
	{
		$domain = $this->domain();

		return Config::STORE_URL . $path . ($domain === '' ? '' : '?domain=' . rawurlencode($domain));
	}
}
