<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Data;

/**
 * What a verified license token says. An instance exists only after its
 * signature, issuer, domain, kind and dates have all been checked
 * (LicenseTokenVerifier), so everything here can be trusted in a way the
 * unsigned JSON beside the token cannot.
 */
final readonly class LicenseTokenClaims
{
	/**
	 * @param string              $kind      `license` or `trial` (other kinds belong to the marketplace client)
	 * @param string              $domain    the normalized domain the token was issued to (`aud`)
	 * @param int                 $issuedAt  Unix time
	 * @param int                 $expiresAt Unix time
	 * @param array<string,mixed> $data      the token's `data` claim
	 */
	public function __construct(
		public string $kind,
		public string $domain,
		public int $issuedAt,
		public int $expiresAt,
		public array $data,
	) {
	}

	/** The domain the license was bought for. A testing domain's token names its parent here. */
	public function mainDomain(): ?string
	{
		return $this->string('mainDomain');
	}

	/** @return list<string> */
	public function testingDomains(): array
	{
		$domains = $this->data['testingDomains'] ?? null;

		return is_array($domains) ? array_values(array_filter($domains, is_string(...))) : [];
	}

	public function testingDomainLimit(): ?int
	{
		$limit = $this->data['testingDomainLimit'] ?? null;

		return is_int($limit) ? $limit : null;
	}

	/** The last four characters of the license key. A token never carries the whole key. */
	public function licenseKeyHint(): ?string
	{
		return $this->string('licenseKeyHint');
	}

	public function trialExpiresAt(): ?string
	{
		return $this->string('trialExpiresAt');
	}

	private function string(string $key): ?string
	{
		$value = $this->data[$key] ?? null;

		return is_string($value) && $value !== '' ? $value : null;
	}
}
