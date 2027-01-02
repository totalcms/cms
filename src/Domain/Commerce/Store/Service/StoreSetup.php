<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Store\Service;

use TotalCMS\Domain\Commerce\Store\Data\CommerceGateStatus;
use TotalCMS\Domain\Commerce\Store\Data\InstallReport;
use TotalCMS\Domain\Commerce\Store\Data\StoreSetupStatus;
use TotalCMS\Support\Config;

/**
 * Setting a store up from the admin: what `tcms commerce:install` does, for
 * an owner who has no command line.
 *
 * Every way in asks the gate here, so a site without Commerce is given no
 * store collections, whichever button was pressed.
 */
final readonly class StoreSetup
{
	public function __construct(
		private CommerceGate $gate,
		private CommerceInstaller $installer,
	) {
	}

	public function status(): StoreSetupStatus
	{
		$gate = $this->gate->status();

		return new StoreSetupStatus($gate, $gate === CommerceGateStatus::Allowed ? $this->installer->missing() : []);
	}

	/**
	 * Make what is missing, and bring the emails nobody edited up to date.
	 * A site that may not have a store gets a report that says why, and
	 * nothing else.
	 */
	public function install(): InstallReport
	{
		$status = $this->gate->status();

		return $status === CommerceGateStatus::Allowed
			? $this->installer->install()
			: new InstallReport(errors: [$status->refusal()]);
	}

	/**
	 * The license allows a store here and the site has it switched off:
	 * ask before the store's settings are saved, then {@see switchedOn()}
	 * after.
	 */
	public function switchedOff(): bool
	{
		return $this->gate->status() === CommerceGateStatus::Off;
	}

	/**
	 * Install the store for a site that has just switched it on, so that
	 * Enable Commerce is the one thing an owner has to do. Null when the
	 * save left it off, or when the store is already there: a store that
	 * was switched off for a while is not touched by being switched on
	 * again, its emails included.
	 *
	 * The settings are read again here. The services of this request were
	 * built on them as they were before the save, so they still say the
	 * store is off, and may name other collections.
	 */
	public function switchedOn(): ?InstallReport
	{
		$settings = new CommerceSettings(Config::init());
		if (!$settings->enabled()) {
			return null;
		}

		$installer = $this->installer->withSettings($settings);

		return $installer->missing() === [] ? null : $installer->install();
	}
}
