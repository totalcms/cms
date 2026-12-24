<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Service;

use TotalCMS\Domain\Extension\Data\ExtensionManifest;
use TotalCMS\Domain\License\Data\Edition;
use TotalCMS\Domain\License\Data\PaidStatus;

/**
 * Is this site licensed for that extension?
 *
 * Two things, both from the extension's manifest: the edition it asks for
 * (`min_edition`), and the paid product it names (`entitlement`), when it
 * names one. An extension with no `entitlement` is licensed by its edition
 * alone, as before paid extensions existed.
 *
 * An extension asks this of itself with `$context->licensed()`, which works
 * inside `register()`.
 */
final class ExtensionLicense
{
	/** Where a product is bought: its id in the store follows. */
	public const string STORE_URL = 'https://totalcms.co/p/';

	/** @var array<string,ExtensionManifest>|null read once: discovery scans the disk */
	private ?array $manifests = null;

	/**
	 * @param \Closure(): array<string,ExtensionManifest> $discover every installed extension's manifest, by id
	 */
	public function __construct(
		private readonly \Closure $discover,
		private readonly EditionFeatureService $editions,
		private readonly Entitlements $entitlements,
	) {
	}

	/** @param string $extensionId `vendor/name`; false for an extension that is not installed */
	public function has(string $extensionId): bool
	{
		$this->manifests ??= ($this->discover)();

		$manifest = $this->manifests[$extensionId] ?? null;

		return $manifest instanceof ExtensionManifest && $this->allows($manifest);
	}

	/** The same answer for a manifest already in hand. */
	public function allows(ExtensionManifest $manifest): bool
	{
		if ($manifest->minEdition !== '' && $this->editions->getEdition()->level() < Edition::fromString($manifest->minEdition)->level()) {
			return false;
		}

		return $manifest->entitlement === '' || $this->entitlements->has($manifest->entitlement);
	}

	/**
	 * Whether the site owns the paid product the extension names. Unlike
	 * {@see self::allows()} it has four answers, and the edition is not part
	 * of it: this is what the "not licensed" notice and the refusal to update
	 * go by, and both act only on {@see PaidStatus::NotLicensed}.
	 *
	 * @param bool $fresh ask the license server again before answering "not licensed"
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") one caller in two wants the fresh answer
	 */
	public function paidStatus(ExtensionManifest $manifest, bool $fresh = false): PaidStatus
	{
		if ($manifest->entitlement === '') {
			return PaidStatus::Free;
		}
		if ($this->entitlements->has($manifest->entitlement)) {
			return PaidStatus::Licensed;
		}
		if (!$this->entitlements->lacks($manifest->entitlement)) {
			return PaidStatus::Unknown;
		}
		if (!$fresh) {
			return PaidStatus::NotLicensed;
		}

		// Bought a minute ago: the stored license answer is up to a day old.
		$this->entitlements->refresh();

		return $this->paidStatus($manifest);
	}

	/** Where the paid product the extension names is bought. */
	public function buyUrl(ExtensionManifest $manifest): string
	{
		return self::STORE_URL . $manifest->entitlement;
	}

	/**
	 * Why `$incoming` may not replace the installed `$existing`, or null when
	 * it may.
	 *
	 * A paid extension this site has not bought keeps working and is not
	 * updated: that, and a notice in the admin, is the whole of the
	 * enforcement. So a different version of it is refused, on a signed
	 * license answer that lacks the product and after asking the license
	 * server once more, for the customer who bought it a minute ago.
	 *
	 * Not refused: the same version again (a repair), a version that is no
	 * longer sold, and any site whose license cannot say either way. The
	 * first install is not an update and never comes here.
	 */
	public function updateRefusal(ExtensionManifest $incoming, ExtensionManifest $existing): ?string
	{
		if ($incoming->version === $existing->version) {
			return null;
		}
		if ($this->paidStatus($incoming, fresh: true) !== PaidStatus::NotLicensed) {
			return null;
		}

		return sprintf(
			'%s is not licensed for this site, so it cannot be updated here. Version %s keeps working. Buy a license at %s, then install this version again.',
			$incoming->name,
			$existing->version,
			$this->buyUrl($incoming),
		);
	}
}
