<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Data;

/**
 * One paid product licensed to this domain, as the License screen lists it.
 *
 * Until the store browser ships, a row comes from the license answer alone:
 * the product id and the last day its updates are included. The name is the
 * id, `action` is `none`, and the fields about an installed copy are empty.
 */
final readonly class LicensedProductRow
{
	/**
	 * @param string      $product          the product's id in the store, `vendor/name`
	 * @param string      $name             its name in the catalog when known, else the id
	 * @param string      $type             `extension`, `jumpstart` or `schema`; `unknown` without a catalog
	 * @param string      $scope            what the purchase covers; `license` is this one license
	 * @param string|null $updatesUntil     the last day updates are included, `Y-m-d`; null is no limit
	 * @param string|null $installedVersion the version on this site, when it is installed
	 * @param string      $action           `install`, `update`, `current`, `renew`, `skip` or `none`
	 * @param string|null $targetVersion    the version an update goes to
	 * @param string|null $message          why there is no action, when there is a reason to give
	 * @param string|null $url              the product's page on the store, with this domain
	 */
	public function __construct(
		public string $product,
		public string $name,
		public string $type = 'unknown',
		public string $scope = 'license',
		public ?string $updatesUntil = null,
		public ?string $installedVersion = null,
		public string $action = 'none',
		public ?string $targetVersion = null,
		public ?string $message = null,
		public ?string $url = null,
	) {
	}
}
