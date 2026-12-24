<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension\Service;

use TotalCMS\Domain\Extension\Data\ExtensionManifest;
use TotalCMS\Domain\Extension\Repository\ExtensionStateRepository;
use TotalCMS\Domain\License\Data\PaidStatus;
use TotalCMS\Domain\License\Service\ExtensionLicense;
use TotalCMS\Domain\Storage\AtomicJsonStore;
use TotalCMS\Domain\Storage\CorruptPolicy;

/**
 * The installed extensions that are sold and that this site has not bought,
 * for the notice in the admin.
 *
 * The notice is all there is. An unlicensed extension is never disabled,
 * slowed down or changed: it keeps working, and it cannot be updated
 * (ExtensionLicense::updateRefusal(), which the installer asks). Only an extension the
 * license is known not to cover is listed, see {@see PaidStatus}.
 *
 * Bundled extensions are left out. They are part of Total CMS and updated
 * with it, and a paid part of core says what it needs on its own screens.
 *
 * A super admin can put a notice away for {@see self::DISMISS_DAYS} days. That
 * is kept per site, not per person, in a file and not in the cache, so
 * clearing the cache does not bring every notice back.
 */
readonly class UnlicensedExtensions
{
	public const int DISMISS_DAYS = 30;

	private const string FILE = '.system/marketplace/nag-dismissals.json';

	public function __construct(
		private ExtensionDiscovery $discovery,
		private ExtensionStateRepository $states,
		private ExtensionLicense $license,
		private AtomicJsonStore $store,
	) {
	}

	/**
	 * Every extension known not to be licensed, by id.
	 *
	 * @return array<string,array{id:string, name:string, product:string, enabled:bool, dismissed:bool, buyUrl:string}>
	 */
	public function all(): array
	{
		$unlicensed = [];
		$dismissals = null;

		foreach ($this->discovery->discover() as $id => $manifest) {
			if (!$this->isUnlicensed($manifest)) {
				continue;
			}
			$dismissals ??= $this->dismissals();

			$unlicensed[$id] = [
				'id'        => $id,
				'name'      => $manifest->name,
				'product'   => $manifest->entitlement,
				'enabled'   => $this->states->getState($id)->enabled ?? false,
				'dismissed' => ($dismissals[$id] ?? 0) > time(),
				'buyUrl'    => $this->license->buyUrl($manifest),
			];
		}

		return $unlicensed;
	}

	/**
	 * The ones to say something about: enabled, and not put away.
	 *
	 * @return list<array{id:string, name:string, product:string, enabled:bool, dismissed:bool, buyUrl:string}>
	 */
	public function showing(): array
	{
		return array_values(array_filter($this->all(), static fn (array $extension): bool => $extension['enabled'] && !$extension['dismissed']));
	}

	/**
	 * Put the notice for one extension away for {@see self::DISMISS_DAYS} days.
	 * False when the extension has no notice to put away.
	 */
	public function dismiss(string $id): bool
	{
		$unlicensed = $this->all();
		if (!isset($unlicensed[$id])) {
			return false;
		}

		$until = gmdate('Y-m-d\TH:i:s\Z', time() + self::DISMISS_DAYS * 86400);

		// Entries for extensions that were bought or removed since go out with this write.
		return $this->store->mutate(
			self::FILE,
			static fn (array $data): array => [$id => $until] + array_intersect_key($data, $unlicensed),
			CorruptPolicy::TreatAsEmpty,
			lock: true,
		);
	}

	private function isUnlicensed(ExtensionManifest $manifest): bool
	{
		return $manifest->entitlement !== ''
			&& $manifest->origin() !== 'bundled'
			&& $this->license->paidStatus($manifest) === PaidStatus::NotLicensed;
	}

	/** @return array<string,int> the Unix time each dismissal ends, by extension id */
	private function dismissals(): array
	{
		$until = [];
		foreach ($this->store->load(self::FILE, CorruptPolicy::TreatAsEmpty) as $id => $date) {
			$time = is_string($date) ? strtotime($date) : false;
			if ($time !== false) {
				$until[(string)$id] = $time;
			}
		}

		return $until;
	}
}
