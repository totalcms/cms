<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Order\Service;

use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;

/**
 * Finding orders for the admin: a page of them, filtered and searched, and
 * how many need someone.
 *
 * Both are asked of the orders table, so neither reads every order, nor
 * what the index holds about every order: the admin menu shows how many need
 * someone on every page. Only the orders on the page shown are opened, and
 * the few that might have a download nobody delivered.
 */
final readonly class OrderQuery
{
	/** How long a paid order's download may go undelivered before the store is told, in seconds. */
	public const int STALE_AFTER = 900;

	/** The reason given for an order whose download nobody delivered. It is worked out, never stored. */
	public const string INCOMPLETE = 'fulfillment_incomplete';

	/**
	 * How many of the newest orders that might have a stuck download are
	 * opened to find out. A store with more undelivered downloads than this
	 * has a problem the count already shows.
	 */
	private const int STALE_CHECKED = 100;

	public function __construct(
		private OrderRepository $orders,
		private CommerceSettings $settings,
	) {
	}

	/**
	 * One page of orders, newest first.
	 *
	 * @param array<mixed> $filters `paymentStatus`, `fulfillmentStatus`, `needsAttention` (true for only
	 *                              those), `from` and `to` (Y-m-d, the day the order was placed), `q` (part
	 *                              of an order number or of an email). Anything else is ignored.
	 *
	 * @return array{orders: list<OrderData>, total: int}
	 */
	public function search(array $filters, int $page, int $perPage = 50): array
	{
		$holding = [];
		foreach (['paymentStatus', 'fulfillmentStatus'] as $field) {
			$value = $this->text($filters, $field);
			if ($value !== '') {
				$holding[$field] = $value;
			}
		}

		$from    = $this->day($filters, 'from');
		$to      = $this->day($filters, 'to');
		$perPage = max(1, $perPage);
		$page    = $this->orders->search(
			$holding,
			$from === '' ? null : self::startOf($from),
			$to === '' ? null : self::startOf($to . ' +1 day'),
			$this->needle($this->text($filters, 'q')),
			filter_var($filters['needsAttention'] ?? false, FILTER_VALIDATE_BOOLEAN) ? $this->staleIds() : null,
			$perPage,
			(max(1, $page) - 1) * $perPage,
		);

		$found = [];
		foreach ($page['ids'] as $id) {
			$order = $this->orders->find($id);
			if ($order instanceof OrderData) {
				$found[] = $order;
			}
		}

		return ['orders' => $found, 'total' => $page['total']];
	}

	/**
	 * How many orders need someone: those marked with a reason (a payment
	 * that did not match, an oversold item, a failed refund, a dispute), and
	 * paid orders with a download nobody delivered in {@see STALE_AFTER}.
	 */
	public function attentionCount(): int
	{
		return $this->orders->countFlagged() + count($this->staleIds());
	}

	/** Why an order needs someone, or '' when it does not. */
	public function attentionReason(OrderData $order): string
	{
		if ($order->needsAttention() !== '') {
			return $order->needsAttention();
		}

		return $this->isStale($order) ? self::INCOMPLETE : '';
	}

	/**
	 * The ids of paid orders with a download that has gone undelivered too
	 * long, and that nobody has been told of yet. The orders table says
	 * which orders are paid, old enough and may have a download waiting;
	 * only those are opened, to look at their lines. An order that is only
	 * waiting to be shipped is not one, and the table knows it: that takes a
	 * person, and days.
	 *
	 * @return list<string>
	 */
	private function staleIds(): array
	{
		$stale = [];
		foreach ($this->orders->paidUndelivered(time() - self::STALE_AFTER, self::STALE_CHECKED) as $row) {
			$order = is_string($row['id'] ?? null) ? $this->orders->find($row['id']) : null;
			if ($order instanceof OrderData && !$this->handled($order) && !$order->downloadsDelivered()) {
				$stale[] = $order->id();
			}
		}

		return $stale;
	}

	private function isStale(OrderData $order): bool
	{
		$paidAt = $order->paidAt() !== '' ? strtotime($order->paidAt()) : false;

		return $order->paymentStatus() === OrderStateMachine::PAID
			&& $paidAt !== false && $paidAt <= time() - self::STALE_AFTER
			&& !$this->handled($order)
			&& !$order->downloadsDelivered();
	}

	/** Whether staff have said the undelivered download is dealt with. Marked on the order, since nothing else records it. */
	private function handled(OrderData $order): bool
	{
		return ($order->attentionDismissed()['reason'] ?? '') === self::INCOMPLETE;
	}

	/** What to look for: lower case, without the store's order number prefix. */
	private function needle(string $q): string
	{
		$q      = mb_strtolower(trim($q));
		$prefix = mb_strtolower($this->settings->orderNumberPrefix());
		if ($prefix !== '' && str_starts_with($q, $prefix) && ctype_digit(substr($q, strlen($prefix)))) {
			return substr($q, strlen($prefix));
		}

		return $q;
	}

	/** @param array<mixed> $filters */
	private function text(array $filters, string $key): string
	{
		$value = $filters[$key] ?? '';

		return is_string($value) ? trim($value) : '';
	}

	/**
	 * A filter's day as Y-m-d, or '' when it is not one.
	 *
	 * @param array<mixed> $filters
	 */
	private function day(array $filters, string $key): string
	{
		$value = $this->text($filters, $key);
		$date  = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

		return $date instanceof \DateTimeImmutable && $date->format('Y-m-d') === $value ? $value : '';
	}

	/** The first moment of a day, in the server's time zone, as a Unix time. */
	private static function startOf(string $day): int
	{
		return (int)strtotime($day . ' 00:00:00');
	}
}
