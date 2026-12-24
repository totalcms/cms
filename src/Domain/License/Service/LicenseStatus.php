<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\License\Data\Edition;
use TotalCMS\Domain\License\Data\LicenseData;
use TotalCMS\Domain\License\Data\LicenseStatusData;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

/**
 * License status service for sidebar display logic.
 */
readonly class LicenseStatus
{
	private LoggerInterface $logger;

	public function __construct(
		private LicenseValidator $licenseValidator,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::License);
	}

	/**
	 * Force refresh license data (for license manager page).
	 */
	public function forceRefresh(): void
	{
		try {
			$this->licenseValidator->validateLicense(forceRefresh: true);
		} catch (\Exception $e) {
			// Silently fail - the getSidebarStatus() method will handle
			// the error appropriately when called later
			$this->logger->warning('License force refresh failed: ' . $e->getMessage(), [
				'exception' => $e,
			]);
		}
	}

	/**
	 * Get license status for sidebar display.
	 */
	public function getSidebarStatus(): LicenseStatusData
	{
		// An offline license file that will not validate comes first. The
		// validator has already fallen through to online or cached data, and
		// that data's warnings — DNS verification above all — mean nothing on
		// an air-gapped site. The usual cause is a domain mismatch: the file is
		// named for, and signed for, the licensed domain, while Total CMS
		// detected something else from the request (a port, an IP, a different
		// hostname). Say so instead of leaving the stale warning on screen.
		$offlineError = $this->licenseValidator->getOfflineLicenseError();
		if ($offlineError !== null) {
			return new LicenseStatusData(
				showIcon : true,
				severity : 'error',
				tooltip  : 'Offline license file found but rejected: ' . $offlineError
					. ' If the domains differ, set `domain` in config/tcms.php to the licensed one.'
			);
		}

		try {
			$license = $this->licenseValidator->validateLicense();

			// Fully valid with no issues — show nothing
			if ($this->isFullyValid($license)) {
				return new LicenseStatusData(showIcon: false);
			}

			// License blocked/invalid — most severe
			if (!$license->valid) {
				return new LicenseStatusData(
					showIcon : true,
					severity : 'error',
					tooltip  : 'License validation failed: ' . $license->message
				);
			}

			// Running a version not authorized for this license
			if (!$license->versionAuthorized) {
				$allowed = $license->allowedVersion !== null
					? "Your license allows up to version {$license->allowedVersion}."
					: 'Please renew your updates or downgrade.';

				return new LicenseStatusData(
					showIcon : true,
					severity : 'error',
					tooltip  : "This version is not authorized for your license. {$allowed}"
				);
			}

			// Trial logic
			if ($license->trial && $license->trialDaysRemaining !== null) {
				return $this->getTrialStatus($license->trialDaysRemaining);
			}

			// Updates expired
			if (!$license->updatesValid) {
				return new LicenseStatusData(
					showIcon : true,
					severity : 'warning',
					tooltip  : 'License updates have expired. Some features may be limited.'
				);
			}

			// DNS not verified. Unreachable with an offline license in play: a
			// valid file reports the flag as true, and a rejected one returned
			// above — so this only ever describes an online license.
			if (!$license->trial && !$license->dnsVerified) {
				return new LicenseStatusData(
					showIcon : true,
					severity : 'warning',
					tooltip  : 'DNS verification required. Please verify domain ownership in License Manager.'
				);
			}

			// Development license
			if ($license->edition === 'development') {
				return new LicenseStatusData(
					showIcon : true,
					severity : 'info',
					tooltip  : 'Development license in use. Not for production sites.'
				);
			}

			// Fallback — show nothing if status unclear
			return new LicenseStatusData(showIcon: false);
		} catch (\Exception) {
			// Network error or cache issue - show offline warning
			return new LicenseStatusData(
				showIcon : true,
				severity : 'warning',
				tooltip  : 'Unable to verify license status. Using cached data.'
			);
		}
	}

	/**
	 * Check if license is fully valid with no warnings.
	 */
	private function isFullyValid(LicenseData $license): bool
	{
		return $license->valid
			&& $license->updatesValid
			&& $license->versionAuthorized
			&& $license->dnsVerified
			&& !$license->trial;
	}

	/**
	 * Get trial status based on days remaining.
	 */
	private function getTrialStatus(int $daysRemaining): LicenseStatusData
	{
		if ($daysRemaining <= 3) {
			return new LicenseStatusData(
				showIcon: true,
				severity: 'error',
				daysRemaining: $daysRemaining,
				tooltip: "Trial expires in {$daysRemaining} day" . ($daysRemaining === 1 ? '' : 's') . '. Click to purchase a license.'
			);
		}

		if ($daysRemaining <= 7) {
			return new LicenseStatusData(
				showIcon: true,
				severity: 'warning',
				daysRemaining: $daysRemaining,
				tooltip: "Trial expires in {$daysRemaining} days. Click to purchase a license."
			);
		}

		// Trial with 8+ days remaining - show info
		return new LicenseStatusData(
			showIcon: true,
			severity: 'info',
			daysRemaining: $daysRemaining,
			tooltip: "Trial expires in {$daysRemaining} days. Click for license options."
		);
	}

	/**
	 * Check if license is a trial license.
	 */
	public function isTrial(): bool
	{
		try {
			$license = $this->licenseValidator->validateLicense();

			return $license->trial;
		} catch (\Exception) {
			return false;
		}
	}

	/**
	 * A trial that is still running: the license is a trial and it validates.
	 * An expired trial is a trial too, but it is no longer valid.
	 */
	public function isRunningTrial(): bool
	{
		try {
			$license = $this->licenseValidator->validateLicense();

			return $license->trial && $license->valid;
		} catch (\Exception) {
			return false;
		}
	}

	/**
	 * Check if license is a development license.
	 */
	public function isDevelopment(): bool
	{
		try {
			$license = $this->licenseValidator->validateLicense();

			return $license->edition === 'development';
		} catch (\Exception) {
			return false;
		}
	}

	/**
	 * A grandfathered anonymous trial: active, but no contact registered with
	 * the license server — the operator gets no expiry reminders until they
	 * register.
	 */
	public function isUnregisteredTrial(): bool
	{
		try {
			$license = $this->licenseValidator->validateLicense();

			return $license->trial && $license->valid && !$license->registered;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Check if edition simulation is allowed.
	 * Pro and above editions (Pro, Enterprise, Development, Trial) can simulate.
	 */
	public function canSimulateEdition(): bool
	{
		$edition = Edition::fromString($this->getEdition());

		return $edition->level() >= Edition::PRO->level();
	}

	/**
	 * Get the current license edition.
	 */
	public function getEdition(): string
	{
		try {
			$license = $this->licenseValidator->validateLicense();

			return $license->edition;
		} catch (\Exception) {
			return 'unknown';
		}
	}

	/**
	 * Check if an offline license file exists.
	 */
	public function hasOfflineLicense(): bool
	{
		return $this->licenseValidator->hasOfflineLicense();
	}

	/**
	 * Get offline license details for display.
	 *
	 * @return array<string,mixed>|null
	 */
	public function getOfflineLicenseDetails(): ?array
	{
		return $this->licenseValidator->getOfflineLicenseDetails();
	}

	/**
	 * Check if the current license is an offline license.
	 */
	public function isOffline(): bool
	{
		// If we have an offline license file and it validates successfully,
		// the license is considered offline
		if (!$this->hasOfflineLicense()) {
			return false;
		}

		$details = $this->getOfflineLicenseDetails();

		return $details !== null && ($details['valid'] ?? false);
	}

	/**
	 * Get the expected filename for the offline license.
	 * e.g., "example.com-offline-license.key".
	 */
	public function getOfflineLicenseFilename(): ?string
	{
		return $this->licenseValidator->getOfflineLicenseFilename();
	}

	/**
	 * Get the expected directory for the offline license.
	 * e.g., "tcms-data/.system".
	 */
	public function getOfflineLicenseDirectory(): ?string
	{
		return $this->licenseValidator->getOfflineLicenseDirectory();
	}

	/**
	 * The old embedded store's page for this install's domain,
	 * e.g., "https://license.totalcms.co/store/example.com".
	 *
	 * @deprecated The License screen no longer embeds the store; see
	 *             LicenseValidator::getStoreUrl(). Kept for one release.
	 */
	public function getStoreUrl(): string
	{
		return $this->licenseValidator->getStoreUrl();
	}
}
