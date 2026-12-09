<?php

declare(strict_types=1);

namespace TotalCMS\Domain\WebhookSubscription\Service;

use TotalCMS\Support\Config;

/**
 * The hosts an operator lets webhooks call although they are on this
 * server's own network: `webhooks.allowHosts` in the site's settings. A
 * workflow tool that runs beside the site (a self-hosted n8n, say) has a
 * private address, which a webhook is otherwise refused; and with no public
 * name it often has no certificate, so a host on this list may be called
 * over http as well.
 *
 * Empty by default. Hosts are matched by name, whatever the port.
 *
 * The setting is read on each call, not when the service is built, so a
 * change takes effect at once.
 */
readonly class AllowedWebhookHosts
{
	public function __construct(private Config $config)
	{
	}

	/**
	 * @return list<string> lower case, an IPv6 address without its brackets
	 */
	public function list(): array
	{
		$hosts = [];
		foreach ((array)($this->config->webhooks['allowHosts'] ?? []) as $host) {
			$host = is_string($host) ? strtolower(trim(trim($host), '[]')) : '';
			if ($host !== '') {
				$hosts[] = $host;
			}
		}

		return array_values(array_unique($hosts));
	}

	public function allows(string $host): bool
	{
		return in_array(strtolower(trim($host, '[]')), $this->list(), true);
	}
}
