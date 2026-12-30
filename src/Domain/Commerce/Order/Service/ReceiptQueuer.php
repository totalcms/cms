<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Order\Service;

use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\JobQueue\Service\JobQueuer;
use TotalCMS\Domain\Mailer\Service\MailerFetcher;

/**
 * Queues the emails a payment sends the buyer: the receipt for a paid
 * order, and the notice of a refund. Each is sent by the job queue, which
 * sends one mailer to one object once, so a retried webhook cannot send a
 * second receipt.
 *
 * Not final and not readonly, so a test can put one in its place that fails.
 */
class ReceiptQueuer
{
	public function __construct(
		private readonly JobQueuer $jobs,
		private readonly CommerceSettings $settings,
		private readonly MailerFetcher $mailers,
	) {
	}

	public function queue(OrderData $order): void
	{
		$mailer = $this->settings->receiptMailer();
		if ($mailer === '') {
			return;
		}

		$this->jobs->queueEmail(['mailerId' => $mailer, 'collection' => $this->settings->collection('orders'), 'objectId' => $order->id(), 'locale' => $order->locale()]);
	}

	/**
	 * Send the receipt again, because staff asked. Naming the recipient is
	 * what tells the job queue this one is wanted although the order has
	 * had its receipt: it goes to the order's own email, every time.
	 *
	 * @return bool false when the store has no receipt mailer to send with
	 */
	public function resend(OrderData $order): bool
	{
		$mailer = $this->settings->receiptMailer();
		if ($mailer === '' || $order->email() === '') {
			return false;
		}

		$this->jobs->queueEmail(['mailerId' => $mailer, 'collection' => $this->settings->collection('orders'), 'objectId' => $order->id(), 'overrideTo' => $order->email(), 'locale' => $order->locale()]);

		return true;
	}

	/**
	 * Tell the buyer their money is on its way back, with the store's
	 * refund mailer. Called once for each refund the provider confirms, so
	 * an order refunded in two parts mails twice: naming the recipient is
	 * what lets the second one through, as in resend().
	 *
	 * @return bool false when nothing was queued: the order has no email, or
	 *              the store has no such mailer (one installed before this
	 *              mail existed has none until `tcms commerce:install` runs)
	 */
	public function refunded(OrderData $order): bool
	{
		$mailer = $this->settings->refundMailer();
		if ($order->email() === '' || !$this->mailers->exists($mailer)) {
			return false;
		}

		$this->jobs->queueEmail(['mailerId' => $mailer, 'collection' => $this->settings->collection('orders'), 'objectId' => $order->id(), 'overrideTo' => $order->email(), 'locale' => $order->locale()]);

		return true;
	}
}
