<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Payment\Data;

/**
 * What a check of one provider's tax setup found.
 */
final readonly class TaxSetupReport
{
	/**
	 * @param string             $provider the provider's label
	 * @param bool               $ready    the provider's account is ready to work out tax
	 * @param list<TaxSetupLine> $lines    what the provider found, then what the store's own settings add
	 */
	public function __construct(
		public string $provider,
		public bool $ready,
		public array $lines,
	) {
	}
}
