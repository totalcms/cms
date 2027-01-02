<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Order\Data;

use TotalCMS\Domain\Commerce\Contract\TaxCalculator;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Order\Service\OrderStateMachine;
use TotalCMS\Domain\Commerce\Payment\Data\OrderView;
use TotalCMS\Domain\Commerce\Store\Data\AttentionDismissal;
use TotalCMS\Domain\Money\Money;

/**
 * A stored order, read through names instead of array keys.
 *
 * It does not change: every `with…` gives back a new one, and nothing is
 * written until {@see OrderRepository} saves it. Every amount is minor units
 * of {@see currency()}.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one reader per field of
 * @SuppressWarnings("PHPMD.ExcessivePublicCount") the order record, so no
 * @SuppressWarnings("PHPMD.TooManyMethods")       caller spells a key
 */
final readonly class OrderData
{
	public const string KIND_CHECKOUT = 'checkout';
	public const string KIND_RENEWAL  = 'renewal';

	/** Where an order keeps the payment it was held for review with: flags.heldPayment. */
	public const string HELD_PAYMENT = 'heldPayment';

	/**
	 * The payment statuses in which the store holds money for an order. For
	 * code that has a row of the index and no order: ask {@see holdsPayment()}
	 * otherwise.
	 */
	public const array HOLDS_PAYMENT = ['paid', 'partially_refunded', 'disputed'];

	/** The payment statuses of an order that is paid and not in dispute: {@see paidUndisputed()}. */
	private const array PAID_UNDISPUTED = ['paid', 'partially_refunded'];

	/** The type of a line that is delivered as a download. */
	private const string DIGITAL = 'digital';

	/** @param array<string,mixed> $data the order as stored */
	public function __construct(private array $data)
	{
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return $this->data;
	}

	// ─── Identity ──────────────────────────────────────────────────────────

	public function id(): string
	{
		return $this->text('id');
	}

	public function number(): int
	{
		return $this->whole('number');
	}

	/** checkout | renewal */
	public function kind(): string
	{
		return $this->text('kind') ?: self::KIND_CHECKOUT;
	}

	public function isRenewal(): bool
	{
		return $this->kind() === self::KIND_RENEWAL;
	}

	public function subscriptionId(): string
	{
		return $this->text('subscriptionId');
	}

	/** The secret that signs this order's links for a buyer without an account. Never shown or sent. */
	public function accessToken(): string
	{
		return $this->text('accessToken');
	}

	/** The cart this order was started from, so a later checkout of the same cart can find it. */
	public function cartKey(): string
	{
		$key = $this->metadata()['cartKey'] ?? '';

		return is_string($key) ? $key : '';
	}

	// ─── Status ────────────────────────────────────────────────────────────

	/** open | completed | canceled */
	public function status(): string
	{
		return $this->text('status');
	}

	/**
	 * Whether the order was given up on: canceled before anyone paid, left
	 * until it expired, or refunded in full while its payment was held for
	 * review. Nothing was sold, and nothing it was to start will start.
	 *
	 * The payment status alone does not say: an order given up by a refund
	 * reads `refunded`, as one paid, delivered and then refunded does.
	 */
	public function wasGivenUp(): bool
	{
		return $this->status() === OrderStateMachine::CANCELED;
	}

	/** pending | paid | failed | expired | review | partially_refunded | refunded | disputed */
	public function paymentStatus(): string
	{
		return $this->text('paymentStatus');
	}

	/** unfulfilled | partial | fulfilled | not_required */
	public function fulfillmentStatus(): string
	{
		return $this->text('fulfillmentStatus');
	}

	/** '' or a reason: amount_mismatch, paid_after_expiry, provider_mismatch, oversold, fulfillment_incomplete, refund_failed, disputed. */
	public function needsAttention(): string
	{
		return $this->text('needsAttention');
	}

	/** @return array<string,mixed> the side effects that have run */
	public function flags(): array
	{
		return $this->map('flags');
	}

	public function hasFlag(string $flag): bool
	{
		return ($this->flags()[$flag] ?? false) === true;
	}

	/**
	 * The last time staff marked this order as handled: why it had needed
	 * someone, who said it was dealt with, and when. Empty when nobody has.
	 *
	 * @return array{reason: string, by: string, at: string}|array{}
	 */
	public function attentionDismissed(): array
	{
		return AttentionDismissal::from($this->flags());
	}

	// ─── Who ───────────────────────────────────────────────────────────────

	public function email(): string
	{
		return $this->text('email');
	}

	/** The language the buyer checked out in (`de_DE`), or '' for an order that kept none. */
	public function locale(): string
	{
		return $this->text('locale');
	}

	public function customerCollection(): string
	{
		return $this->text('customerCollection');
	}

	public function customerId(): string
	{
		return $this->text('customerId');
	}

	/** @return array<string,mixed> */
	public function shippingAddress(): array
	{
		return $this->map('shippingAddress');
	}

	/** @return array<string,mixed> */
	public function billingAddress(): array
	{
		return $this->map('billingAddress');
	}

	// ─── What ──────────────────────────────────────────────────────────────

	/** @return array<string,array<string,mixed>> line id => the line as it was sold */
	public function lines(): array
	{
		$lines = [];
		foreach ($this->map('lines') as $id => $line) {
			if (is_array($line)) {
				$lines[(string)$id] = $line;
			}
		}

		return $lines;
	}

	/** @return array<string,mixed>|null */
	public function line(string $lineId): ?array
	{
		return $this->lines()[$lineId] ?? null;
	}

	/**
	 * Whether no download of this order is still waiting to be delivered.
	 * That is so for an order with no downloads at all. Worked out from the
	 * lines, every time: what the order stores under the same name is a copy
	 * the orders table is asked about (see OrderRepository::paidUndelivered()).
	 */
	public function downloadsDelivered(): bool
	{
		return !array_any($this->lines(), static fn (array $line): bool => ($line['type'] ?? '') === self::DIGITAL
			&& !in_array($line['fulfillmentStatus'] ?? '', [OrderStateMachine::FULFILLED, OrderStateMachine::NOT_REQUIRED], true));
	}

	/** @return array<string,mixed> the checkout attributes the settings allowed */
	public function attributes(): array
	{
		return $this->map('attributes');
	}

	/** @return array<string,mixed> written by order-building listeners */
	public function metadata(): array
	{
		return $this->map('metadata');
	}

	// ─── Money ─────────────────────────────────────────────────────────────

	public function currency(): string
	{
		return $this->text('currency');
	}

	public function subtotal(): int
	{
		return $this->whole('subtotal');
	}

	public function discountTotal(): int
	{
		return $this->whole('discountTotal');
	}

	public function shippingTotal(): int
	{
		return $this->whole('shippingTotal');
	}

	public function taxTotal(): int
	{
		return $this->whole('taxTotal');
	}

	public function grandTotal(): int
	{
		return $this->whole('grandTotal');
	}

	public function grandTotalMoney(): Money
	{
		return Money::of($this->grandTotal(), $this->currency());
	}

	public function refundedTotal(): int
	{
		return $this->whole('refundedTotal');
	}

	/**
	 * The payment an order went to review with, as the provider reported
	 * it: where the money is, and how much of it is still there. It stays
	 * on the order once staff accept the payment, so a refund never asks
	 * for more than was paid. Null for an order that was never in review.
	 *
	 * `tax` and `orderTotal` are there when the provider worked the tax out
	 * itself: the tax inside `amount`, and the total the store had asked for.
	 *
	 * @return array{provider: string, paymentRef: string, amount: int, currency: string, subscriptionRef: string, customerRef: string, tax: int|null, orderTotal: int|null}|null
	 */
	public function heldPayment(): ?array
	{
		$held = $this->flags()[self::HELD_PAYMENT] ?? null;
		if (!is_array($held)) {
			return null;
		}
		$text   = static fn (string $key): string => is_string($held[$key] ?? null) ? $held[$key] : '';
		$amount = static fn (string $key): ?int => is_numeric($held[$key] ?? null) ? max(0, (int)$held[$key]) : null;

		return [
			'provider'        => $text('provider'),
			'paymentRef'      => $text('paymentRef'),
			'amount'          => is_numeric($held['amount'] ?? null) ? max(0, (int)$held['amount']) : 0,
			'currency'        => $text('currency'),
			'subscriptionRef' => $text('subscriptionRef'),
			'customerRef'     => $text('customerRef'),
			'tax'             => $amount('tax'),
			'orderTotal'      => $amount('orderTotal'),
		];
	}

	/** What the provider says it holds for an order that went to review, or null for an order that never did. */
	public function heldMoney(): ?Money
	{
		$held = $this->heldPayment();

		return $held === null || $held['currency'] === '' ? null : Money::of($held['amount'], $held['currency']);
	}

	/** The tax (`tax`) or the store's own total (`orderTotal`) of a held payment the provider taxed itself; null otherwise. */
	public function heldAmount(string $key): ?Money
	{
		$amount = $this->heldPayment()[$key] ?? null;

		return is_int($amount) ? Money::of($amount, $this->currency()) : null;
	}

	/**
	 * What changes on an order that left its tax to the provider, now that
	 * it is paid: it takes its tax and its total from the payment, and from
	 * here on reads like an order the store taxed itself. With no tax from
	 * the provider it is an order with none.
	 *
	 * @param int      $charged what the provider charged, tax and all
	 * @param int|null $tax     the tax the provider worked out, or null when it worked out none
	 *
	 * @return array<string,mixed> nothing for an order the store taxed itself
	 */
	public function taxFromPayment(int $charged, ?int $tax): array
	{
		if ($this->taxMode() !== TaxCalculator::PROVIDER) {
			return [];
		}
		if ($tax === null || $tax <= 0) {
			return ['taxMode' => TaxCalculator::NONE];
		}

		return [
			'taxTotal'   => $tax,
			'grandTotal' => $charged,
			// Charged more than was asked for: the tax went on top.
			'taxMode'    => $charged > $this->grandTotal() ? TaxCalculator::EXCLUSIVE : TaxCalculator::INCLUSIVE,
			'taxLines'   => [['label' => 'Tax', 'rate' => '', 'amount' => $tax]],
		];
	}

	/**
	 * How much of the order's total the provider was paid: all of it,
	 * unless staff accepted a payment that was for less.
	 */
	public function paidTotal(): int
	{
		$held = $this->heldPayment();

		return $held !== null && $held['currency'] === $this->currency() ? min($this->grandTotal(), $held['amount']) : $this->grandTotal();
	}

	/** none | exclusive | inclusive, or provider while an order whose tax is left to the payment provider waits to be paid */
	public function taxMode(): string
	{
		return $this->text('taxMode');
	}

	/** @return list<array<string,mixed>> */
	public function taxLines(): array
	{
		return array_values(array_filter($this->map('taxLines'), is_array(...)));
	}

	/** @return array<string,mixed> {rateId, label, amount}, or [] when nothing shipped */
	public function shippingLine(): array
	{
		return $this->map('shippingLine');
	}

	public function discountCode(): string
	{
		return $this->text('discountCode');
	}

	/** @return array<string,mixed> {code, type, value, amount, shippingWaived, recurring}, or [] */
	public function discountLine(): array
	{
		return $this->map('discountLine');
	}

	// ─── Payment ───────────────────────────────────────────────────────────

	public function provider(): string
	{
		return $this->text('provider');
	}

	public function providerSessionRef(): string
	{
		return $this->text('providerSessionRef');
	}

	public function providerPaymentRef(): string
	{
		return $this->text('providerPaymentRef');
	}

	/** On-page checkout only. Never shown, never in an event. */
	public function providerClientSecret(): string
	{
		return $this->text('providerClientSecret');
	}

	// ─── Staff ─────────────────────────────────────────────────────────────

	public function notes(): string
	{
		return $this->text('notes');
	}

	public function trackingNumber(): string
	{
		return $this->text('trackingNumber');
	}

	public function trackingUrl(): string
	{
		return $this->text('trackingUrl');
	}

	/** @return list<string> */
	public function tags(): array
	{
		return array_values(array_filter($this->map('tags'), is_string(...)));
	}

	// ─── When ──────────────────────────────────────────────────────────────

	public function created(): string
	{
		return $this->text('created');
	}

	public function paidAt(): string
	{
		return $this->text('paidAt');
	}

	public function updated(): string
	{
		return $this->text('updated');
	}

	// ─── Changes ───────────────────────────────────────────────────────────

	/**
	 * The same order with these fields changed.
	 *
	 * @param array<string,mixed> $changes
	 */
	public function with(array $changes): self
	{
		unset($changes['id']);

		return new self($changes + $this->data);
	}

	public function withStatuses(string $payment, string $fulfillment, string $status): self
	{
		return $this->with(['paymentStatus' => $payment, 'fulfillmentStatus' => $fulfillment, 'status' => $status]);
	}

	/** Mark a side effect as done, so a retry does not do it again. */
	public function withFlag(string $flag): self
	{
		return $this->with(['flags' => [$flag => true] + $this->flags()]);
	}

	/** The same order, no longer asking for someone, with why it had and who dealt with it kept. */
	public function withAttentionDismissed(string $reason, string $by): self
	{
		return $this->with(['needsAttention' => '', 'flags' => AttentionDismissal::onto($this->flags(), $reason, $by)]);
	}

	/**
	 * The same order with one line changed. Nothing changes for a line it does not have.
	 *
	 * @param array<string,mixed> $changes
	 */
	public function withLine(string $lineId, array $changes): self
	{
		$lines = $this->lines();
		if (!isset($lines[$lineId])) {
			return $this;
		}
		unset($changes['id']);
		$lines[$lineId] = $changes + $lines[$lineId];

		return $this->with(['lines' => $lines]);
	}

	/**
	 * Whether the store holds money for this order: paid, and not all of it
	 * given back. What is owed to a buyer is owed on such an order only. An
	 * order in dispute still counts: the money is the store's until the
	 * dispute is lost.
	 */
	public function holdsPayment(): bool
	{
		return in_array($this->paymentStatus(), self::HOLDS_PAYMENT, true);
	}

	/**
	 * Whether the order is paid and nobody disputes it. Downloads, and the
	 * word that a payment was received, are given on such an order only: a
	 * dispute stops them until it is settled, while the buyer keeps the
	 * group they bought ({@see holdsPayment()}) so a dispute the store wins
	 * never locked them out.
	 */
	public function paidUndisputed(): bool
	{
		return in_array($this->paymentStatus(), self::PAID_UNDISPUTED, true);
	}

	/**
	 * The order as its buyer may see it, for a page or a template: without
	 * the secret that signs its links, the provider's client secret, staff
	 * notes, or the engine's own bookkeeping.
	 *
	 * @return array<string,mixed>
	 */
	public function forBuyer(): array
	{
		return array_diff_key($this->data, array_flip(['accessToken', 'providerClientSecret', 'flags', 'metadata', 'notes', 'tags', 'downloadsDelivered']));
	}

	/** The order as a payment provider may see it: no secret, and nothing it could change. */
	public function view(): OrderView
	{
		return new OrderView(
			id: $this->id(),
			number: $this->number(),
			email: $this->email(),
			grandTotal: $this->grandTotalMoney(),
			paymentStatus: $this->paymentStatus(),
			provider: $this->provider(),
			providerSessionRef: $this->providerSessionRef(),
			providerPaymentRef: $this->providerPaymentRef(),
		);
	}

	private function text(string $key): string
	{
		$value = $this->data[$key] ?? '';

		return is_scalar($value) ? (string)$value : '';
	}

	private function whole(string $key): int
	{
		$value = $this->data[$key] ?? 0;

		return is_numeric($value) ? (int)$value : 0;
	}

	/** @return array<array-key,mixed> */
	private function map(string $key): array
	{
		$value = $this->data[$key] ?? [];

		return is_array($value) ? $value : [];
	}
}
