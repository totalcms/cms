<?php

declare(strict_types=1);

namespace TotalCMS\Action\Commerce\Admin;

use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Service\OrderAdmin;
use TotalCMS\Domain\Commerce\Order\Service\OrderLabels;
use TotalCMS\Domain\Commerce\Order\Service\OrderQuery;
use TotalCMS\Domain\Commerce\Order\Service\OrderStateMachine;
use TotalCMS\Domain\Commerce\Payment\Repository\TransactionLedger;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentProviderRegistry;
use TotalCMS\Domain\Commerce\Payment\Service\RefundService;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Commerce\Store\Service\MoneyFilter;
use TotalCMS\Domain\Money\Money;
use TotalCMS\Support\Config;

/**
 * What an order's page in the admin shows, worked out in one place: the
 * page itself and every action that redraws it are given the same thing.
 *
 * The page is handed the order's fields one by one. The buyer's link to
 * the order and the provider's client secret are not among them.
 */
final readonly class OrderPageView
{
	public function __construct(
		private OrderQuery $query,
		private OrderLabels $labels,
		private OrderStateMachine $machine,
		private TransactionLedger $ledger,
		private CommerceSettings $settings,
		private ActorContext $actors,
		private PaymentProviderRegistry $providers,
		private RefundService $refunds,
		private MoneyFilter $money,
		private Config $config,
	) {
	}

	/** @return array<string,mixed> */
	public function of(OrderData $order): array
	{
		$holds  = $order->holdsPayment();
		$reason = $this->query->attentionReason($order);

		$lines = [];
		$toDo  = 0;
		$ships = false;
		foreach ($order->lines() as $line) {
			$needsWork = $this->machine->lineNeedsWork($line);
			$status    = is_string($line['fulfillmentStatus'] ?? null) ? $line['fulfillmentStatus'] : '';
			$open      = $needsWork && $status !== OrderStateMachine::FULFILLED;
			$toDo += $open ? 1 : 0;
			// A parcel has tracking; a license or a file handed over does not.
			$ships   = $ships || ($open && filter_var($line['requiresShipping'] ?? false, FILTER_VALIDATE_BOOLEAN));
			$lines[] = $line + [
				'needsWork' => $needsWork,
				'open'      => $open,
				'badge'     => $needsWork ? $this->labels->fulfillment($status, $holds) : $this->labels->fulfillment('not_required'),
			];
		}

		$left    = $this->refunds->refundable($order);
		$pending = $this->refunds->pending($order);
		$held    = $order->paymentStatus() === 'review' ? $order->heldMoney() : null;

		return [
			'order'       => $order,
			'lines'       => $lines,
			'ships'       => $ships,
			'sameAddress' => $this->sameAddress($order),
			'ledger'      => $this->history($order),
			'payment'     => $this->labels->payment($order->paymentStatus()),
			'fulfillment' => $this->labels->fulfillment($order->fulfillmentStatus(), $holds),
			'attention'   => ['label' => $this->labels->attention($reason), 'help' => $this->labels->attentionHelp($reason)],
			'handled'     => $reason === '' ? $this->handled($order) : null,
			'prefix'      => $this->settings->orderNumberPrefix(),
			// The provider's own name; its id when the provider is no longer installed.
			'providerLabel' => $this->providers->get($order->provider())?->label() ?? $order->provider(),
			'noteMax'       => OrderAdmin::NOTE_MAX,
			'downloadMax'   => $this->settings->downloadMaxCount(),
			'refund'        => [
				// As a person writes it ("29.98"), for the form's amount box.
				'left'          => Money::of($left, $order->currency())->toDecimal(),
				'leftFormatted' => ($this->money)($left, $order->currency()),
				// The smallest amount the currency has: 0.01, or 1 where it has no cents.
				'step'          => Money::of(1, $order->currency())->toDecimal(),
				// Asked for and not yet confirmed by the provider: while there
				// is some, the page asks again by itself.
				'pending'          => $pending,
				'pendingFormatted' => ($this->money)($pending, $order->currency()),
			],
			'can'         => $this->allowed($order, $toDo, $left),
			// What the provider says it was paid, for an order held for review.
			'held'        => $held instanceof Money ? ($this->money)($held->amount(), $held->currency()) : '',
		];
	}

	/**
	 * The order's money history, each line with what to call it.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function history(OrderData $order): array
	{
		$ledger = [];
		foreach ($this->ledger->forOrder($order->id()) as $row) {
			$type   = is_string($row['type'] ?? null) ? $row['type'] : '';
			$status = is_string($row['status'] ?? null) ? $row['status'] : '';
			// A refund staff asked for is its own line, beside the one the
			// provider's webhook writes when the money has gone back. It
			// stays as written, so it says what happened to the request.
			$asked    = $type === 'refund' && !str_starts_with((string)($row['actor'] ?? ''), 'webhook:');
			$summary  = is_array($row['summary'] ?? null) ? $row['summary'] : [];
			$ledger[] = [
				'label'      => $asked ? 'Refund requested' : $this->labels->ledger($type),
				'statusText' => $asked ? ($status === 'failed' ? 'refused by the provider' : 'taken by the provider') : str_replace('_', ' ', $status),
				// Why staff asked for the refund, as they typed it.
				'reason'     => $asked && is_string($summary['reason'] ?? null) ? $summary['reason'] : '',
			] + $row;
		}

		return $ledger;
	}

	/**
	 * What this user may do to the order now. What undoes or repeats a sale,
	 * or settles money that did not match, is for a super admin; the routes
	 * hold the same line.
	 *
	 * @param int $toDo how many lines are still to send
	 * @param int $left how much can still be refunded
	 *
	 * @return array<string,bool>
	 */
	private function allowed(OrderData $order, int $toDo, int $left): array
	{
		$holds = $order->holdsPayment();
		// On a site with authentication switched off there are no users: the
		// routes let whoever opens the admin do everything (BaseAccessMiddleware),
		// so the page offers everything.
		$super = !$this->config->authEnabled() || $this->actors->current()->isTrusted();

		return [
			'refund'    => $super && $left > 0 && $this->refunds->available($order),
			'fulfill'   => $holds && $toDo > 0,
			'receipt'   => $holds && $this->settings->receiptMailer() !== '',
			'refulfill' => $holds && $super,
			'cancel'    => $super && in_array($order->paymentStatus(), ['pending', 'failed'], true),
			'accept'    => $super && $order->paymentStatus() === 'review',
			'dismiss'   => $this->query->attentionReason($order) !== '',
		];
	}

	/**
	 * What the order had needed someone for, and who marked it as handled.
	 * Null for an order nobody has marked.
	 *
	 * @return array{label: string, by: string, at: string}|null
	 */
	private function handled(OrderData $order): ?array
	{
		$mark = $order->attentionDismissed();

		return $mark === [] ? null : ['label' => $this->labels->attention($mark['reason']), 'by' => $mark['by'], 'at' => $mark['at']];
	}

	/** Whether the bill goes where the parcel does: every part the page prints is the same in both. */
	private function sameAddress(OrderData $order): bool
	{
		$printed = static fn (array $address): array => array_map(
			static fn (string $part): string => is_scalar($address[$part] ?? null) ? mb_strtolower(trim((string)$address[$part])) : '',
			['name', 'company', 'line1', 'line2', 'city', 'region', 'postalCode', 'country', 'phone'],
		);
		$ship = $printed($order->shippingAddress());

		return array_filter($ship) !== [] && $ship === $printed($order->billingAddress());
	}
}
