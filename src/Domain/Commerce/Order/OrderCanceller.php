<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Order;

use TotalCMS\Domain\Commerce\Exception\CommerceException;
use TotalCMS\Domain\Commerce\Subscription\SubscriptionData;
use TotalCMS\Domain\Commerce\Subscription\SubscriptionRepository;
use TotalCMS\Domain\Commerce\Subscription\SubscriptionStateMachine;

/**
 * Gives up on an order nobody paid for: the order is cancelled, and the
 * subscription it was to start, if it was to start one, never begins.
 *
 * The one place for it. The checkout does this to an order its buyer left
 * behind and to one the payment provider would not take; staff do it from
 * the admin. All three must leave the same thing behind.
 */
final readonly class OrderCanceller
{
	public function __construct(
		private OrderRepository $orders,
		private OrderStateMachine $machine,
		private SubscriptionRepository $subscriptions,
		private SubscriptionStateMachine $subscriptionMachine,
	) {
	}

	/**
	 * Cancel an order that is still waiting to be paid. A paid order is not
	 * cancelled, it is refunded.
	 *
	 * @throws CommerceException no such order
	 *
	 * @return OrderData|null the order as cancelled, or null when it was not waiting to be paid and nothing changed
	 */
	public function cancel(string $orderId): ?OrderData
	{
		$cancelled = false;
		$order     = $this->orders->withLock($orderId, function (OrderData $order) use (&$cancelled): OrderData {
			$transition = $this->machine->applyAdmin($order, AdminEvent::Cancel);
			$cancelled  = $transition->applied;

			// A cancelled order's checkout at the provider is of no more use to anyone.
			return $cancelled
				? $order->withStatuses($transition->paymentStatus, $transition->fulfillmentStatus, $transition->status)->with(['providerClientSecret' => ''])
				: $order;
		});
		if (!$cancelled) {
			return null;
		}

		$this->giveUpSubscription($order->subscriptionId());

		return $order;
	}

	/**
	 * The subscription the order was to start will never start. Only one
	 * still waiting is closed, by the subscription's own rule; nobody is
	 * told, because nothing ever began.
	 */
	private function giveUpSubscription(string $subscriptionId): void
	{
		if ($subscriptionId === '' || !$this->subscriptions->exists($subscriptionId)) {
			return;
		}

		$this->subscriptions->withLock($subscriptionId, function (SubscriptionData $subscription): SubscriptionData {
			$transition = $this->subscriptionMachine->originCanceled($subscription);

			return $transition->applied ? $subscription->with($transition->fields()) : $subscription;
		});
	}
}
