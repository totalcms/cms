<?php

declare(strict_types=1);

namespace TotalCMS\Action\Commerce\Admin;

use TotalCMS\Domain\Commerce\Contract\SubscriptionProvider;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Order\Service\OrderLabels;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentProviderRegistry;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Commerce\Store\Service\CommerceText;
use TotalCMS\Domain\Commerce\Subscription\Data\SubscriptionData;
use TotalCMS\Domain\Commerce\Subscription\Service\SubscriptionQuery;

/**
 * What the admin shows of a subscription: how its status reads, why it
 * needs someone, the payments made for it, and what can be done to it.
 */
final readonly class SubscriptionPageView
{
	/** Status → badge tone. The words are the catalog's, under `commerce.subscription_status.`. */
	private const array STATUS = [
		SubscriptionData::PENDING  => 'muted',
		SubscriptionData::TRIALING => 'accent',
		SubscriptionData::ACTIVE   => 'success',
		SubscriptionData::PAST_DUE => 'warning',
		SubscriptionData::PAUSED   => 'muted',
		SubscriptionData::CANCELED => 'muted',
	];

	/** How many of a subscription's payments its page lists. */
	private const int PAYMENTS_SHOWN = 50;

	public function __construct(
		private OrderRepository $orders,
		private OrderLabels $labels,
		private SubscriptionQuery $query,
		private PaymentProviderRegistry $providers,
		private CommerceSettings $settings,
		private CommerceText $text,
	) {
	}

	/** @return array{label: string, tone: string} */
	public function status(SubscriptionData $subscription): array
	{
		// It still runs, and the subscriber keeps what it gives: but it will not be billed again.
		if ($subscription->isLive() && $subscription->cancelAtPeriodEnd()) {
			return ['label' => $this->text->say('subscription_status.ends_with_period'), 'tone' => 'warning'];
		}

		return ['label' => $this->statusLabel($subscription->status()), 'tone' => self::STATUS[$subscription->status()] ?? 'muted'];
	}

	/** A few words on why it needs someone, or ''. */
	public function attention(SubscriptionData $subscription): string
	{
		$reason = $subscription->needsAttention();

		return $reason === '' ? '' : $this->reason($reason);
	}

	/**
	 * Every status, for a filter's choices.
	 *
	 * @return array<string,string>
	 */
	public function choices(): array
	{
		return array_map($this->statusLabel(...), array_combine(array_keys(self::STATUS), array_keys(self::STATUS)));
	}

	/** The plan in a few words: what its lines are called. */
	public function plan(SubscriptionData $subscription): string
	{
		return implode(', ', array_filter(array_map(static fn (array $line): string => is_string($line['title'] ?? null) ? $line['title'] : '', $subscription->lines())));
	}

	/**
	 * Everything the subscription's page shows.
	 *
	 * @return array<string,mixed>
	 */
	public function of(SubscriptionData $subscription): array
	{
		$reason   = $subscription->needsAttention();
		$provider = $this->providers->get($subscription->provider());
		$running  = $subscription->isLive() && $subscription->providerSubscriptionRef() !== '' && $this->providers->subscriptionProvider($subscription->provider()) instanceof SubscriptionProvider;

		return [
			'subscription'  => $subscription,
			'status'        => $this->status($subscription),
			'plan'          => $this->plan($subscription),
			'monthly'       => $this->query->monthlyValue($subscription),
			'groups'        => $subscription->grantedGroups(),
			'attention'     => $reason === '' ? ['label' => '', 'help' => ''] : [
				'label' => $this->attention($subscription),
				'help'  => $this->text->find('subscription_attention_help.' . $reason) ?? $this->text->say('subscription_attention_help.unknown', ['reason' => str_replace('_', ' ', $reason)]),
			],
			'handled'       => $reason === '' ? $this->handled($subscription) : null,
			'payments'      => $this->payments($subscription),
			'prefix'        => $this->settings->orderNumberPrefix(),
			'providerLabel' => $provider?->label() ?? $subscription->provider(),
			'can'           => [
				'dismiss' => $reason !== '',
				'cancel'  => $running,
				'sync'    => $subscription->providerSubscriptionRef() !== '' && $this->providers->subscriptionProvider($subscription->provider()) instanceof SubscriptionProvider,
			],
		];
	}

	private function statusLabel(string $status): string
	{
		return $this->text->find('subscription_status.' . $status) ?? ucfirst(str_replace('_', ' ', $status));
	}

	/** A few words for why a subscription needs someone. */
	private function reason(string $reason): string
	{
		return $this->text->find('subscription_attention.' . $reason) ?? ucfirst(str_replace('_', ' ', $reason));
	}

	/**
	 * What the subscription had needed someone for, and who marked it as
	 * handled. Null for one nobody has marked.
	 *
	 * @return array{label: string, by: string, at: string}|null
	 */
	private function handled(SubscriptionData $subscription): ?array
	{
		$mark = $subscription->attentionDismissed();

		return $mark === [] ? null : [
			'label' => $this->reason($mark['reason']),
			'by'    => $mark['by'],
			'at'    => $mark['at'],
		];
	}

	/**
	 * The orders paid, or held, for this subscription, newest first.
	 *
	 * @return list<array{order: OrderData, payment: array{label: string, tone: string}}>
	 */
	private function payments(SubscriptionData $subscription): array
	{
		$rows = array_values(array_filter($this->orders->index(), static fn (array $row): bool => ($row['subscriptionId'] ?? '') === $subscription->id()));
		usort($rows, static fn (array $a, array $b): int => (int)($b['number'] ?? 0) <=> (int)($a['number'] ?? 0));

		$payments = [];
		foreach (array_slice($rows, 0, self::PAYMENTS_SHOWN) as $row) {
			$order = $this->orders->find((string)$row['id']);
			if ($order instanceof OrderData) {
				$payments[] = ['order' => $order, 'payment' => $this->labels->payment($order->paymentStatus())];
			}
		}

		return $payments;
	}
}
