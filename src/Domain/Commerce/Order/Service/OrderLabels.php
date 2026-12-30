<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Order\Service;

use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Store\Service\CommerceText;

/**
 * The words the admin uses for an order's states, in the reader's language,
 * and how each is colored.
 *
 * One place, so the list, the order page and the dashboard say the same
 * thing about the same order. A value this does not know is shown as it is
 * stored: a state added later is never hidden.
 */
final readonly class OrderLabels
{
	/** Payment status → badge tone. The words are the catalog's, under `commerce.payment_status.`. */
	private const array PAYMENT = [
		'pending'            => 'muted',
		'paid'               => 'success',
		'failed'             => 'danger',
		'expired'            => 'muted',
		'review'             => 'warning',
		'partially_refunded' => 'accent',
		'refunded'           => 'accent',
		'disputed'           => 'danger',
	];

	/** Fulfillment status → badge tone. The words are under `commerce.fulfillment_status.`. */
	private const array FULFILLMENT = [
		'unfulfilled'  => 'warning',
		'partial'      => 'warning',
		'fulfilled'    => 'success',
		'not_required' => 'muted',
	];

	public function __construct(private CommerceText $text)
	{
	}

	/** @return array{label: string, tone: string} */
	public function payment(string $status): array
	{
		return $this->badge('payment_status', self::PAYMENT, $status);
	}

	/**
	 * How an order's fulfillment reads. Nothing is owed on an order the
	 * store does not hold the money for (never paid, or refunded in full),
	 * so its "unfulfilled" is not a warning. The order is asked, not the
	 * caller, so every page says the same.
	 *
	 * @return array{label: string, tone: string}
	 */
	public function fulfillment(OrderData $order): array
	{
		return $this->lineFulfillment($order, $order->fulfillmentStatus());
	}

	/**
	 * How one line's fulfillment reads, on the same rule as its order's.
	 *
	 * @param string $status the line's fulfillment status; `not_required` for a line with nothing to do
	 *
	 * @return array{label: string, tone: string}
	 */
	public function lineFulfillment(OrderData $order, string $status): array
	{
		$badge = $this->badge('fulfillment_status', self::FULFILLMENT, $status);

		return $order->holdsPayment() ? $badge : ['label' => $badge['label'], 'tone' => 'muted'];
	}

	/** A few words on why an order needs someone, or '' when it does not. */
	public function attention(string $reason): string
	{
		return $reason === '' ? '' : ($this->text->find('attention.' . $reason) ?? $this->words($reason));
	}

	/** What to do about it, as a sentence, or '' when there is nothing to do. */
	public function attentionHelp(string $reason): string
	{
		return $reason === '' ? '' : ($this->text->find('attention_help.' . $reason) ?? $this->text->say('attention_help.unknown', ['reason' => $this->words($reason)]));
	}

	public function ledger(string $type): string
	{
		return $this->text->find('ledger.' . $type) ?? ucfirst($this->words($type));
	}

	/**
	 * A ledger row for a refund the provider has only been asked for: what
	 * it is called, and what became of the request.
	 *
	 * @return array{label: string, statusText: string}
	 */
	public function refundRequest(string $status): array
	{
		return [
			'label'      => $this->text->say('ledger.refund_requested'),
			'statusText' => $this->text->say($status === 'failed' ? 'ledger.refused' : 'ledger.taken'),
		];
	}

	/** Where a ledger row stands ("succeeded", "pending"), in lowercase as it follows the row's label. */
	public function ledgerStatus(string $status): string
	{
		return $this->text->find('ledger_status.' . $status) ?? str_replace('_', ' ', $status);
	}

	/**
	 * Every payment and fulfillment status, for a filter's choices.
	 *
	 * @return array{payment: array<string,string>, fulfillment: array<string,string>}
	 */
	public function choices(): array
	{
		return [
			'payment'     => array_map(fn (string $status): string => $this->payment($status)['label'], array_combine(array_keys(self::PAYMENT), array_keys(self::PAYMENT))),
			'fulfillment' => array_map(fn (string $status): string => $this->badge('fulfillment_status', self::FULFILLMENT, $status)['label'], array_combine(array_keys(self::FULFILLMENT), array_keys(self::FULFILLMENT))),
		];
	}

	/**
	 * @param string               $group the catalog group the status's words are in
	 * @param array<string,string> $tones status → badge tone
	 *
	 * @return array{label: string, tone: string}
	 */
	private function badge(string $group, array $tones, string $status): array
	{
		return [
			'label' => $this->text->find($group . '.' . $status) ?? ucfirst($this->words($status)),
			'tone'  => $tones[$status] ?? 'muted',
		];
	}

	private function words(string $code): string
	{
		return str_replace('_', ' ', $code);
	}
}
