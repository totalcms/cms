<?php

declare(strict_types=1);

use TotalCMS\Domain\Commerce\Catalog\Data\ProductView;
use TotalCMS\Domain\Commerce\Catalog\Data\VariantView;
use TotalCMS\Domain\Commerce\Contract\PriceResolver;
use TotalCMS\Domain\Commerce\Pricing\Data\PricingContext;
use TotalCMS\Domain\Commerce\Pricing\Service\PriceResolverRegistry;
use TotalCMS\Domain\Money\Money;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Support\Config;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\withHeader;

/*
 * A price resolver may go by a checkout attribute: an upgrade priced from
 * the license key the buyer gave, say. The cart keeps the attribute, so
 * every place that prices the cart has to price it with the attribute, or
 * the buyer sees two totals for one cart.
 *
 * The mug is $12.50 in the catalog and $5.00 for a buyer who gave the
 * `licenseKey` "OWNER".
 */

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	bootCommerceStore();
	$this->c          = $this->app->getContainer();
	$config           = $this->c->get(Config::class);
	$config->commerce = ['checkoutAttributes' => ['licenseKey']] + $config->commerce;

	$this->c->get(PriceResolverRegistry::class)->register(new class implements PriceResolver {
		public function id(): string
		{
			return 'upgrade';
		}

		public function resolve(ProductView $product, ?VariantView $variant, int $qty, PricingContext $ctx): ?Money
		{
			return $product->id === 'mug' && ($ctx->attributes['licenseKey'] ?? '') === 'OWNER' ? Money::of(500, $ctx->currency) : null;
		}
	});

	withHeader('X-CSRF-Token', $this->c->get(CSRFTokenManager::class)->getToken());
	$this->json = fn ($response): array => json_decode((string)$response->getBody(), true) ?? [];

	postJson('/commerce/cart/add', ['productId' => 'mug', 'variantId' => '', 'qty' => 1]);
	postJson('/commerce/cart/attributes', ['key' => 'licenseKey', 'value' => 'OWNER']);
});

it('prices the cart in a page by the attribute', function (): void {
	expect(renderTwig('{{ cms.cart.subtotal() }}'))->toBe('500');
});

it('starts the checkout form with the same total the cart shows', function (): void {
	$form = renderTwig('{{ cms.cart.checkoutForm() }}');

	expect($form)->toContain('commerce-checkout-totals', '$5.00')
		->and($form)->not->toContain('$12.50');
});

it('quotes the checkout form by the attribute when it asks again', function (): void {
	$quote = ($this->json)(post('/commerce/checkout/quote', ['provider' => 'fake'], ['Accept' => 'application/json']));

	expect($quote['subtotal'])->toBe(500);
});

it('answers a script that reads the cart with the same price', function (): void {
	$cart = ($this->json)(get('/commerce/cart', ['Accept' => 'application/json']));

	expect($cart['subtotal'])->toBe(500)
		->and($cart['lines'][0]['unitPrice'])->toBe(500)
		->and($cart['lines'][0]['priceSource'])->toBe('upgrade');
});

it('shows the same price in the cart an HTMX page gets after a change', function (): void {
	$line = ($this->json)(get('/commerce/cart', ['Accept' => 'application/json']))['lines'][0]['lineKey'];

	$html = (string)post('/commerce/cart/update?part=page', ['lineKey' => $line, 'qty' => 2], ['HX-Request' => 'true'])->getBody();

	expect($html)->toContain('$10.00')
		->and($html)->not->toContain('$25.00');
});

it('checks a discount code against what the cart comes to for this buyer', function (): void {
	// $12.50 in the catalog would reach the minimum; the $5.00 this buyer pays does not.
	seedDiscount('ten', ['type' => 'percent', 'value' => 10, 'minSubtotal' => '10']);

	$refused = postJson('/commerce/cart/discount', ['code' => 'ten']);

	expect($refused->getStatusCode())->toBe(422)
		->and(($this->json)($refused)['error']['code'])->toBe('discount_minimum');
});
