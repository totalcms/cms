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

	public function verifiedClaims(): ?LicenseTokenClaims
	{
		return $this->signed && $this->license instanceof LicenseData
			? new LicenseTokenClaims('license', 'example.com', time(), time() + 3600, [])
			: null;
	}
}
