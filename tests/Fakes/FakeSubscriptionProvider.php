<?php

declare(strict_types=1);

namespace Tests\Fakes;

use TotalCMS\Domain\Commerce\Contract\EmbeddedCheckoutProvider;
use TotalCMS\Domain\Commerce\Contract\SubscriptionProvider;
use TotalCMS\Domain\Commerce\Payment\Data\CheckoutRequest;
use TotalCMS\Domain\Commerce\Payment\Data\CheckoutSession;
use TotalCMS\Domain\Commerce\Payment\Data\EmbeddedCheckout;
use TotalCMS\Domain\Commerce\Payment\Data\ProviderCapabilities;
use TotalCMS\Domain\Commerce\Payment\Data\SubscriptionEvent;
use TotalCMS\Domain\Commerce\Payment\Exception\ProviderException;

/**
 * A fake provider that can do everything Stripe can: bill a subscription and
 * mount its checkout in the store's own page.
 */
class FakeSubscriptionProvider extends FakePaymentProvider implements SubscriptionProvider, EmbeddedCheckoutProvider
{
	/** @var list<array{ref: string, atPeriodEnd: bool}> */
	public array $cancellations = [];

	/** @var array<string,SubscriptionEvent> where each subscription stands, by the provider's name for it */
	public array $subscriptions = [];

	/** The color this provider draws its form on, as a store chose it; '' for none. */
	public string $background = '';

	public bool $listsOrder = false;

	private bool $failNextCancel = false;

	public function __construct(bool $signatureValid = true, private readonly bool $embedded = true, string $id = 'fake-sub')
	{
		parent::__construct($signatureValid, $id);
	}

	public function capabilities(): ProviderCapabilities
	{
		return new ProviderCapabilities(embedded: $this->embedded, subscriptions: true, billingPortal: true, tax: $this->tax, recurringCustomAmounts: true);
	}

	public function createCheckout(CheckoutRequest $request): CheckoutSession
	{
		$session = parent::createCheckout($request);
		if ($request->uiMode !== 'embedded') {
			return $session;
		}

		return new CheckoutSession('cs_fake_' . $request->orderId, '', 'secret_' . $request->orderId);
	}

	public function embed(CheckoutSession $session): EmbeddedCheckout
	{
		return new EmbeddedCheckout('/fake/embed.js', ['clientSecret' => (string)$session->clientSecret], $this->background, $this->listsOrder);
	}

	public function background(): string
	{
		return $this->background;
	}

	public function cancelSubscription(string $providerSubscriptionRef, bool $atPeriodEnd): void
	{
		if ($this->failNextCancel) {
			$this->failNextCancel = false;

			throw new ProviderException('The fake provider was told to fail.', 'fake_failure');
		}
		$this->cancellations[] = ['ref' => $providerSubscriptionRef, 'atPeriodEnd' => $atPeriodEnd];
	}

	public function fetchSubscription(string $providerSubscriptionRef): ?SubscriptionEvent
	{
		return $this->subscriptions[$providerSubscriptionRef] ?? null;
	}

	public function billingPortalUrl(string $providerCustomerRef, string $returnUrl): string
	{
		return 'https://pay.example/portal/' . $providerCustomerRef;
	}

	public function failNextCancel(): void
	{
		$this->failNextCancel = true;
	}
}
