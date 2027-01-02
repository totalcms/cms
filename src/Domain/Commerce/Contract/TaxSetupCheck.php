<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Contract;

use TotalCMS\Domain\Commerce\Payment\Data\TaxSetupLine;

/**
 * A payment provider that works out tax itself, and can say whether its
 * account is ready to.
 *
 * Tax worked out by a provider depends on things set up at the provider,
 * not on the site. When they are missing a buyer can still pay, without
 * tax, and nothing on the site says so. A provider that implements this is
 * asked by Check Tax Setup in Settings → Commerce. It reads; it must change
 * nothing.
 */
interface TaxSetupCheck
{
	/**
	 * What was found, one line for each thing checked, in words an owner
	 * knows. The provider is ready when every line is `ok`. A provider that
	 * could not be asked says so in one line that is not.
	 *
	 * @return list<TaxSetupLine>
	 */
	public function taxSetup(): array;
}
