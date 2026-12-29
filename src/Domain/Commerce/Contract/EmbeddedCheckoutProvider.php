<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Contract;

use TotalCMS\Domain\Commerce\Payment\Data\CheckoutSession;
use TotalCMS\Domain\Commerce\Payment\Data\EmbeddedCheckout;

/**
 * A provider whose checkout can be mounted in the store's own page.
 */
interface EmbeddedCheckoutProvider extends PaymentProvider
{
	/** What the pay page needs to mount the session created with uiMode 'embedded'. */
	public function embed(CheckoutSession $session): EmbeddedCheckout;
}
