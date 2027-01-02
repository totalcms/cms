<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Payment\Data;

/**
 * One thing a tax setup check looked at: whether it is as it should be, and
 * what to tell the owner.
 */
final readonly class TaxSetupLine
{
	public function __construct(
		public bool $ok,
		public string $text,
	) {
	}
}
