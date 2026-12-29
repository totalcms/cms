<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Store\Service;

use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Commerce\Download\Data\OpenDownloads;
use TotalCMS\Domain\Commerce\Download\Service\DownloadProtection;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Service\OrderLabels;
use TotalCMS\Domain\Twig\Adapter\AuthTwigAdapter;

/**
 * The store's part of the admin home page, for whoever is looking.
 *
 * It answers only on a site with Commerce and only for a user who may see
 * orders. The check is here, not in the template that prints it: `cms.commerce`
 * is also there in a site's public templates, and what this holds (buyers'
 * emails, what the store took) must never be something a page can print for
 * a visitor.
 *
 * What the store needs fixed is given as alerts in the shape of the home
 * page's own (DashboardRenderer::dashboardAlerts()), so the page lists them
 * in its Needs Attention card with everything else.
 */
final readonly class CommerceDashboardView
{
	private const int DAYS = 30;

	/** How many products an alert names before it counts the rest. */
	private const int NAMED = 3;

	public function __construct(
		private CommerceGate $gate,
		private AuthTwigAdapter $auth,
		private CommerceDashboard $dashboard,
		private OrderLabels $labels,
		private CommerceSettings $settings,
		private MoneyFilter $money,
		private DownloadProtection $protection,
		private CollectionFetcher $collections,
	) {
	}

	/**
	 * @return array{days: int, revenue: string, paidOrders: int, attention: int, prefix: string, recent: list<array<string,mixed>>, lowStock: list<array{productId: string, variantId: string, title: string, stock: int}>, lowStockAt: int, productsCollection: string, alerts: list<array{level: string, message: string, link: ?string, linkText: ?string, critical: bool}>}|null
	 *                                                                                                                                                                                                                          null when there is no store, or this user may not see it
	 */
	public function forCurrentUser(): ?array
	{
		if (!$this->gate->allowed() || !$this->auth->canAccessCommerce()) {
			return null;
		}

		$revenue = $this->dashboard->revenue(self::DAYS);

		return [
			'days'       => self::DAYS,
			'revenue'    => ($this->money)($revenue['amount'], $revenue['currency']),
			'paidOrders' => $revenue['orders'],
			'attention'  => $this->dashboard->attention(),
			'prefix'     => $this->settings->orderNumberPrefix(),
			'recent'     => array_map(fn (OrderData $order): array => [
				'id'      => $order->id(),
				'number'  => $order->number(),
				'email'   => $order->email(),
				'created' => $order->created(),
				'total'   => ($this->money)($order->grandTotal(), $order->currency()),
				'payment' => $this->labels->payment($order->paymentStatus()),
			], $this->dashboard->recentOrders()),
			'lowStock'           => $this->dashboard->lowStock(),
			'lowStockAt'         => $this->settings->lowStockAt(),
			'productsCollection' => $this->settings->collection('products'),
			'alerts'             => $this->alerts(),
		];
	}

	/**
	 * What is wrong with the store that someone should fix. The messages are
	 * printed as HTML, so every name in them is escaped here.
	 *
	 * @return list<array{level: string, message: string, link: ?string, linkText: ?string, critical: bool}>
	 */
	private function alerts(): array
	{
		return array_values(array_filter([$this->openDownloadsAlert(), $this->nothingToDeliverAlert()]));
	}

	/**
	 * @return array{level: string, message: string, link: ?string, linkText: ?string, critical: bool}|null
	 */
	private function openDownloadsAlert(): ?array
	{
		$open = $this->protection->openDownloads();
		if (!$open instanceof OpenDownloads) {
			return null;
		}

		$name = self::escape($this->collections->fetchCollection($open->collection)->name ?? $open->collection);

		return [
			'level'   => 'warning',
			'message' => $open->anySignedIn
				? '<strong>Paid downloads are open to anyone who signs in.</strong> The File Access Groups of the ' . $name . ' collection include default, which lets any signed-in user download product files without buying. Remove it, or use a group only staff are in. Buyers\' own links keep working.'
				: '<strong>Paid downloads are open to the public.</strong> The ' . $name . ' collection has no File Access Groups, so anyone with the address can download product files without buying. Add a group such as admin to close them. Buyers\' own links keep working.',
			'link'     => 'collections/' . rawurlencode($open->collection) . '/edit',
			'linkText' => 'Open collection settings',
			'critical' => false,
		];
	}

	/**
	 * @return array{level: string, message: string, link: ?string, linkText: ?string, critical: bool}|null
	 */
	private function nothingToDeliverAlert(): ?array
	{
		$products = $this->dashboard->nothingToDeliver();
		$count    = count($products);
		if ($count === 0) {
			return null;
		}

		$collection = 'collections/' . rawurlencode($this->settings->collection('products'));
		$effect     = 'so a buyer pays and is sent nothing, and the order is complete once it is paid. Add the file if one was meant to be there.';

		if ($count === 1) {
			return [
				'level'    => 'info',
				'message'  => '<strong>A digital product has nothing to deliver.</strong> ' . self::escape($products[0]['title']) . ' has no download, ' . $effect,
				'link'     => $collection . '/' . rawurlencode($products[0]['productId']),
				'linkText' => 'Open the product',
				'critical' => false,
			];
		}

		$named = array_map(static fn (array $product): string => self::escape($product['title']), array_slice($products, 0, self::NAMED));
		$names = $count > self::NAMED
			? implode(', ', $named) . ' and ' . ($count - self::NAMED) . ' more'
			: implode(', ', array_slice($named, 0, -1)) . ' and ' . $named[$count - 1];

		return [
			'level'    => 'info',
			'message'  => '<strong>' . $count . ' digital products have nothing to deliver.</strong> ' . $names . ' have no download, ' . $effect,
			'link'     => $collection,
			'linkText' => 'Open products',
			'critical' => false,
		];
	}

	private static function escape(string $text): string
	{
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
}
