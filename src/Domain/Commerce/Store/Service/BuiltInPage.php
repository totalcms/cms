<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Store\Service;

use TotalCMS\Domain\Commerce\Contract\EmbeddedCheckoutProvider;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentProviderRegistry;
use TotalCMS\Domain\Commerce\Store\Data\PageSurface;
use TotalCMS\Support\Config;

/**
 * What each of the store's built-in pages is drawn with: whose store it
 * is, and its colors. The pay page, the order page, the subscription page
 * and the page for a download that cannot be given share one frame
 * (`commerce/page.twig`), so a buyer who moves from one to the next stays
 * in one place.
 *
 * A store's own Site Builder page is not given these: it has its own layout.
 */
readonly class BuiltInPage
{
	public function __construct(
		private BusinessDetails $business,
		private PaymentProviderRegistry $providers,
		private Config $config,
	) {
	}

	/**
	 * @param string $provider the id of the provider the page's order or subscription was paid through, '' when it has none
	 *
	 * @return array{store: array{name: string, logo: string, url: string}, surface: PageSurface}
	 */
	public function vars(string $provider = ''): array
	{
		return [
			'store' => [
				'name' => $this->business->name(),
				'logo' => $this->business->logo(),
				'url'  => rtrim($this->config->url, '/') . '/',
			],
			'surface' => PageSurface::on($this->background($provider)),
		];
	}

	/**
	 * The color the pages are drawn in: the one the page's own provider
	 * draws its checkout on, else the first one a provider the store takes
	 * payment through names. A free order, and a download link that leads
	 * to no order, then look like the rest of the store.
	 */
	private function background(string $provider): string
	{
		$named = $this->providers->get($provider);
		foreach ([...($named !== null ? [$named] : []), ...$this->providers->enabled()] as $candidate) {
			if ($candidate instanceof EmbeddedCheckoutProvider && $candidate->background() !== '') {
				return $candidate->background();
			}
		}

		return '';
	}
}
