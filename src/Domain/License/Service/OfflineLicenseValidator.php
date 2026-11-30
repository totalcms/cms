<?php

namespace TotalCMS\Domain\License\Service;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Psr\Log\LoggerInterface;
use TotalCMS\Domain\License\Data\Entitlement;
use TotalCMS\Domain\License\Data\LicenseData;
use TotalCMS\Domain\License\Repository\OfflineLicenseRepository;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Support\Version;

/**
 * Offline license validation service.
 *
 * Validates offline license files (JWT) for air-gapped installations.
 * Offline licenses are signed with RS256 (asymmetric). The public keys are
 * in LicenseKeyring: a file that names a key id is checked with that key,
 * and a file from before key ids existed with the first offline key.
 *
 * License files are stored in: tcms-data/.system/{domain}-offline-license.key
 * The domain-specific filename prevents accidental use of wrong license.
 */
class OfflineLicenseValidator
{
	private readonly LoggerInterface $logger;

	/** @var LicenseData|false|null In-memory cache: null=not checked, false=no license, LicenseData=valid */
	private LicenseData|false|null $cachedLicense = null;

	/** @var array<string,mixed>|false|null In-memory cache for details */
	private array|false|null $cachedDetails = null;

	/** Why the file on disk was rejected, when it was read but did not validate. */
	private ?string $validationError = null;

	/**
	 * $keyring holds the keys a license may be signed with. A site's keyring is
	 * the one the container builds, with the keys written in LicenseKeyring and
	 * no others; tests pass one that trusts a key pair of their own, to reach
	 * the checks that follow the signature: domain, edition, updates, version.
	 */
	public function __construct(
		private readonly OfflineLicenseRepository $repository,
		private readonly Config $config,
		LoggerFactory $loggerFactory,
		private readonly LicenseKeyring $keyring,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::License);
	}

	/**
	 * Check if an offline license file exists.
	 * Also checks the upload location and moves file if found.
	 */
	public function hasOfflineLicense(): bool
	{
		$exists = $this->repository->exists();
		$this->logger->debug('Checking for offline license file', [
			'exists'       => $exists,
			'expectedFile' => $this->repository->getExpectedFilename(),
		]);

		return $exists;
	}

	/**
	 * Validate offline license and return LicenseData if valid.
	 * Returns null if no offline license exists or validation fails.
	 */
	public function validate(): ?LicenseData
	{
		// Return cached result if already validated this request
		if ($this->cachedLicense !== null) {
			return $this->cachedLicense === false ? null : $this->cachedLicense;
		}

		$this->logger->debug('Attempting offline license validation');

		$token = $this->repository->read();

		if ($token === null) {
			$this->logger->debug('No offline license file found');
			$this->cachedLicense = false;

			return null;
		}

		$this->logger->debug('Offline license file read successfully', [
			'tokenLength' => strlen($token),
		]);

		try {
			$licenseData = $this->validateToken($token);
			$this->logger->debug('Offline license validated successfully', [
				'domain'       => $licenseData->domain,
				'edition'      => $licenseData->edition,
				'updatesValid' => $licenseData->updatesValid,
			]);

			$this->cachedLicense = $licenseData;

			return $licenseData;
		} catch (\Throwable $e) {
			$this->logger->warning('Offline license validation failed', [
				'error' => $e->getMessage(),
			]);

			$this->cachedLicense   = false;
			$this->validationError = $e->getMessage();

			// Invalid token - return null to fall through to online validation
			return null;
		}
	}

	/**
	 * Why the offline license file was rejected, or null when there is no file
	 * or it validated. The admin surfaces this ahead of any other license
	 * status: once a file is present, whatever license data is in use instead
	 * is a stale online result, and its warnings do not apply to an air-gapped
	 * deployment. Runs the validation if nothing has asked for it yet.
	 */
	public function getValidationError(): ?string
	{
		if ($this->cachedLicense === null) {
			$this->validate();
		}

		return $this->validationError;
	}

	/**
	 * Validate an offline license token and return LicenseData.
	 *
	 * @throws \Exception If token is invalid
	 */
	public function validateToken(string $token): LicenseData
	{
		// Decode and verify JWT with RSA public key
		$decoded = JWT::decode($token, $this->keyFor($token));

		// Verify this is an offline license
		if (!isset($decoded->type) || $decoded->type !== 'offline') {
			throw new \InvalidArgumentException('Not an offline license token');
		}

		// Verify domain matches
		$currentDomain = $this->config->domain;
		if (!isset($decoded->domain)) {
			throw new \InvalidArgumentException("Domain mismatch: license names no domain, but current domain is '{$currentDomain}'");
		}
		if ($decoded->domain !== $currentDomain) {
			throw new \InvalidArgumentException(
				"Domain mismatch: license is for '{$decoded->domain}', but current domain is '{$currentDomain}'"
			);
		}

		// Check if edition is eligible (Pro or Enterprise only)
		$edition = $decoded->edition ?? 'unknown';
		if (!in_array($edition, ['pro', 'enterprise'], true)) {
			throw new \InvalidArgumentException("Edition '{$edition}' is not eligible for offline license");
		}

		// Check updates validity against version release date
		$updatesValidUntil = $decoded->updatesValidUntil ?? null;
		$updatesValid      = $this->checkUpdatesValid($updatesValidUntil);

		// Check if current version is authorized (from JWT or fall back to updatesValid)
		$allowedVersion    = $decoded->allowedVersion ?? null;
		$versionAuthorized = $allowedVersion !== null
			? version_compare(Version::get(), $allowedVersion, '<=')
			: $updatesValid;

		return new LicenseData(
			valid              : true,
			trial              : false,
			domain             : $decoded->domain,
			edition            : $edition,
			message            : $this->getStatusMessage($updatesValid, $updatesValidUntil),
			validationToken    : null,
			updatesValid       : $updatesValid,
			dnsVerified        : true,
			versionAuthorized  : $versionAuthorized,
			allowedVersion     : $allowedVersion,
			timestamp          : time(),
			// An offline site never asks the license server, so the paid products
			// its license carries have to be written into the file.
			entitlements       : Entitlement::listFrom(json_decode((string)json_encode($decoded->entitlements ?? null), true)),
		);
	}

	/**
	 * The key to check $token with: the one its header names, or the first
	 * offline key for a file made before key ids existed.
	 *
	 * @throws \InvalidArgumentException when the file names a key this site does not trust
	 */
	private function keyFor(string $token): Key
	{
		$kid       = LicenseTokenVerifier::keyId($token) ?? $this->keyring->legacyOfflineKid();
		$publicKey = $this->keyring->publicKey($kid);

		if ($publicKey === null) {
			// The key id is not repeated: it comes from the file, unsigned, and
			// this message is shown in the admin.
			throw new \InvalidArgumentException('License is signed with an unknown key');
		}

		return new Key($publicKey, 'RS256');
	}

	/**
	 * Check if updates are valid based on version release date.
	 */
	private function checkUpdatesValid(?string $updatesValidUntil): bool
	{
		if ($updatesValidUntil === null) {
			return false;
		}

		$versionDate = Version::date();

		// If we can't verify the version date (signature invalid), assume updates are valid
		// This is a fail-safe - we don't want to block legitimate users
		if ($versionDate === null) {
			return true;
		}

		try {
			$updatesExpiry = new \DateTime($updatesValidUntil);
			$releaseDate   = new \DateTime($versionDate);

			return $releaseDate <= $updatesExpiry;
		} catch (\Exception) {
			return false;
		}
	}

	/**
	 * Get status message based on updates validity.
	 */
	private function getStatusMessage(bool $updatesValid, ?string $updatesValidUntil): string
	{
		if ($updatesValid) {
			return 'Offline license active. Updates valid until ' . ($updatesValidUntil ?? 'unknown') . '.';
		}

		$versionDate = Version::date();
		if ($versionDate !== null && $updatesValidUntil !== null) {
			return "Offline license active. Updates expired on {$updatesValidUntil}. "
				. "This version ({$versionDate}) requires renewal.";
		}

		return 'Offline license active. Updates status unknown.';
	}

	/**
	 * Get the expected filename for the offline license.
	 * Useful for displaying to users where to place the file.
	 */
	public function getExpectedFilename(): string
	{
		return $this->repository->getExpectedFilename();
	}

	/**
	 * Get the expected upload directory for the offline license.
	 */
	public function getExpectedDirectory(): string
	{
		return $this->repository->getUploadDirectory();
	}

	/**
	 * Get offline license details for display (without full validation).
	 * Returns null if no offline license exists.
	 *
	 * @return array<string,mixed>|null
	 */
	public function getDetails(): ?array
	{
		// Return cached result if already retrieved this request
		if ($this->cachedDetails !== null) {
			return $this->cachedDetails === false ? null : $this->cachedDetails;
		}

		$this->logger->debug('Getting offline license details');

		$token = $this->repository->read();

		if ($token === null) {
			$this->logger->debug('No offline license file found for details');
			$this->cachedDetails = false;

			return null;
		}

		try {
			$decoded = JWT::decode($token, $this->keyFor($token));

			$currentDomain = $this->config->domain;
			$domainMatch   = isset($decoded->domain) && $decoded->domain === $currentDomain;

			$this->logger->debug('Offline license details retrieved', [
				'licenseDomain' => $decoded->domain ?? 'unknown',
				'currentDomain' => $currentDomain,
				'domainMatch'   => $domainMatch,
			]);

			$updatesValidUntil = $decoded->updatesValidUntil ?? null;
			$updatesValid      = $this->checkUpdatesValid($updatesValidUntil);

			$this->cachedDetails = [
				'valid'             => $domainMatch,
				'domain'            => $decoded->domain ?? 'unknown',
				'domainMatch'       => $domainMatch,
				'currentDomain'     => $currentDomain,
				'edition'           => $decoded->edition ?? 'unknown',
				'licenseKey'        => $decoded->licenseKey ?? 'unknown',
				'updatesValidUntil' => $updatesValidUntil,
				'updatesValid'      => $updatesValid,
				'allowedVersion'    => $decoded->allowedVersion ?? null,
				'issuedAt'          => $decoded->issuedAt ?? null,
				'type'              => $decoded->type ?? 'unknown',
			];

			return $this->cachedDetails;
		} catch (\Throwable $e) {
			$this->logger->warning('Failed to get offline license details', [
				'error' => $e->getMessage(),
			]);

			$this->cachedDetails = [
				'valid' => false,
				'error' => $e->getMessage(),
			];

			return $this->cachedDetails;
		}
	}
}
