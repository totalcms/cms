<?php

namespace TotalCMS\Domain\License\Data;

/**
 * License validation response data.
 */
readonly class LicenseData
{
	public const CACHE_KEY         = 'license_validation';
	public const CACHE_TTL         = 24 * 60 * 60;      // 24 hours - when to try refreshing
	public const CACHE_STORAGE_TTL = 7 * 24 * 60 * 60;  // 7 days - how long to keep in cache

	/** @SuppressWarnings("PHPMD.BooleanArgumentFlag") */
	public function __construct(
		public bool $valid,
		public bool $trial,
		public string $domain,
		public string $edition,
		public string $message,
		public ?string $validationToken,
		public bool $updatesValid,
		public ?string $updatesExpireDate = null,
		public ?int $trialDaysRemaining = null,
		public bool $dnsVerified = false,
		public bool $versionAuthorized = true,
		public ?string $allowedVersion = null,
		public bool $registered = true,
		public int $timestamp = 0,
		/** @var list<Entitlement> Paid products this license carries beyond its edition. */
		public array $entitlements = [],
	) {
	}

	/**
	 * Create a preview license (for local preview environment).
	 */
	public static function preview(string $domain): self
	{
		return new self(
			valid              : true,
			trial              : false,
			domain             : $domain,
			edition            : Edition::PRO->value,
			message            : 'Preview mode',
			validationToken    : null,
			updatesValid       : true,
			dnsVerified        : true,
			versionAuthorized  : true,
			timestamp          : time(),
		);
	}

	/**
	 * Create from API response array.
	 *
	 * @param array<string,mixed> $response
	 */
	public static function fromApiResponse(array $response): self
	{
		return new self(
			valid               : $response['valid'] ?? false,
			trial               : $response['trial'] ?? false,
			domain              : $response['domain'] ?? '',
			edition             : $response['edition'] ?? 'unknown',
			message             : $response['message'] ?? '',
			validationToken     : $response['validationToken'] ?? null,
			updatesValid        : $response['updatesValid'] ?? false,
			updatesExpireDate   : $response['updatesExpireDate'] ?? null,
			trialDaysRemaining  : $response['trialDaysRemaining'] ?? null,
			dnsVerified         : $response['dnsVerified'] ?? false,
			versionAuthorized   : $response['versionAuthorized'] ?? true,
			allowedVersion      : $response['allowedVersion'] ?? null,
			registered          : filter_var($response['registered'] ?? true, FILTER_VALIDATE_BOOLEAN),
			timestamp           : time(),
			entitlements        : Entitlement::listFrom($response['entitlements'] ?? null),
		);
	}

	/**
	 * Create from cached array (stored as plain array to avoid unserialize issues).
	 *
	 * @param array<string,mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		return new self(
			valid              : (bool)($data['valid'] ?? false),
			trial              : (bool)($data['trial'] ?? false),
			domain             : (string)($data['domain'] ?? ''),
			edition            : (string)($data['edition'] ?? 'unknown'),
			message            : (string)($data['message'] ?? ''),
			validationToken    : $data['validationToken'] ?? null,
			updatesValid       : (bool)($data['updatesValid'] ?? false),
			updatesExpireDate  : $data['updatesExpireDate'] ?? null,
			trialDaysRemaining : $data['trialDaysRemaining'] ?? null,
			dnsVerified        : (bool)($data['dnsVerified'] ?? false),
			versionAuthorized  : (bool)($data['versionAuthorized'] ?? true),
			allowedVersion     : $data['allowedVersion'] ?? null,
			registered         : (bool)($data['registered'] ?? true),
			timestamp          : (int)($data['timestamp'] ?? 0),
			entitlements       : Entitlement::listFrom($data['entitlements'] ?? null),
		);
	}

	/**
	 * This answer with its license facts replaced by those of a verified token.
	 *
	 * $data is the `data` claim of a token LicenseTokenVerifier has passed. The
	 * facts that decide what a site may do come from it and from nowhere else:
	 * one the token leaves out is not granted, whatever the unsigned JSON says.
	 * The domain, the message and the trial countdown are for display and stay.
	 *
	 * Two facts are also checked against what this site can see for itself,
	 * because a token is good for 14 days and for any request that asked for it:
	 *
	 *   - The server authorizes the version a request claims to run, and anyone
	 *     can claim an old one. So a version newer than `allowedVersion` is not
	 *     authorized here, whatever `versionAuthorized` says.
	 *   - A trial ends at `trialExpiresAt`, which can come before the token's
	 *     own expiry. A date that cannot be read leaves the server's verdict.
	 *
	 * @param array<string,mixed> $data
	 * @param string              $runningVersion this site's version, as it reports it to the license server
	 * @param int                 $now            Unix time
	 */
	public function withVerified(array $data, string $runningVersion, int $now): self
	{
		$text = static fn (string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;

		$allowedVersion    = $text('allowedVersion');
		$versionAuthorized = ($data['versionAuthorized'] ?? false) === true
			&& ($allowedVersion === null || version_compare($runningVersion, $allowedVersion, '<='));

		$trial      = ($data['trial'] ?? false) === true;
		$trialEnds  = $trial && $text('trialExpiresAt') !== null ? strtotime($text('trialExpiresAt')) : false;
		$trialEnded = $trialEnds !== false && $trialEnds <= $now;

		return new self(
			valid              : ($data['valid'] ?? false) === true && !$trialEnded,
			trial              : $trial,
			domain             : $this->domain,
			edition            : $text('edition') ?? 'unknown',
			message            : $this->message,
			validationToken    : $this->validationToken,
			updatesValid       : ($data['updatesValid'] ?? false) === true,
			updatesExpireDate  : $text('updatesExpireDate'),
			trialDaysRemaining : $this->trialDaysRemaining,
			dnsVerified        : ($data['dnsVerified'] ?? false) === true,
			versionAuthorized  : $versionAuthorized,
			allowedVersion     : $allowedVersion,
			registered         : ($data['registered'] ?? true) !== false,
			timestamp          : $this->timestamp,
			entitlements       : Entitlement::listFrom($data['entitlements'] ?? null),
		);
	}

	/**
	 * A Development license in force: the edition, on a license that
	 * validates. The edition alone is not enough: a Development license on a
	 * domain it was not issued for still names the edition, and opens nothing.
	 * The one definition; the license screen, the status and the entitlements
	 * all ask it.
	 */
	public function isDevelopment(): bool
	{
		return $this->valid && $this->edition === Edition::DEVELOPMENT->value;
	}

	/**
	 * Check if cache is still valid.
	 */
	public function isCacheValid(): bool
	{
		return (time() - $this->timestamp) < self::CACHE_TTL;
	}

	/**
	 * Convert to array for caching.
	 *
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'valid'              => $this->valid,
			'trial'              => $this->trial,
			'domain'             => $this->domain,
			'edition'            => $this->edition,
			'message'            => $this->message,
			'validationToken'    => $this->validationToken,
			'updatesValid'       => $this->updatesValid,
			'updatesExpireDate'  => $this->updatesExpireDate,
			'trialDaysRemaining' => $this->trialDaysRemaining,
			'dnsVerified'        => $this->dnsVerified,
			'versionAuthorized'  => $this->versionAuthorized,
			'allowedVersion'     => $this->allowedVersion,
			'registered'         => $this->registered,
			'timestamp'          => $this->timestamp,
			'entitlements'       => array_map(static fn (Entitlement $entitlement): array => $entitlement->toArray(), $this->entitlements),
		];
	}
}
