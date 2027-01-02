<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\Form\FormOptionSources;
use TotalCMS\Domain\Admin\Form\FormServices;
use TotalCMS\Domain\Builder\Service\BuilderInstaller;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Commerce\Store\Data\CommerceGateStatus;
use TotalCMS\Domain\Commerce\Store\Service\CommerceInstaller;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Commerce\Store\Service\LicenseCommerceGate;
use TotalCMS\Domain\License\Service\Entitlements;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Settings\Services\SettingsSaver;
use TotalCMS\Domain\Twig\Adapter\AdminTwigAdapter;
use TotalCMS\Support\Config;

use function TotalCMS\Slim\Pest\get;

/*
 * The Commerce settings section, as the app ships it: its defaults, its place
 * in the settings list, and its form.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();
});

test('the shipped defaults name every setting, and the reader agrees with them', function (): void {
	$defaults = $this->c->get(Config::class)->commerce;

	expect(array_keys($defaults))->toBe([
		'enabled', 'currency', 'collections', 'customerCollection', 'guestAccounts', 'providers', 'orderNumberStart', 'orderNumberPrefix',
		'taxMode', 'taxBy', 'taxShipping', 'taxRates', 'shippingMode', 'shippingFlatRate', 'shippingFreeOver', 'shippingZones', 'receiptMailer',
		'downloadTtlHours', 'downloadMaxCount', 'lowStockAt', 'pendingOrderTtlHours', 'cartMaxLines', 'cartMaxQty', 'customPriceMax', 'checkoutAttributes', 'returnPage',
		'checkoutMode', 'payPage', 'grantableGroups', 'paymentFailedMailer', 'accountMailer', 'refundMailer', 'businessName', 'businessAddress', 'businessTaxId',
	])
		->and($defaults['collections'])->toBe(['products' => 'products', 'orders' => 'orders', 'transactions' => 'transactions', 'carts' => 'carts', 'subscriptions' => 'subscriptions', 'discounts' => 'discounts']);

	// A site with none of them set behaves exactly as the reader's own fallbacks say.
	$bare           = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$bare->commerce = [];
	$shipped        = $this->c->get(CommerceSettings::class);
	$fallback       = new CommerceSettings($bare);

	// The store name is not here: left empty it is the site's own name, which
	// CommerceSettingsTest pins.
	foreach (['enabled', 'currency', 'orderNumberStart', 'orderNumberPrefix', 'taxMode', 'taxBy', 'taxShipping', 'taxRates', 'shippingMode', 'shippingFlatRate', 'shippingFreeOver', 'receiptMailer', 'paymentFailedMailer', 'accountMailer', 'guestAccounts', 'downloadTtlHours', 'downloadMaxCount', 'lowStockAt', 'pendingOrderTtlHours', 'cartMaxLines', 'cartMaxQty', 'customPriceMax', 'checkoutMode', 'grantableGroups', 'enabledProviders', 'businessAddress', 'businessTaxId'] as $accessor) {
		expect($shipped->{$accessor}())->toBe($fallback->{$accessor}(), $accessor);
	}
});

// The license says a site may have a store. The site says whether it wants one.
test('a site whose license carries Commerce has no store until the switch is turned on', function (): void {
	$this->c->set(Entitlements::class, entitlements(['totalcms/commerce']));
	$gate = $this->c->make(LicenseCommerceGate::class);

	expect($gate->status())->toBe(CommerceGateStatus::Off);

	// Read when asked: saving the setting opens the store without a restart.
	$config           = $this->c->get(Config::class);
	$config->commerce = ['enabled' => true] + $config->commerce;

	expect($gate->status())->toBe(CommerceGateStatus::Allowed);
});

// That it is left out below Pro is pinned in AdminTwigAdapterSettingsSectionsTest.
test('Commerce is in the settings list on a Pro site', function (): void {
	$sections = $this->c->get(AdminTwigAdapter::class)->settingsSections();

	expect($sections)->toHaveKey('commerce')
		->and($sections['commerce']['label'])->toBe('Commerce')
		->and($sections['commerce']['description'])->not->toBe('settings.commerce_desc');
});

test('the tax rate and shipping zone rows have schemas of their own', function (string $schema, array $fields): void {
	expect(array_keys($this->c->get(SchemaFetcher::class)->fetchSchema($schema)->properties))->toBe($fields);
})->with([
	['commerce-tax-rate', ['id', 'country', 'region', 'rate', 'label']],
	['commerce-shipping-zone', ['id', 'label', 'countries', 'regions', 'rate', 'freeOver']],
]);

test('the settings form renders with a field for each setting an operator chooses', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$html = (string)get('/admin/settings/commerce')->assertOk()->getBody();

	// The providers are a box to tick for each one installed, and this site
	// has none: the field is there, with nothing in it to name.
	expect($html)->toContain('data-type="checklist" style="--grid-area: providers;');

	foreach (['currency', 'customerCollection', 'orderNumberStart', 'orderNumberPrefix', 'taxMode', 'taxBy', 'taxShipping', 'taxRates', 'shippingMode', 'shippingFlatRate', 'shippingFreeOver', 'shippingZones', 'receiptMailer', 'paymentFailedMailer', 'accountMailer', 'guestAccounts', 'downloadTtlHours', 'downloadMaxCount', 'pendingOrderTtlHours', 'cartMaxLines', 'cartMaxQty', 'customPriceMax', 'checkoutAttributes', 'returnPage', 'payPage', 'checkoutMode', 'grantableGroups', 'businessName', 'businessAddress', 'businessTaxId'] as $field) {
		expect($html)->toContain('name="' . $field . '"', $field);
	}
});

// A country is chosen by name. The row stores its two-letter code, which is
// what an address is matched by, so nobody has to know that Germany is DE.
test('a tax rate\'s country is chosen from a list of countries, with one choice for everywhere', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$html = (string)get('/admin/settings/commerce')->assertOk()->getBody();

	preg_match('/<select[^>]*name="country"[^>]*>(.*?)<\/select>/s', $html, $select);
	$options = $select[1] ?? '';

	expect($options)->toContain('>United States</option>', 'value="US"', 'value="DE"', '>Germany</option>')
		// Everywhere comes first, and is what a new row starts as. The form
		// writes an empty value as a bare `value`.
		->and(preg_match('/^\s*<option value(="")?>Everywhere<\/option>/', $options))->toBe(1);
});

// A tax rate is a few short values, edited in place. A shipping zone holds
// lists of countries and regions, which need the room of a dialog.
test('tax rates are a table and shipping zones are a deck', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$html = (string)get('/admin/settings/commerce')->assertOk()->getBody();

	expect($html)->toContain('data-type="deckTable" style="--grid-area: taxRates;')
		->toContain('data-type="deck" style="--grid-area: shippingZones;');
});

// A zone's id is made for it and hidden, so the deck names each zone by the
// label the owner gave it, and its form is laid out and not one long column.
test('a shipping zone is named by its label and has a layout of its own', function (): void {
	$schema = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/resources/schemas/settings/commerce.json'), true);
	$zone   = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/resources/schemas/commerce-shipping-zone.json'), true);

	expect($schema['properties']['shippingZones']['settings']['deckItemLabel'] ?? null)->toBe('${label}')
		->and($zone['formgrid'] ?? '')->toBe("label label\ncountries regions\nrate freeOver");
});

// A row's id is the store's own business: it is made for the row, named for
// what the row is, and never shown.
test('a row\'s id is made for it and kept out of sight', function (string $schema, string $pattern, string $heading): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$id = $this->c->get(SchemaFetcher::class)->fetchSchema($schema)->properties['id'];

	expect($id['settings']['autogen'] ?? null)->toBe($pattern)
		->and($id['settings']['hide'] ?? null)->toBeTrue()
		->and((string)get('/admin/settings/commerce')->getBody())->not->toContain('>' . $heading . '</span>');
})->with([
	['commerce-tax-rate', 'tax_${uid}', 'Rate ID'],
	['commerce-shipping-zone', 'zone_${uid}', 'Zone ID'],
]);

// Countries are picked by name from the same list everywhere.
test('a shipping zone\'s countries are chosen from the list of countries', function (): void {
	$countries = $this->c->get(SchemaFetcher::class)->fetchSchema('commerce-shipping-zone')->properties['countries'];

	expect($countries['field'])->toBe('list')
		->and($countries['settings']['propertyOptions'] ?? null)->toBe('countries');
});

// A multiselect that offers the site's access groups. A click adds or
// removes a group (javascript/totalform/multiselect.js), with no key to hold.
test('the groups a product may grant are chosen from the site\'s access groups', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$html = (string)get('/admin/settings/commerce')->assertOk()->getBody();

	expect($html)->toContain('data-type="multiselect" style="--grid-area: grantableGroups;')
		->toContain('<select id=')
		->and(preg_match('/<select[^>]*name="grantableGroups"[^>]*multiple/', $html))->toBe(1);
});

describe('the settings form', function (): void {
	beforeEach(function (): void {
		signInAs($this->app, 'admin-user-test-com', 'auth');
		$this->html  = (string)get('/admin/settings/commerce')->assertOk()->getBody();
		$this->field = function (string $name): string {
			preg_match('/<div class="form-field[^>]*--grid-area: ' . $name . ';.*?(?=<div class="form-field|<h3 |<\/form>)/s', $this->html, $found);

			return $found[0] ?? '';
		};
	});

	// The switch for the whole store is the first thing on the page, and off until someone turns it on.
	test('Enable Commerce is a toggle at the top, off on a new site', function (): void {
		$toggle = ($this->field)('enabled');

		expect($toggle)->toContain('Enable Commerce')
			->and($toggle)->toContain('type="checkbox"')
			->and($toggle)->not->toMatch('/<input[^>]*name="enabled"[^>]*\\schecked/')
			->and(strpos($this->html, '--grid-area: enabled;'))->toBeLessThan(strpos($this->html, '--grid-area: currency;'));
	});

	// A currency is chosen by name. The store keeps its three-letter code.
	test('the store currency is chosen from the currencies in use today', function (): void {
		$currency = ($this->field)('currency');

		expect($currency)->toContain('data-type="select"', '<option value="USD" selected>US Dollar (USD)</option>', '>Euro (EUR)</option>', '>Japanese Yen (JPY)</option>')
			// The German mark went out of use in 2002.
			->not->toContain('value="DEM"');
	});

	test('the customer accounts collection is chosen from the collections people sign in to', function (): void {
		$customers = ($this->field)('customerCollection');

		expect($customers)->toContain('data-type="select"', 'value="auth"')
			->not->toContain('value="products"');
	});

	test('a choice between two or three things shows every choice', function (string $name, array $labels): void {
		expect(($this->field)($name))->toContain('data-type="radio"', 'type="radio"', ...$labels);
	})->with([
		['checkoutMode', ["On the provider's page", 'On this site']],
		['taxMode', ['No tax', 'Added at checkout', 'Included in prices']],
		['shippingMode', ['No shipping', 'Flat rate', 'By zone']],
	]);

	// One under the other, so each choice is read on its own line.
	test('the choices of a radio setting are stacked', function (string $name): void {
		expect(($this->field)($name))->toContain('data-type="radio"')->not->toContain('--fieldset-grid-size');
	})->with(['checkoutMode', 'taxMode', 'shippingMode']);

	// A setting that does nothing with the choice made above it is not shown.
	test('the tax and shipping settings show only what the choice above them uses', function (string $name, string $watch, string $operator, string|array $value): void {
		$schema     = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/resources/schemas/settings/commerce.json'), true);
		$visibility = $schema['properties'][$name]['settings']['visibility'] ?? null;

		expect($visibility)->toBe(['watch' => $watch, 'value' => $value, 'operator' => $operator])
			// And the form is told, so it can show and hide the field as the choice changes.
			->and(($this->field)($name))->toContain('&quot;visibility&quot;');
	})->with([
		'Tax Shipping, when tax is charged'      => ['taxShipping', 'taxMode', '!=', 'none'],
		// Always there with tax on: the rates are the store's way, or what a provider that cannot work out tax falls back on.
		'Tax Rates, when tax is charged'         => ['taxRates', 'taxMode', '!=', 'none'],
		'Tax Worked Out By, when tax is charged' => ['taxBy', 'taxMode', '!=', 'none'],
		'Flat Rate, for a flat rate'             => ['shippingFlatRate', 'shippingMode', '==', 'flat'],
		'Free Shipping Over, for a flat rate'    => ['shippingFreeOver', 'shippingMode', '==', 'flat'],
		'Shipping Zones, by zone'                => ['shippingZones', 'shippingMode', '==', 'zones'],
	]);

	// Whether there is tax, and who works it out, are two questions.
	test('tax can be left to the payment provider, as a setting of its own', function (): void {
		expect(($this->field)('taxBy'))->toContain('data-type="radio"', 'value="table"', 'value="provider"', 'The payment provider, when it can')
			->and(($this->field)('taxMode'))->not->toContain('value="provider"');
	});

	test('an amount of money is a price field', function (string $name): void {
		expect(($this->field)($name))->toContain('data-type="price"');
	})->with(['shippingFlatRate', 'shippingFreeOver']);

	// It was the address in one refusal message. Nobody needs to change it.
	test('there is no link to add Commerce to set', function (): void {
		expect($this->html)->not->toContain('name="purchaseUrl"');
	});

	test('the payment page is offered only when checkout is on this site, where it is used', function (): void {
		$schema = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/resources/schemas/settings/commerce.json'), true);

		expect($schema['properties']['payPage']['settings']['visibility'] ?? null)->toBe(['watch' => 'checkoutMode', 'value' => 'embedded', 'operator' => '==']);
	});

	// A page is found by its name, so the two page lists are in name order,
	// not in the order the pages were made.
	test('the pages offered as Order Page and Payment Page are sorted by name', function (string $name): void {
		$this->c->get(BuilderInstaller::class)->ensurePagesCollection();
		foreach (['a1' => 'Zebra', 'b2' => 'apple', 'c3' => 'Mango'] as $id => $title) {
			$this->c->get(ObjectSaver::class)->saveObject('builder-pages', ['id' => $id, 'title' => $title, 'route' => '/' . $id, 'template' => '']);
		}

		$html = (string)get('/admin/settings/commerce')->assertOk()->getBody();
		preg_match('#<select[^>]*name="' . $name . '"[^>]*>(.*?)</select>#s', $html, $select);
		preg_match_all('#<option[^>]*value="(a1|b2|c3)"#', $select[1] ?? '', $options);

		expect($options[1])->toBe(['b2', 'c3', 'a1']);
	})->with(['returnPage', 'payPage']);

	// A store sells in one currency, and its amounts are typed in it.
	test('the amounts are in the store\'s currency', function (string $name): void {
		$config           = $this->c->get(Config::class);
		$config->commerce = ['currency' => 'GBP'] + $config->commerce;
		$html             = (string)get('/admin/settings/commerce')->getBody();

		preg_match('/<div class="form-field[^>]*--grid-area: ' . $name . ';.*?(?=<div class="form-field|<h3 |<\/form>)/s', $html, $found);

		expect($found[0] ?? '')->toContain('&quot;currency&quot;:&quot;GBP&quot;', '£');
	})->with(['shippingFlatRate', 'shippingFreeOver']);

	// Order Page first: it is always there. Payment Page comes and goes with
	// the Checkout choice, and on the right its going leaves no gap.
	test('the two pages a store can replace sit side by side, Order Page first', function (): void {
		$schema = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/resources/schemas/settings/commerce.json'), true);

		expect($schema['formgrid'])->toContain("returnPage payPage\n");
	});
});

test('a shipping zone\'s amounts are price fields', function (string $name): void {
	expect($this->c->get(SchemaFetcher::class)->fetchSchema('commerce-shipping-zone')->properties[$name]['field'])->toBe('price');
})->with(['rate', 'freeOver']);

// The store goes by the site's name (Settings → General). A second name to
// keep in step with it would be one more thing to get wrong.
test('there is no store name to set: the store goes by the site\'s name', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	expect((string)get('/admin/settings/commerce')->getBody())->not->toContain('name="storeName"');
});

// Payments is what a new store sets first, and the currency is part of how
// it is paid. The settings for customer accounts are a group of their own,
// lower down, beside the emails.
test('payments come first with the currency, and customer accounts have a group of their own', function (): void {
	$schema = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/resources/schemas/settings/commerce.json'), true);

	expect($schema['formgrid'])->toStartWith("enabled enabled\n---Payments---\ncurrency .\nproviders providers\n")
		->toContain("---Customer Accounts---\ncustomerCollection .\nguestAccounts guestAccounts\n---Email---")
		->not->toContain('---Store---');

	// Every property has a place in the form, and the form names no other.
	preg_match_all('/^(?!---)(\S+)(?: (\S+))?$/m', $schema['formgrid'], $rows);
	$placed = array_values(array_unique(array_filter(array_merge($rows[1], $rows[2]), fn (string $name): bool => $name !== '.' && $name !== '')));
	sort($placed);
	$properties = array_keys($schema['properties']);
	sort($properties);

	expect($placed)->toBe($properties);
});

// The seller's legal details are a group of their own beside the tax
// settings: a name, an address typed as lines, and a tax ID nobody checks.
test('the business details are a group of their own, with the address as a box of lines', function (): void {
	$schema = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/resources/schemas/settings/commerce.json'), true);

	expect($schema['formgrid'])->toContain("---Business Details---\nbusinessName businessTaxId\nbusinessAddress businessAddress\n---Tax---")
		->and($schema['properties']['businessAddress']['field'])->toBe('textarea')
		->and($schema['properties']['businessName']['field'])->toBe('text')
		->and($schema['properties']['businessTaxId']['field'])->toBe('text')
		// Free text: no pattern, and none of the three is required.
		->and($schema['properties']['businessTaxId'])->not->toHaveKey('pattern')
		->and($schema['required'] ?? [])->not->toContain('businessName', 'businessAddress', 'businessTaxId');
});

// Who a reply goes to is set where every other email's is: on the email's
// own template, under Mailer.
test('there is no store email to set: a receipt\'s reply-to is set on its template', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	expect((string)get('/admin/settings/commerce')->getBody())->not->toContain('name="storeEmail"');
});

test('every locale names the section', function (): void {
	foreach (glob(dirname(__DIR__, 3) . '/resources/translations/admin.*.php') ?: [] as $file) {
		$strings = require $file;

		expect($strings)->toHaveKeys(['settings.commerce', 'settings.commerce_desc'], basename($file));
	}
});

/*
 * Which collection each kind of store record is kept in. The six choices are
 * one card, saved as `commerce.collections`: the same key tcms.php sets.
 */
describe('the collections a store keeps its records in', function (): void {
	beforeEach(function (): void {
		signInAs($this->app, 'admin-user-test-com', 'auth');
		$this->select = function (string $role): string {
			$html = (string)get('/admin/settings/commerce')->assertOk()->getBody();
			preg_match('/<select[^>]*name="' . $role . '"[^>]*>(.*?)<\/select>/s', $html, $found);

			return $found[1] ?? '';
		};
		// As tcms.php would: in the configuration, and in no settings file.
		$this->use = function (string $role, string $collection): void {
			$config           = $this->c->get(Config::class);
			$config->commerce = ['collections' => [$role => $collection] + $config->commerce['collections']] + $config->commerce;
			$merged           = new ReflectionProperty(Config::class, 'rawSettings');
			$merged->setValue($config, ['commerce' => $config->commerce] + $merged->getValue($config));
		};
	});

	test('there is a choice for each kind of record, in a section of its own', function (): void {
		$html   = (string)get('/admin/settings/commerce')->assertOk()->getBody();
		$schema = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/resources/schemas/settings/commerce.json'), true);

		expect($html)->toContain('data-type="card" style="--grid-area: collections;')
			->and($schema['formgrid'])->toContain("---Collections---\ncollections collections");

		foreach (['products', 'orders', 'transactions', 'carts', 'subscriptions', 'discounts'] as $role) {
			expect(($this->select)($role))->not->toBe('', $role);
		}
	});

	// Before the install the collections are not there. The id the store will
	// use is still the choice, so saving the form changes nothing.
	test('before the install each choice is the collection the store will use', function (string $role): void {
		expect(($this->select)($role))->toContain('<option value="' . $role . '" selected>' . $role . ' (not created yet)</option>');
	})->with(['products', 'orders', 'transactions', 'carts', 'subscriptions', 'discounts']);

	test('after the install each choice is its own collection, and no other kind is offered', function (): void {
		$this->c->get(CommerceInstaller::class)->install();

		expect(($this->select)('orders'))->toContain('<option value="orders" selected>Orders</option>')
			->not->toContain('value="products"', 'value="carts"', 'not created yet')
			->and(($this->select)('products'))->toContain('<option value="products" selected>Products</option>')
			->not->toContain('value="orders"', 'value="auth"');
	});

	// A store's own product schema is built on the product parts. Its collection is a products collection.
	test('a collection on a product schema of the store\'s own can be chosen for products, and only for products', function (): void {
		$this->c->get(CommerceInstaller::class)->install();
		$this->c->get(SchemaSaver::class)->saveSchema(['id' => 'book', 'type' => 'object', 'inheritFrom' => ['commerce-product-base'], 'properties' => []]);
		$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'books', 'name' => 'Books', 'schema' => 'book']);

		expect(($this->select)('products'))->toContain('<option value="books">Books</option>', '<option value="products" selected>Products</option>')
			->and(($this->select)('orders'))->not->toContain('value="books"');
	});

	// tcms.php can name a collection the install has still to make. The form
	// must show it, or the first save would put the default back in its place.
	test('a collection named in tcms.php that is not there yet stays the choice', function (): void {
		$this->c->get(CommerceInstaller::class)->install();
		($this->use)('orders', 'shop-orders');

		expect(($this->select)('orders'))->toContain('<option value="shop-orders" selected>shop-orders (not created yet)</option>', '<option value="orders">Orders</option>');
	});

	test('a chosen collection that is on another schema is shown for what it is', function (): void {
		$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'ledger', 'name' => 'Ledger', 'schema' => 'blog']);
		($this->use)('orders', 'ledger');

		expect(($this->select)('orders'))->toContain('<option value="ledger" selected>Ledger (on another schema)</option>');
	});

	// settings.json edited by hand can hold some of the six and not the rest.
	test('a choice missing from the saved settings is still the one the store uses', function (): void {
		$this->c->get(SettingsSaver::class)->saveSettings(['commerce' => ['collections' => ['products' => 'books']]]);
		($this->use)('orders', 'shop-orders');

		expect(($this->select)('orders'))->toContain('<option value="shop-orders" selected>shop-orders (not created yet)</option>');
	});

	test('a save writes the choices where the store reads them', function (): void {
		$this->c->get(SettingsSaver::class)->saveSection('commerce', ['collections' => [
			'products' => 'books', 'orders' => 'orders', 'transactions' => 'transactions', 'carts' => 'carts', 'subscriptions' => 'subscriptions', 'discounts' => 'discounts',
		]]);

		$saved = (array)json_decode((string)file_get_contents(cmsDataDir() . '.system/settings.json'), true);

		expect($saved['commerce']['collections']['products'] ?? null)->toBe('books')
			->and(Config::init()->commerce['collections'])->toBe([
				'products' => 'books', 'orders' => 'orders', 'transactions' => 'transactions', 'carts' => 'carts', 'subscriptions' => 'subscriptions', 'discounts' => 'discounts',
			]);
	});

	test('a choice for something that is not a kind of store record offers nothing', function (): void {
		expect((new FormOptionSources($this->c->get(FormServices::class)))->commerceCollectionOptions('customers'))->toBe([]);
	});
});

/*
 * The two emails are chosen from the site's mailer templates, and until
 * `tcms commerce:install` has run the two Commerce templates are not among
 * them. The documented order is to save this form first and install second.
 * With no option selected a browser shows the first template there is, and
 * the save stored it for both emails: a buyer would have had that as a receipt.
 */
describe('the emails a store sends', function (): void {
	beforeEach(function (): void {
		signInAs($this->app, 'admin-user-test-com', 'auth');
		// A template of the site's own, as most sites have before they sell anything.
		$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('mailer');
		$this->c->get(ObjectSaver::class)->saveObject('mailer', ['id' => 'contact-notice', 'name' => 'Contact notice', 'to' => 'owner@site.test', 'subject' => 'New message', 'bodyHtml' => '<p>Hello</p>']);
		$this->select = function (string $name): string {
			$html = (string)get('/admin/settings/commerce')->assertOk()->getBody();
			preg_match('/<select[^>]*name="' . $name . '"[^>]*>(.*?)<\/select>/s', $html, $found);

			return $found[1] ?? '';
		};
	});

	test('before the install an untouched email is saved as empty, which means the Commerce template', function (string $name, string $template): void {
		expect(($this->select)($name))
			->toContain('<option value class="placeholder" disabled selected>' . $template . '</option>', '<option value="contact-notice">Contact notice</option>')
			->and(substr_count(($this->select)($name), ' selected>'))->toBe(1);
	})->with([
		['receiptMailer', 'commerce-receipt'],
		['paymentFailedMailer', 'commerce-payment-failed'],
		['accountMailer', 'commerce-account'],
		['refundMailer', 'commerce-refund'],
	]);

	test('after the install each email is its Commerce template', function (string $name, string $template): void {
		$this->c->get(CommerceInstaller::class)->install();

		expect(($this->select)($name))
			->toMatch('/<option value="' . $template . '" selected>[^<]+<\/option>/')
			->toContain('<option value class="placeholder" disabled>' . $template . '</option>')
			->and(substr_count(($this->select)($name), ' selected>'))->toBe(1);
	})->with([
		['receiptMailer', 'commerce-receipt'],
		['paymentFailedMailer', 'commerce-payment-failed'],
		['accountMailer', 'commerce-account'],
		['refundMailer', 'commerce-refund'],
	]);

	test('a template the site chose is still the choice', function (): void {
		$this->c->get(SettingsSaver::class)->saveSection('commerce', ['receiptMailer' => 'contact-notice']);

		expect(($this->select)('receiptMailer'))->toContain('<option value="contact-notice" selected>Contact notice</option>', '<option value class="placeholder" disabled>commerce-receipt</option>');
	});

	test('a saved template that has since been deleted is not replaced by the first one there is', function (): void {
		$this->c->get(SettingsSaver::class)->saveSection('commerce', ['receiptMailer' => 'gone']);

		expect(($this->select)('receiptMailer'))->toContain('<option value class="placeholder" disabled selected>commerce-receipt</option>', '<option value="contact-notice">Contact notice</option>');
	});

	// What the empty value means, at the place it is read.
	test('an empty setting is the Commerce template', function (): void {
		$config           = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->commerce = ['receiptMailer' => '', 'paymentFailedMailer' => ''];

		expect((new CommerceSettings($config))->receiptMailer())->toBe('commerce-receipt')
			->and((new CommerceSettings($config))->paymentFailedMailer())->toBe('commerce-payment-failed');
	});
});
