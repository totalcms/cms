<?php

declare(strict_types=1);

use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Support\Config;

// The store's settings, read through one class so that a missing, mistyped or
// hand-edited value becomes a safe one in one place.

beforeEach(function (): void {
	/** @param array<string,mixed> $commerce */
	$this->settings = function (array $commerce = []): CommerceSettings {
		$config            = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->commerce  = $commerce;
		$config->dashboard = [];
		$config->domain    = 'shop.example';

		return new CommerceSettings($config);
	};
});

it('has a working default for everything', function (): void {
	$s = ($this->settings)();

	expect($s->currency())->toBe('USD')
		->and($s->collection('products'))->toBe('products')
		->and($s->collection('orders'))->toBe('orders')
		->and($s->collection('transactions'))->toBe('transactions')
		->and($s->collection('carts'))->toBe('carts')
		->and($s->collection('subscriptions'))->toBe('subscriptions')
		->and($s->collection('discounts'))->toBe('discounts')
		->and($s->customerCollection())->toBe('')
		->and($s->enabledProviders())->toBe([])
		->and($s->orderNumberStart())->toBe(1001)
		->and($s->orderNumberPrefix())->toBe('#')
		->and($s->taxMode())->toBe('none')
		->and($s->taxShipping())->toBeFalse()
		->and($s->taxRates())->toBe([])
		->and($s->shippingMode())->toBe('none')
		->and($s->shippingFlatRate())->toBe('0')
		->and($s->shippingFreeOver())->toBe('')
		->and($s->shippingZones())->toBe([])
		->and($s->receiptMailer())->toBe('commerce-receipt')
		->and($s->paymentFailedMailer())->toBe('commerce-payment-failed')
		->and($s->refundMailer())->toBe('commerce-refund')
		->and($s->storeName())->toBe('shop.example')
		->and($s->downloadTtlHours())->toBe(72)
		->and($s->downloadMaxCount())->toBe(5)
		->and($s->lowStockAt())->toBe(5)
		->and($s->pendingOrderTtlHours())->toBe(24)
		->and($s->cartMaxLines())->toBe(100)
		->and($s->cartMaxQty())->toBe(99)
		->and($s->customPriceMax())->toBe(10000.0)
		->and($s->checkoutAttributes())->toBe([])
		->and($s->returnPage())->toBe('')
		->and($s->payPage())->toBe('')
		->and($s->checkoutMode())->toBe('hosted')
		->and($s->grantableGroups())->toBe([]);
});

it('reads what the site set', function (): void {
	$s = ($this->settings)([
		'currency'             => 'eur',
		'collections'          => ['orders' => 'shop-orders'],
		'customerCollection'   => 'members',
		'providers'            => ['stripe', 'paypal'],
		'orderNumberStart'     => 5000,
		'orderNumberPrefix'    => 'AC-',
		'taxMode'              => 'exclusive',
		'taxShipping'          => true,
		'shippingMode'         => 'flat',
		'shippingFlatRate'     => '4.95',
		'shippingFreeOver'     => '50',
		'receiptMailer'        => 'my-receipt',
		'paymentFailedMailer'  => 'my-failed',
		'refundMailer'         => 'my-refund',
		'downloadTtlHours'     => 24,
		'downloadMaxCount'     => 3,
		'lowStockAt'           => 0,
		'pendingOrderTtlHours' => 2,
		'cartMaxLines'         => 20,
		'cartMaxQty'           => 10,
		'customPriceMax'       => '250.5',
		'checkoutAttributes'   => ['licenseKey', 'giftNote'],
		'returnPage'           => 'thanks',
		'payPage'              => 'pay',
		'checkoutMode'         => 'embedded',
	]);

	expect($s->currency())->toBe('EUR')
		->and($s->storeName())->toBe('shop.example')
		// One collection renamed; the others keep their defaults.
		->and($s->collection('orders'))->toBe('shop-orders')
		->and($s->collection('products'))->toBe('products')
		->and($s->customerCollection())->toBe('members')
		->and($s->enabledProviders())->toBe(['stripe', 'paypal'])
		->and($s->orderNumberStart())->toBe(5000)
		->and($s->orderNumberPrefix())->toBe('AC-')
		->and($s->taxMode())->toBe('exclusive')
		->and($s->taxShipping())->toBeTrue()
		->and($s->shippingMode())->toBe('flat')
		->and($s->shippingFlatRate())->toBe('4.95')
		->and($s->shippingFreeOver())->toBe('50')
		->and($s->receiptMailer())->toBe('my-receipt')
		->and($s->paymentFailedMailer())->toBe('my-failed')
		->and($s->refundMailer())->toBe('my-refund')
		->and($s->downloadTtlHours())->toBe(24)
		->and($s->downloadMaxCount())->toBe(3)
		->and($s->lowStockAt())->toBe(0)
		->and($s->pendingOrderTtlHours())->toBe(2)
		->and($s->cartMaxLines())->toBe(20)
		->and($s->cartMaxQty())->toBe(10)
		->and($s->customPriceMax())->toBe(250.5)
		->and($s->checkoutAttributes())->toBe(['licenseKey', 'giftNote'])
		->and($s->returnPage())->toBe('thanks')
		->and($s->payPage())->toBe('pay')
		->and($s->checkoutMode())->toBe('embedded');
});

it('refuses a collection role it does not know', fn () => ($this->settings)()->collection('nope'))->throws(InvalidArgumentException::class);

it('falls back to USD for anything that is not a currency code', function (mixed $currency): void {
	expect(($this->settings)(['currency' => $currency])->currency())->toBe('USD');
})->with(['dollars', 'US', '', 12, null]);

it('falls back to a safe mode for a value it does not know', function (): void {
	$s = ($this->settings)(['taxMode' => 'vat', 'shippingMode' => 'drone', 'checkoutMode' => 'popup']);

	expect($s->taxMode())->toBe('none')
		->and($s->shippingMode())->toBe('none')
		->and($s->checkoutMode())->toBe('hosted');
});

it('never lets the admin group be granted, whatever the setting says', function (): void {
	expect(($this->settings)(['grantableGroups' => ['members', 'admin', 'members', ' vip ', '', 7]])->grantableGroups())->toBe(['members', 'vip']);
});

it('reads tax rates and shipping zones whether they were saved as a list or by id', function (): void {
	$rate = ['country' => 'US', 'region' => 'NY', 'rate' => '8.875', 'label' => 'NY sales tax'];
	$zone = ['id' => 'eu', 'label' => 'Europe', 'countries' => ['DE', 'FR'], 'regions' => [], 'rate' => '12.00', 'freeOver' => '100'];

	expect(($this->settings)(['taxRates' => [$rate]])->taxRates())->toBe([$rate])
		// The settings form saves a deck: items keyed by their id.
		->and(($this->settings)(['taxRates' => ['ny' => ['id' => 'ny'] + $rate]])->taxRates())->toBe([$rate])
		->and(($this->settings)(['shippingZones' => ['eu' => $zone]])->shippingZones())->toBe([$zone]);
});

it('gives every tax rate its four fields as strings, and drops what is not a rate', function (): void {
	$rates = ($this->settings)(['taxRates' => [
		['country' => 'us', 'rate' => 8.5],
		'not a rate',
		['country' => 'DE', 'region' => '', 'rate' => '19', 'label' => 'MwSt'],
	]])->taxRates();

	expect($rates)->toBe([
		['country' => 'US', 'region' => '', 'rate' => '8.5', 'label' => ''],
		['country' => 'DE', 'region' => '', 'rate' => '19', 'label' => 'MwSt'],
	]);
});

it('keeps numbers inside sensible bounds', function (): void {
	$s = ($this->settings)(['orderNumberStart' => -5, 'cartMaxQty' => 0, 'cartMaxLines' => -1, 'downloadTtlHours' => 0, 'downloadMaxCount' => -2, 'pendingOrderTtlHours' => 0]);

	expect($s->orderNumberStart())->toBe(1)
		->and($s->cartMaxQty())->toBe(1)
		->and($s->cartMaxLines())->toBe(1)
		->and($s->downloadTtlHours())->toBe(1)
		->and($s->downloadMaxCount())->toBe(1)
		->and($s->pendingOrderTtlHours())->toBe(1);
});

it('drops anything that is not a plain name from a list of names', function (): void {
	$s = ($this->settings)(['providers' => ['stripe', '', 5, ['x'], 'stripe', ' paypal '], 'checkoutAttributes' => ['licenseKey', null, 'licenseKey']]);

	expect($s->enabledProviders())->toBe(['stripe', 'paypal'])
		->and($s->checkoutAttributes())->toBe(['licenseKey']);
});

// The store has no name of its own: it goes by the site's, set once in
// Settings → General, so a receipt and the rest of the site agree.
it('goes by the site\'s name', function (): void {
	$config            = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->dashboard = [];
	$config->domain    = 'shop.example';
	$config->siteName  = 'Larkspur Roastery';
	$config->commerce  = ['storeName' => 'An Old Store Name'];

	expect((new CommerceSettings($config))->storeName())->toBe('Larkspur Roastery');
});

// The name a receipt and an invoice print for the seller is the legal one,
// which is often not what the site calls itself. The site's name stays what
// the store goes by, in a subject line and anywhere else.
it('prints the site\'s name as the business name until a business name is set', function (): void {
	expect(($this->settings)()->businessName())->toBe('shop.example')
		->and(($this->settings)(['businessName' => '   '])->businessName())->toBe('shop.example');

	$s = ($this->settings)(['businessName' => '  Larkspur Roastery LLC ']);

	expect($s->businessName())->toBe('Larkspur Roastery LLC')
		->and($s->storeName())->toBe('shop.example');
});

// An address runs from two lines to five, by country, so it is typed as
// lines and handed on as lines: one to a row in HTML, one to a line in text.
it('hands on the business address as the lines that were typed', function (mixed $saved, array $lines): void {
	expect(($this->settings)(['businessAddress' => $saved])->businessAddress())->toBe($lines);
})->with([
	'nothing set'              => [null, []],
	'empty'                    => ['', []],
	'one line'                 => ['12 Mill Lane', ['12 Mill Lane']],
	'unix lines'               => ["12 Mill Lane\nPortland, OR 97201\nUSA", ['12 Mill Lane', 'Portland, OR 97201', 'USA']],
	'windows lines and spaces' => ["  12 Mill Lane \r\n\r\n Portland, OR 97201\r\n", ['12 Mill Lane', 'Portland, OR 97201']],
	'a list in tcms.php'       => [['12 Mill Lane', '', ' Portland ', 7], ['12 Mill Lane', 'Portland']],
	'not an address'           => [42, []],
]);

it('keeps the tax ID as the seller writes it, and has none until one is set', function (): void {
	expect(($this->settings)()->businessTaxId())->toBe('')
		->and(($this->settings)(['businessTaxId' => ' VAT DE123456789 '])->businessTaxId())->toBe('VAT DE123456789')
		->and(($this->settings)(['businessTaxId' => ['x']])->businessTaxId())->toBe('');
});

// A price field saves a number where the text box it replaced saved the
// digits as typed. Both are read, and both come out as the digits.
it('reads a shipping amount whether it was saved as a number or as text', function (mixed $saved, string $flat, string $freeOver): void {
	$s = ($this->settings)(['shippingFlatRate' => $saved, 'shippingFreeOver' => $saved]);

	expect($s->shippingFlatRate())->toBe($flat)
		->and($s->shippingFreeOver())->toBe($freeOver);
})->with([
	'a number with cents'   => [4.95, '4.95', '4.95'],
	'a whole number'        => [50, '50', '50'],
	'a float that is whole' => [50.0, '50', '50'],
	'text, as before'       => [' 12.50 ', '12.50', '12.50'],
	// Free over nothing would be free for everyone: an empty price field is no threshold.
	'nothing'             => [0, '0', ''],
	'nothing, as text'    => ['', '0', ''],
	'not an amount'       => [['x'], '0', ''],
]);

// Commerce stays out of a site's way until someone turns it on, whatever the license.
it('is switched off until the site turns it on', function (mixed $saved, bool $on): void {
	expect(($this->settings)($saved === null ? [] : ['enabled' => $saved])->enabled())->toBe($on);
})->with([
	'nothing saved'   => [null, false],
	'switched on'     => [true, true],
	'switched off'    => [false, false],
	// Only the toggle's own value turns it on: a hand-edited one does not.
	'a hand-edited 1' => ['1', false],
]);

it('falls back to 10000 for a highest custom price that is not a positive number', function (mixed $stored): void {
	expect(($this->settings)(['customPriceMax' => $stored])->customPriceMax())->toBe(10000.0);
})->with([[0], [-5], ['0'], ['lots'], [null], [[]], ['1e999'], [INF]]);
