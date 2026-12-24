<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Service;

use TotalCMS\Domain\License\Data\Entitlement;
use TotalCMS\Domain\License\Data\LicenseTokenClaims;

/**
 * The entitlements the site's license carries.
 *
 * It makes no network call of its own. It reads the same cached validation
 * the license middleware uses; with a cold cache it makes the one
 * `validateLicense()` call the middleware would have made later in the
 * request. A license that cannot be validated carries nothing.
 */
final readonly class LicenseEntitlementSource implements EntitlementSource
{
	public function __construct(private LicenseValidator $license)
	{
	}

	#[\Override]
	public function has(string $productId): bool
	{
		return $this->find($productId) instanceof Entitlement;
	}

	/**
	 * Whether the list of entitlements can be taken as complete: it came in a
	 * license answer whose signature was checked. Without that, a product
	 * missing from the list proves nothing. An offline license file, the old
	 * license server and a license that cannot be validated all answer no.
	 */
	public function verified(): bool
	{
		try {
			return $this->license->verifiedClaims() instanceof LicenseTokenClaims;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Ask the license server again, for the moment just after a purchase,
	 * when the stored answer is up to a day old. A failure keeps what was
	 * known.
	 */
	public function refresh(): void
	{
		try {
			$this->license->validateLicense(forceRefresh: true);
		} catch (\Throwable) {
			// Nothing new was learned.
		}
	}

	public function find(string $productId): ?Entitlement
	{
		try {
			foreach ($this->license->validateLicense()->entitlements as $entitlement) {
				if ($entitlement->product === $productId) {
					return $entitlement;
				}
			}
		} catch (\Throwable) {
			// No license to read: nothing is entitled.
		}

		return null;
	}
}
