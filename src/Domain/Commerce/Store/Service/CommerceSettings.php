<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Store\Service;

use TotalCMS\Domain\Auth\Login\Service\UserValidationService;
use TotalCMS\Support\Config;

/**
 * The store's settings (the `commerce` section), read through one class.
 *
 * Settings come from a form, from `config/tcms.php` and from hand-edited
 * JSON, so any of them can be missing or the wrong shape. Each accessor
 * returns a value the engine can use without checking it again: a currency is
 * a currency code, a mode is one of the modes, a count is at least one.
 *
 * Money-like settings (`shippingFlatRate`, `shippingFreeOver`, a zone's rate)
 * and tax rates stay decimal strings here. They become Money at one place,
 * so that `8.875` is never a float.
 *
 * One accessor per setting is the point of the class.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 * @SuppressWarnings("PHPMD.TooManyMethods")
 */
final readonly class CommerceSettings
{
	public const string DEFAULT_CURRENCY = 'USD';

	/** The most a buyer may name, in major units, when the setting cannot be read. config/defaults.php ships the same number. */
	public const float DEFAULT_CUSTOM_PRICE_MAX = 10000.0;

	/** What each kind of commerce record is stored in, unless the site says otherwise. */
	private const array COLLECTIONS = [
		'products'      => 'products',
		'orders'        => 'orders',
		'transactions'  => 'transactions',
		'carts'         => 'carts',
		'subscriptions' => 'subscriptions',
		'discounts'     => 'discounts',
	];

	public function __construct(private Config $config)
	{
	}

	/**
	 * Whether the site has switched Commerce on (Settings → Commerce). Off
	 * until someone does: a license that allows a store does not put one in
	 * the admin of a site that does not want it.
	 */
	public function enabled(): bool
	{
		return $this->setting('enabled') === true;
	}

	/** The store's currency, as a three-letter code. Every price and order is in it. */
	public function currency(): string
	{
		$currency = strtoupper($this->text('currency'));

		return preg_match('/^[A-Z]{3}\z/', $currency) === 1 ? $currency : self::DEFAULT_CURRENCY;
	}

	/**
	 * What the store calls itself, on a receipt and anywhere else: the
	 * site's name (Settings → General). The store has no second name to
	 * keep in step with it.
	 */
	public function storeName(): string
	{
		return $this->config->displayName();
	}

	/**
	 * The seller's legal name, for a receipt or an invoice: often not what
	 * the site calls itself. Until one is set it is the site's name, so a
	 * store that has set nothing prints what it always did.
	 *
	 * What a page or a mail prints is BusinessDetails::name(), which reads
	 * the Organization Name of the Site SEO settings before the site's name.
	 */
	public function businessName(): string
	{
		return $this->ownBusinessName() ?: $this->storeName();
	}

	/** The Business Name as Settings → Commerce has it, '' when it has none. */
	public function ownBusinessName(): string
	{
		return $this->text('businessName');
	}

	/**
	 * The seller's address as the lines that were typed, without the empty
	 * ones: an address runs from two lines to five, by country.
	 *
	 * @return list<string>
	 */
	public function businessAddress(): array
	{
		$address = $this->setting('businessAddress');
		$lines   = is_string($address) ? (preg_split('/\R/u', $address) ?: []) : (is_array($address) ? $address : []);

		return array_values(array_filter(
			array_map(static fn (mixed $line): string => is_string($line) ? trim($line) : '', $lines),
			static fn (string $line): bool => $line !== '',
		));
	}

	/** The seller's tax ID as they write it ("VAT DE123456789"), or ''. Nothing checks it. */
	public function businessTaxId(): string
	{
		return $this->text('businessTaxId');
	}

	/**
	 * The collection one kind of commerce record is stored in.
	 *
	 * @param string $role products, orders, transactions, carts, subscriptions or discounts
	 *
	 * @throws \InvalidArgumentException for any other role
	 */
	public function collection(string $role): string
	{
		if (!isset(self::COLLECTIONS[$role])) {
			throw new \InvalidArgumentException("'{$role}' is not a kind of commerce record");
		}

		$collections = $this->setting('collections');
		$named       = is_array($collections) ? ($collections[$role] ?? '') : '';

		return is_string($named) && trim($named) !== '' ? trim($named) : self::COLLECTIONS[$role];
	}

	/** The auth collection customer accounts live in; empty when the store is guest-only. */
	public function customerCollection(): string
	{
		return $this->text('customerCollection');
	}

	/**
	 * Whether a guest's paid order is put in an account, one made for them
	 * when no account has their email. Off unless switched on, and off on a
	 * store with no customer accounts collection, whatever the switch says.
	 */
	public function guestAccounts(): bool
	{
		return $this->setting('guestAccounts') === true && $this->customerCollection() !== '';
	}

	/**
	 * The payment providers switched on, in the order checkout shows them.
	 *
	 * @return list<string>
	 */
	public function enabledProviders(): array
	{
		return $this->names('providers');
	}

	public function orderNumberStart(): int
	{
		return $this->atLeastOne('orderNumberStart', 1001);
	}

	/** Shown before an order number. The number itself is stored as an integer. */
	public function orderNumberPrefix(): string
	{
		$prefix = $this->setting('orderNumberPrefix');

		return is_string($prefix) ? $prefix : '#';
	}

	/** `none`, `exclusive` (tax is added at checkout) or `inclusive` (prices include it). */
	public function taxMode(): string
	{
		return $this->oneOf('taxMode', ['none', 'exclusive', 'inclusive']);
	}

	/**
	 * Who works the tax out: `table`, the store from its own rates, or
	 * `provider`, the payment provider when it can (Stripe Tax) and the
	 * store's rates when it cannot.
	 */
	public function taxBy(): string
	{
		return $this->oneOf('taxBy', ['table', 'provider']);
	}

	public function taxShipping(): bool
	{
		return $this->setting('taxShipping') === true;
	}

	/**
	 * @return list<array{country:string, region:string, rate:string, label:string}> each rate a decimal percent string, such as "8.875"
	 */
	public function taxRates(): array
	{
		$rates = [];
		foreach ($this->items('taxRates') as $rate) {
			$rates[] = [
				'country' => strtoupper($this->field($rate, 'country')),
				'region'  => $this->field($rate, 'region'),
				'rate'    => $this->field($rate, 'rate'),
				'label'   => $this->field($rate, 'label'),
			];
		}

		return $rates;
	}

	/** `none`, `flat` (one rate for every order) or `zones` (a rate by destination). */
	public function shippingMode(): string
	{
		return $this->oneOf('shippingMode', ['none', 'flat', 'zones']);
	}

	/** A decimal string in the store's currency. */
	public function shippingFlatRate(): string
	{
		return $this->amount('shippingFlatRate') ?: '0';
	}

	/**
	 * Orders at or over this ship free; empty means never. A decimal string.
	 * An amount of nothing is no threshold: free over nothing would be free
	 * for everyone.
	 */
	public function shippingFreeOver(): string
	{
		$over = $this->amount('shippingFreeOver');

		return (float)$over > 0 ? $over : '';
	}

	/**
	 * @return list<array<string,mixed>> each with id, label, countries, regions, rate and freeOver
	 */
	public function shippingZones(): array
	{
		return $this->items('shippingZones');
	}

	/** The mailer that sends an order's receipt, and a renewal's. */
	public function receiptMailer(): string
	{
		return $this->text('receiptMailer') ?: 'commerce-receipt';
	}

	/** The mailer sent once for each renewal payment that fails. */
	public function paymentFailedMailer(): string
	{
		return $this->text('paymentFailedMailer') ?: 'commerce-payment-failed';
	}

	/** The mailer sent once to a guest buyer when checkout makes an account for them. */
	public function accountMailer(): string
	{
		return $this->text('accountMailer') ?: 'commerce-account';
	}

	/** The mailer sent to the buyer each time the provider confirms a refund of their order. */
	public function refundMailer(): string
	{
		return $this->text('refundMailer') ?: 'commerce-refund';
	}

	public function downloadTtlHours(): int
	{
		return $this->atLeastOne('downloadTtlHours', 72);
	}

	public function downloadMaxCount(): int
	{
		return $this->atLeastOne('downloadMaxCount', 5);
	}

	/**
	 * The count at or under which a product is running low: what the
	 * dashboard lists and `stock.low` goes by. 0 is no line at all: nothing
	 * is low until it is gone.
	 */
	public function lowStockAt(): int
	{
		$value = $this->setting('lowStockAt');

		return is_numeric($value) ? max(0, (int)$value) : 5;
	}

	/** How long an order that was started and never paid is kept before it is canceled. */
	public function pendingOrderTtlHours(): int
	{
		return $this->atLeastOne('pendingOrderTtlHours', 24);
	}

	public function cartMaxLines(): int
	{
		return $this->atLeastOne('cartMaxLines', 100);
	}

	public function cartMaxQty(): int
	{
		return $this->atLeastOne('cartMaxQty', 99);
	}

	/** The most a buyer may name for a product that lets them choose the price. */
	public function customPriceMax(): float
	{
		$value = $this->setting('customPriceMax');

		return is_numeric($value) && is_finite((float)$value) && (float)$value > 0 ? (float)$value : self::DEFAULT_CUSTOM_PRICE_MAX;
	}

	/**
	 * The extra values checkout may take from the buyer, by name. Anything not
	 * named here is dropped.
	 *
	 * @return list<string>
	 */
	public function checkoutAttributes(): array
	{
		return $this->names('checkoutAttributes');
	}

	/** The Site Builder page that shows an order after payment; empty for the built-in page. */
	public function returnPage(): string
	{
		return $this->text('returnPage');
	}

	/** The Site Builder page that holds on-page checkout; empty for the built-in page. */
	public function payPage(): string
	{
		return $this->text('payPage');
	}

	/** `hosted` (the provider's page) unless the site asked for `embedded` (payment on the store's own page). */
	public function checkoutMode(): string
	{
		return $this->setting('checkoutMode') === 'embedded' ? 'embedded' : 'hosted';
	}

	/**
	 * The access groups a product may grant its buyer.
	 *
	 * The admin group is never one of them, whatever the setting says: a
	 * product that granted it would let anyone who can edit products, and buy
	 * one, make themselves an administrator.
	 *
	 * @return list<string>
	 */
	public function grantableGroups(): array
	{
		return array_values(array_diff($this->names('grantableGroups'), [UserValidationService::ADMINGROUP]));
	}

	/** Read when asked, not when built: this class is built while the app boots. */
	private function setting(string $key): mixed
	{
		return $this->config->commerce[$key] ?? null;
	}

	private function text(string $key): string
	{
		$value = $this->setting($key);

		return is_string($value) ? trim($value) : '';
	}

	/**
	 * An amount of money as its digits, such as "4.95". A price field saves
	 * a number and a text box saved the digits as typed: both are read. ''
	 * for anything that is not an amount.
	 */
	private function amount(string $key): string
	{
		$value = $this->setting($key);
		if (is_int($value) || is_float($value)) {
			$value = (string)$value;
		}

		return is_string($value) && preg_match('/^\d+(\.\d+)?\z/', trim($value)) === 1 ? trim($value) : '';
	}

	private function atLeastOne(string $key, int $default): int
	{
		$value = $this->setting($key);

		return is_numeric($value) ? max(1, (int)$value) : $default;
	}

	/** @param list<string> $allowed the first is the fallback */
	private function oneOf(string $key, array $allowed): string
	{
		$value = $this->setting($key);

		return is_string($value) && in_array($value, $allowed, true) ? $value : $allowed[0];
	}

	/**
	 * A list of plain names: trimmed, no empties, no duplicates, nothing that is not a string.
	 *
	 * @return list<string>
	 */
	private function names(string $key): array
	{
		$value = $this->setting($key);
		$names = [];
		foreach (is_array($value) ? $value : [] as $name) {
			if (is_string($name) && trim($name) !== '') {
				$names[] = trim($name);
			}
		}

		return array_values(array_unique($names));
	}

	/**
	 * A list of records. The settings form saves a deck (records keyed by
	 * their id); `config/tcms.php` and the defaults hold a plain list. Either
	 * way this is the records, in order.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function items(string $key): array
	{
		$value = $this->setting($key);
		$items = [];
		foreach (is_array($value) ? $value : [] as $item) {
			if (is_array($item)) {
				$items[] = $item;
			}
		}

		return $items;
	}

	/** @param array<mixed> $item */
	private function field(array $item, string $key): string
	{
		return is_scalar($item[$key] ?? null) ? trim((string)$item[$key]) : '';
	}
}
