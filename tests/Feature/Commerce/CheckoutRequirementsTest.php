<?php

declare(strict_types=1);

use Tests\Fakes\FakePaymentProvider;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Commerce\Cart\Service\CartService;
use TotalCMS\Domain\Commerce\Checkout\Service\CheckoutService;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentProviderRegistry;
use TotalCMS\Domain\Commerce\Pricing\Service\PricingContextFactory;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Support\Config;

use function TotalCMS\Slim\Pest\post;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\withHeader;

/*
 * What a checkout asks of its buyer is one answer, CheckoutService's, and
 * the checkout form shows what that answer says: the ways to pay that can
 * take the cart, and whether the buyer has to say where they are.
 *
 * The store charges tax from its own table (California, 10%). The guide is
 * a $9.00 download; the sample is a free one.
 */

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	bootCommerceStore();
	$this->c = $this->app->getContainer();
	$this->c->get(ActorContext::class)->set(Actor::system());
	$this->c->get(ObjectSaver::class)->saveObject('products', ['id' => 'guide', 'title' => 'Guide', 'status' => 'active', 'type' => 'digital', 'price' => 9, 'requiresShipping' => false]);
	$this->c->get(ObjectSaver::class)->saveObject('products', ['id' => 'sample', 'title' => 'Free Sample', 'status' => 'active', 'type' => 'digital', 'price' => 0, 'requiresShipping' => false]);
	$this->c->get(ActorContext::class)->set(Actor::anonymous());

	$config           = $this->c->get(Config::class);
	$config->commerce = ['taxMode' => 'exclusive', 'taxBy' => 'table', 'taxRates' => [['country' => 'US', 'region' => 'CA', 'rate' => '10', 'label' => 'CA sales tax']]] + $config->commerce;

	withHeader('X-CSRF-Token', $this->c->get(CSRFTokenManager::class)->getToken());
	$session = $this->c->get(PhpSession::class);
	$session->isStarted() || $session->start();

	$this->add = function (string $productId, int $qty = 1): void {
		expect(postJson('/commerce/cart/add', ['productId' => $productId, 'variantId' => '', 'qty' => $qty])->getStatusCode())->toBe(200);
	};
	$this->form  = fn (): string => renderTwig('{{ cms.cart.checkoutForm() }}');
	$this->needs = fn () => $this->c->get(CheckoutService::class)->requirements(
		$this->c->get(CartService::class)->view($this->c->get(PricingContextFactory::class)->current()),
	);
	$this->code = fn ($response): string => (string)(json_decode((string)$response->getBody(), true)['error']['code'] ?? '');
});

describe('an order that costs nothing', function (): void {
	beforeEach(function (): void {
		($this->add)('sample');
	});

	it('has no tax to place, so the checkout does not ask where the buyer is', function (): void {
		$res = post('/commerce/checkout', ['provider' => 'fake', 'email' => 'a@example.com'], ['Accept' => 'application/json']);

		expect(($this->code)($res))->toBe('')
			->and($this->fakeProvider->checkouts)->toBe([]);
	});

	it('is not asked for a country by the form either', function (): void {
		expect(($this->needs)()->asksTaxCountry())->toBeFalse()
			->and(($this->form)())->not->toContain('billingAddress[country]')
			->and(($this->form)())->toContain('commerce-checkout-form');
	});
});

describe('an order the store taxes', function (): void {
	beforeEach(function (): void {
		($this->add)('guide');
	});

	it('has to say where the buyer is, on the form and at the checkout', function (): void {
		$res = post('/commerce/checkout', ['provider' => 'fake', 'email' => 'a@example.com'], ['Accept' => 'application/json']);

		expect(($this->needs)()->asksTaxCountry())->toBeTrue()
			->and(($this->form)())->toContain('billingAddress[country]')
			->and(($this->code)($res))->toBe('address_required');
	});

	it('asks nothing when the store charges no tax', function (): void {
		$config           = $this->c->get(Config::class);
		$config->commerce = ['taxMode' => 'none'] + $config->commerce;

		expect(($this->needs)()->asksTaxCountry())->toBeFalse()
			->and(($this->form)())->not->toContain('billingAddress[country]');
	});
});

describe('a way to pay that does not take the store\'s currency', function (): void {
	beforeEach(function (): void {
		$euros             = new FakePaymentProvider(id: 'euros');
		$euros->currencies = ['EUR'];
		$this->c->get(PaymentProviderRegistry::class)->register($euros);
		$config           = $this->c->get(Config::class);
		$config->commerce = ['providers' => ['fake', 'euros']] + $config->commerce;
		($this->add)('guide');
	});

	it('is not one of the ways to pay for the cart, anywhere they are listed', function (): void {
		$ids = static fn (array $providers): array => array_map(static fn ($provider): string => $provider->id(), $providers);

		expect($ids(($this->needs)()->providers))->toBe(['fake'])
			->and($ids($this->c->get(PaymentProviderRegistry::class)->forCart(false)))->toBe(['fake'])
			->and(renderTwig('{{ cms.commerce.providers()|map(p => p.id)|join(",") }}'))->toBe('fake');
	});

	it('is not offered by the checkout form', function (): void {
		expect(($this->form)())->toContain('value="fake"')
			->and(($this->form)())->not->toContain('value="euros"');
	});

	it('is refused by the checkout, as it was', function (): void {
		$res = post('/commerce/checkout', ['provider' => 'euros', 'email' => 'a@example.com', 'billingAddress' => ['country' => 'US', 'region' => 'CA']], ['Accept' => 'application/json']);

		expect(($this->code)($res))->toBe('checkout_unavailable');
	});

	it('leaves no form to show when it is the only one', function (): void {
		$config           = $this->c->get(Config::class);
		$config->commerce = ['providers' => ['euros']] + $config->commerce;

		expect(($this->form)())->toBe('');
	});
});
