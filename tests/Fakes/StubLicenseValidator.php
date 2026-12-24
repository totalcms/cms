<?php

declare(strict_types=1);

namespace Tests\Fakes;

use TotalCMS\Domain\License\Data\Edition;
use TotalCMS\Domain\License\Data\LicenseData;
use TotalCMS\Domain\License\Data\LicenseTokenClaims;
use TotalCMS\Domain\License\Exception\LicenseException;
use TotalCMS\Domain\License\Service\LicenseValidator;

/**
 * A license validator that answers with whatever a test gives it, or fails as
 * the real one does when the license server cannot be reached and nothing is
 * cached. Built without the real constructor: it talks to nothing.
 */
class StubLicenseValidator extends LicenseValidator
{
	public ?LicenseData $license = null;

	/**
	 * @param list<mixed> $entitlements as the license server sends them
	 */
	public static function with(string $edition = 'pro', array $entitlements = []): self
	{
		$stub          = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		$stub->license = LicenseData::fromApiResponse(['valid' => true, 'edition' => Edition::fromString($edition)->value, 'entitlements' => $entitlements]);

		return $stub;
	}

	/** A trial on a real domain: running, or past its last day. */
	public static function trial(bool $running = true): self
	{
		$stub          = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
		$stub->license = LicenseData::fromApiResponse(['valid' => $running, 'trial' => true, 'edition' => Edition::TRIAL->value, 'trialDaysRemaining' => $running ? 14 : 0]);

		return $stub;
	}

	/** The license server is down and the cache is empty. */
	public static function failing(): self
	{
		return (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
	}

	/** Whether the answer counts as signed: only then does a missing product mean "not bought". */
	public bool $signed = false;

	/** How many times the license server was asked again. */
	public int $refreshes = 0;

	/** What the license server says when it is asked again, when that differs. */
	public ?LicenseData $afterRefresh = null;

	/** The same license, as an answer whose signature was checked. */
	public function signed(): self
	{
		$this->signed = true;

		return $this;
	}

	public function validateLicense(bool $forceRefresh = false): LicenseData
	{
		if ($forceRefresh) {
			$this->refreshes++;
			$this->license = $this->afterRefresh ?? $this->license;
		}

		return $this->license ?? throw new LicenseException('License server unreachable');
	}

	/** The verified token's claims, when a test needs more than "it was signed". */
	public ?LicenseTokenClaims $claims = null;

	/** @var array<string,mixed>|null What the offline license file says, when the test has one. */
	public ?array $offlineDetails = null;

	/**
	 * The same license with a verified token whose `data` claim is $data.
	 *
	 * @param array<string,mixed> $data
	 */
	public function withClaims(array $data, string $kind = 'license', string $domain = 'example.com'): self
	{
		$this->signed = true;
		$this->claims = new LicenseTokenClaims($kind, $domain, time(), time() + 3600, $data);

		return $this;
	}

	public function verifiedClaims(): ?LicenseTokenClaims
	{
		if (!$this->license instanceof LicenseData) {
			return null;
		}
		if ($this->claims instanceof LicenseTokenClaims) {
			return $this->claims;
		}

		return $this->signed
			? new LicenseTokenClaims('license', 'example.com', time(), time() + 3600, [])
			: null;
	}

	public function hasOfflineLicense(): bool
	{
		return $this->offlineDetails !== null;
	}

	/** @return array<string,mixed>|null */
	public function getOfflineLicenseDetails(): ?array
	{
		return $this->offlineDetails;
	}

	public function getOfflineLicenseError(): ?string
	{
		return null;
	}

	public function getOfflineLicenseFilename(): ?string
	{
		return $this->offlineDetails === null ? null : 'example.com-offline-license.key';
	}
}
