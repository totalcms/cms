<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Checkout\Data;

use TotalCMS\Domain\Commerce\Contract\PaymentProvider;

/**
 * What checking an order out asks of its buyer: how it can be paid for, and
 * whether they have to say where they are.
 *
 * The one answer. The checkout enforces it and the checkout form shows it,
 * so a buyer is never asked for something the checkout does not need, or
 * offered a way to pay it will refuse.
 */
final readonly class CheckoutRequirements
{
	/**
	 * @param bool                  $free             the order costs nothing now and bills nothing later: it needs no way to pay and has no tax to place
	 * @param bool                  $ships            something in it has to be sent, so it needs an address
	 * @param bool                  $taxed            the store charges tax
	 * @param list<PaymentProvider> $providers        the ways to pay that can take it, in the store's order
	 * @param list<string>          $taxedByProviders the ids of those that work the tax out themselves, and ask the buyer where they are on their own page
	 */
	public function __construct(
		public bool $free,
		public bool $ships,
		public bool $taxed,
		public array $providers,
		private array $taxedByProviders = [],
	) {
	}

	/** The way to pay with this id, or null when it cannot take the order. */
	public function provider(string $id): ?PaymentProvider
	{
		return array_find($this->providers, static fn (PaymentProvider $provider): bool => $provider->id() === $id);
	}

	/** Whether this way to pay works the tax out itself. */
	public function leavesTaxTo(PaymentProvider $provider): bool
	{
		return in_array($provider->id(), $this->taxedByProviders, true);
	}

	/** Whether the order can be checked out at all: it is free, or there is a way to pay for it. */
	public function payable(): bool
	{
		return $this->free || $this->providers !== [];
	}

	/**
	 * Whether the store works out the tax on the order when it is paid this
	 * way, from its own rates, which go by where the buyer is. Never for an
	 * order that costs nothing, and not when the provider works it out.
	 */
	public function storeTaxes(?PaymentProvider $provider): bool
	{
		return $this->taxed && !$this->free && !($provider instanceof PaymentProvider && $this->leavesTaxTo($provider));
	}

	/**
	 * Whether a form that does not know yet how the buyer will pay has to
	 * ask where they are, for tax. An order that ships says so with its
	 * address. Any other is asked when the store would work out its tax for
	 * at least one way to pay.
	 */
	public function asksTaxCountry(): bool
	{
		if ($this->ships || !$this->taxed || $this->free) {
			return false;
		}

		return array_any($this->providers, fn (PaymentProvider $provider): bool => !$this->leavesTaxTo($provider));
	}
}
