<?php

declare(strict_types=1);

namespace TotalCMS\Action\Commerce;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Commerce\Checkout\Service\CheckoutService;
use TotalCMS\Domain\Commerce\Payment\Data\EmbeddedCheckout;
use TotalCMS\Domain\Commerce\Store\Service\BuiltInPage;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Commerce\Store\Service\StorefrontPage;
use TotalCMS\Renderer\TwigRenderer;
use TotalCMS\Support\Config;

/**
 * GET /commerce/pay/{orderId}?t=…: the page a buyer pays on, when the
 * store takes payment on its own page.
 *
 * The provider's form is mounted from the session that checkout already
 * made and the order remembers, so reloading the page asks the provider for
 * nothing new. An order that is no longer waiting to be paid has no form to
 * show: the buyer is sent on to the order's page.
 */
final readonly class CheckoutPayAction
{
	public function __construct(
		private OrderPage $page,
		private CheckoutService $checkout,
		private StorefrontPage $pages,
		private CommerceSettings $settings,
		private TwigRenderer $twig,
		private Config $config,
		private BuiltInPage $builtIn,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		$order = $this->page->order($request, $args['orderId'] ?? '');
		$embed = $this->checkout->embedFor($order);
		if (!$embed instanceof EmbeddedCheckout) {
			return $response->withStatus(303)->withHeader('Location', $this->checkout->orderUrl('return', $order));
		}

		$vars = [
			'order'     => $order->forBuyer(),
			'embed'     => $embed->forPage(),
			'token'     => $this->page->token($request),
			'cancelUrl' => $this->checkout->orderUrl('cancel', $order),
			'base'      => $this->config->api,
		];

		$response = $response->withHeader('Content-Type', 'text/html; charset=utf-8');

		return $this->builtIn->inLanguageOf($order, function () use ($response, $vars, $order): ResponseInterface {
			$custom = $this->pages->render($this->settings->payPage(), $vars);
			if ($custom !== null) {
				$response->getBody()->write($custom);

				return $response;
			}

			// The built-in page is the color of the provider's form, which it cannot style.
			return $this->twig->template($response, 'commerce/pay.twig', $vars + $this->builtIn->vars($order->provider()));
		});
	}
}
