<?php

declare(strict_types=1);

use Tests\Fakes\FakePaymentProvider;
use TotalCMS\Domain\Automation\Service\AutomationRegistry;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Commerce\Contract\TaxSetupCheck;
use TotalCMS\Domain\Commerce\Payment\Data\TaxSetupLine;
use TotalCMS\Domain\Commerce\Payment\Service\OrderReconcileAutomation;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentProviderRegistry;
use TotalCMS\Domain\Commerce\Store\Data\CommerceGateStatus;
use TotalCMS\Domain\Commerce\Store\Service\CommerceGate;
use TotalCMS\Domain\Commerce\Store\Service\CommerceInstaller;
use TotalCMS\Domain\Commerce\Store\Service\LicenseCommerceGate;
use TotalCMS\Domain\Commerce\Store\Service\StoreSetup;
use TotalCMS\Domain\License\Service\Entitlements;
use TotalCMS\Support\Config;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;
use function TotalCMS\Slim\Pest\postJson;

/*
 * Setting a store up from the admin, for an owner with no command line:
 * switching Enable Commerce on installs the store, and the Store Setup card
 * of Settings → Commerce says where the store stands and installs or
 * updates it on a button. All of it is `tcms commerce:install`, behind the
 * same license check.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();

	// A license that carries Commerce, on a site that has not switched it on.
	$this->licensed = function (): void {
		$this->c->set(Entitlements::class, entitlements(['totalcms/commerce']));
		$this->c->set(CommerceGate::class, $this->c->make(LicenseCommerceGate::class));
	};
	// What every later request sees once the setting is saved: this one
	// process keeps the settings it booted with.
	$this->enable = function (): void {
		$config           = $this->c->get(Config::class);
		$config->commerce = ['enabled' => true] + $config->commerce;
	};
	$this->has = fn (string $collection): bool => $this->c->get(CollectionFetcher::class)->fetchCollection($collection) instanceof CollectionData;

	signInAs($this->app, 'admin-user-test-com', 'auth');
});

test('switching Enable Commerce on and saving installs the store', function (): void {
	($this->licensed)();
	expect($this->c->get(StoreSetup::class)->status()->gate)->toBe(CommerceGateStatus::Off)
		->and(($this->has)('orders'))->toBeFalse();

	$saved = json_decode((string)postJson('/admin/settings/commerce', ['enabled' => true])->assertOk()->getBody(), true);

	expect($saved['success'])->toBeTrue()
		->and($saved['store']['errors'])->toBe([])
		->and($saved['store']['created'])->toContain('products', 'orders', 'transactions', 'carts', 'subscriptions', 'discounts', 'mailer/commerce-receipt')
		->and(($this->has)('orders'))->toBeTrue()
		->and(($this->has)('products'))->toBeTrue();

	($this->enable)();
	expect($this->c->get(StoreSetup::class)->status()->installed())->toBeTrue();
});

// A store switched off for a while is not installed over when it comes back:
// an email its owner left alone is not brought up to date behind their back.
test('switching a store that is already installed on again installs nothing', function (): void {
	($this->licensed)();
	postJson('/admin/settings/commerce', ['enabled' => true])->assertOk();
	postJson('/admin/settings/commerce', ['enabled' => false])->assertOk();

	$saved = json_decode((string)postJson('/admin/settings/commerce', ['enabled' => true])->assertOk()->getBody(), true);

	expect($saved['success'])->toBeTrue()
		->and($saved)->not->toHaveKey('store');
});

test('a save that leaves Commerce off, or of another section, installs nothing', function (string $section, array $body): void {
	($this->licensed)();

	$saved = json_decode((string)postJson('/admin/settings/' . $section, $body)->assertOk()->getBody(), true);

	expect($saved)->not->toHaveKey('store')
		->and(($this->has)('orders'))->toBeFalse();
})->with([
	'Commerce left off' => ['commerce', ['enabled' => false, 'orderNumberPrefix' => 'A']],
	'another section'   => ['mailer', ['fromName' => 'Shop']],
]);

test('a site whose license has no Commerce gets no store, whichever way it asks', function (): void {
	$saved = json_decode((string)postJson('/admin/settings/commerce', ['enabled' => true])->assertOk()->getBody(), true);
	$card  = (string)post('/admin/settings/commerce/store')->assertOk()->getBody();

	expect($saved)->not->toHaveKey('store')
		->and(($this->has)('orders'))->toBeFalse()
		->and($card)->toContain('id="store-setup"', 'not available', CommerceGateStatus::PURCHASE_URL)
		->and($card)->not->toContain('hx-post');
});

test('the card says Commerce is off, and offers no button, until it is switched on', function (): void {
	($this->licensed)();

	$page = (string)get('/admin/settings/commerce')->assertOk()->getBody();

	expect($page)->toContain('id="store-setup"', 'Store Setup', 'Switch on Enable Commerce below and save')
		->and($page)->not->toContain('/settings/commerce/store" hx-target', 'Install the Store');
});

test('the button installs what is missing and says what it made, then offers an update', function (): void {
	($this->licensed)();
	($this->enable)();

	$before = (string)get('/admin/settings/commerce/store')->assertOk()->getBody();
	$after  = (string)post('/admin/settings/commerce/store')->assertOk()->getBody();
	$again  = (string)post('/admin/settings/commerce/store')->assertOk()->getBody();

	expect($before)->toContain('>incomplete<', 'Still to be made', 'orders', 'Install the Store')
		->and(($this->has)('orders'))->toBeTrue()
		->and($after)->toContain('>installed<', 'Created', 'mailer/commerce-receipt', 'Update the Store')
		->and($after)->not->toContain('Still to be made')
		// A second press finds everything there and makes nothing.
		->and($again)->toContain('Already there', 'Update the Store')
		->and($again)->not->toContain('<strong>Created');
});

test('the store is the super admin\'s to set up', function (string $method, string $path): void {
	($this->licensed)();
	($this->enable)();
	signInAs($this->app, 'editor-user-test-com', 'auth');

	$response = $method === 'GET' ? get($path) : post($path);

	expect($response->getStatusCode())->toBeIn([302, 401, 403])
		->and(($this->has)('orders'))->toBeFalse();
})->with([
	['GET', '/admin/settings/commerce/store'],
	['POST', '/admin/settings/commerce/store'],
	['POST', '/admin/settings/commerce/tax-check'],
]);

test('what is missing is read from the collections the settings name', function (): void {
	($this->licensed)();
	($this->enable)();
	$installer = $this->c->get(CommerceInstaller::class);

	expect($installer->missing())->toContain('products', 'orders', 'mailer/commerce-receipt');

	$installer->install();

	expect($installer->missing())->toBe([]);
});

describe('Check Tax Setup', function (): void {
	beforeEach(function (): void {
		($this->licensed)();
		($this->enable)();
	});

	test('is offered only when a payment provider can be asked', function (): void {
		$this->c->get(PaymentProviderRegistry::class)->register(new FakePaymentProvider());

		expect((string)get('/admin/settings/commerce/store')->getBody())->not->toContain('tax-check');
	});

	test('prints what the provider says, and that the store does not ask it', function (): void {
		$provider = new class() extends FakePaymentProvider implements TaxSetupCheck {
			public function taxSetup(): array
			{
				return [new TaxSetupLine(true, 'Fake Tax is set up'), new TaxSetupLine(false, 'Tax is collected <nowhere>')];
			}
		};
		$this->c->get(PaymentProviderRegistry::class)->register($provider);

		$card    = (string)get('/admin/settings/commerce/store')->getBody();
		$results = (string)post('/admin/settings/commerce/tax-check')->assertOk()->getBody();

		expect($card)->toContain('/settings/commerce/tax-check', 'Check Tax Setup')
			->and($results)->toContain('Fake Pay', 'Fake Tax is set up', 'Tax is collected &lt;nowhere&gt;', 'Not ready')
			->and($results)->not->toContain('<nowhere>', 'Ready: Fake Pay');
	});
});

// The store's own automation, which asks about orders whose payment was
// never reported: listed on the Automations page, and run on a button.
test('a store\'s check on waiting orders is listed under Automations, and Run now runs it', function (): void {
	($this->licensed)();
	($this->enable)();
	$this->c->get(StoreSetup::class)->install();
	// The registry was built before this test switched Commerce on.
	$this->c->get(AutomationRegistry::class)->registerCore($this->c->get(OrderReconcileAutomation::class)->definition());

	expect((string)get('/admin/automations')->assertOk()->getBody())
		->toContain('Built-in Automations')
		->toContain('Ask the payment provider about orders still waiting to be paid');

	$run = json_decode((string)post('/admin/automations/core:commerce-reconcile/run')->assertOk()->getBody(), true);

	expect($run['status'])->toBe('success')
		->and($run['return'])->toBe(['asked' => 0, 'errors' => 0, 'settled' => []]);

	signInAs($this->app, 'editor-user-test-com', 'auth');
	post('/admin/automations/core:commerce-reconcile/run')->assertStatus(403);
});

test('a site with Commerce switched off has no such automation', function (): void {
	expect($this->c->get(OrderReconcileAutomation::class)->definition())->toBeNull()
		->and($this->c->get(AutomationRegistry::class)->core())->toBe([]);
});

