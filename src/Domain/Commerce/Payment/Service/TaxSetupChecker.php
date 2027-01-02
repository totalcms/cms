<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Payment\Service;

use TotalCMS\Domain\Commerce\Contract\PaymentProvider;
use TotalCMS\Domain\Commerce\Contract\TaxCalculator;
use TotalCMS\Domain\Commerce\Contract\TaxSetupCheck;
use TotalCMS\Domain\Commerce\Payment\Data\TaxSetupLine;
use TotalCMS\Domain\Commerce\Payment\Data\TaxSetupReport;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;

/**
 * Asks the payment providers that work out tax themselves whether they are
 * ready to, and adds what the store's own settings have to say about it.
 *
 * Check Tax Setup in Settings → Commerce and `tcms stripe:tax` both read
 * from here, so they say the same thing.
 */
final readonly class TaxSetupChecker
{
	public function __construct(
		private PaymentProviderRegistry $providers,
		private CommerceSettings $settings,
	) {
	}

	/** Whether any provider on the site can be asked. */
	public function available(): bool
	{
		return $this->checkable() !== [];
	}

	/**
	 * One report for each provider that can be asked.
	 *
	 * @return list<TaxSetupReport>
	 */
	public function run(): array
	{
		return array_map($this->report(...), $this->checkable());
	}

	public function report(PaymentProvider&TaxSetupCheck $provider): TaxSetupReport
	{
		$lines = $provider->taxSetup();
		$ready = array_all($lines, static fn (TaxSetupLine $line): bool => $line->ok);
		$label = $provider->label();

		// The account can be ready and the store still never ask it.
		if ($this->settings->taxMode() === TaxCalculator::NONE) {
			$lines[] = new TaxSetupLine(false, "Settings → Commerce → Tax is set to \"No tax\", so {$label} is not asked for tax on any order.");
		} elseif ($this->settings->taxBy() !== TaxCalculator::BY_PROVIDER) {
			$lines[] = new TaxSetupLine(false, "Settings → Commerce → Tax Worked Out By is not \"The payment provider, when it can\", so {$label} is not asked for tax on any order.");
		} elseif ($ready) {
			$lines[] = new TaxSetupLine(true, 'Settings → Commerce leaves the tax to the payment provider');
		}

		return new TaxSetupReport($label, $ready, $lines);
	}

	/**
	 * @return list<PaymentProvider&TaxSetupCheck>
	 */
	private function checkable(): array
	{
		$found = [];
		foreach ($this->providers->all() as $provider) {
			if ($provider instanceof TaxSetupCheck) {
				$found[] = $provider;
			}
		}

		return $found;
	}
}
