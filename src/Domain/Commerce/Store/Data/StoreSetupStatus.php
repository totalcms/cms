<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Store\Data;

/**
 * Where a site stands with its store: whether it may have one, and what of
 * it is still to be made. Settings → Commerce shows it.
 */
final readonly class StoreSetupStatus
{
	/**
	 * @param list<string> $missing the collections, by id, and emails, as `mailer/{id}`, that an install would make; empty when the gate is closed
	 */
	public function __construct(
		public CommerceGateStatus $gate,
		public array $missing = [],
	) {
	}

	/** The site may have a store and all of it is there. */
	public function installed(): bool
	{
		return $this->gate === CommerceGateStatus::Allowed && $this->missing === [];
	}
}
