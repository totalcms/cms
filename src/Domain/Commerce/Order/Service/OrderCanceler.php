<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Order\Service;

use TotalCMS\Domain\Commerce\Exception\CommerceException;
use TotalCMS\Domain\Commerce\Order\Data\AdminEvent;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Subscription\Data\SubscriptionData;
use TotalCMS\Domain\Commerce\Subscription\Repository\SubscriptionRepository;
use TotalCMS\Domain\Commerce\Subscription\Service\SubscriptionStateMachine;

/**
 * Gives up on an order nobody paid for: the order is canceled, and the
 * subscription it was to start, if it was to start one, never begins.
 *
 * The one place for it. The checkout does this to an order its buyer left
 * behind and to one the payment provider would not take; staff do it from
 * the admin. All three must leave the same thing behind.
 */
final readonly class OrderCanceler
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
	 * canceled, it is refunded.
	 *
	 * @throws CommerceException no such order
	 *
	 * @return OrderData|null the order as canceled, or null when it was not waiting to be paid and nothing changed
	 */
	public function cancel(string $orderId): ?OrderData
	{
		$canceled = false;
		$order     = $this->orders->withLock($orderId, function (OrderData $order) use (&$canceled): OrderData {
			$transition = $this->machine->applyAdmin($order, AdminEvent::Cancel);
			$canceled  = $transition->applied;

			// A canceled order's checkout at the provider is of no more use to anyone.
			return $canceled
				? $order->withStatuses($transition->paymentStatus, $transition->fulfillmentStatus, $transition->status)->with(['providerClientSecret' => ''])
				: $order;
		});
		if (!$canceled) {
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
