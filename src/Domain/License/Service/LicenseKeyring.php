<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Service;

/**
 * The public keys a Total CMS site trusts for license answers.
 *
 * A signed answer from the license manager, an offline license file and a
 * marketplace response each count only when one of these keys verifies its
 * signature. The matching private keys are on the totalcms.co server and
 * nowhere else, so a key here can check a signature and can never make one.
 *
 * In a running site the set is exactly KEYS. No setting, no config file and no
 * extension point adds to it: the container never passes $override (PHP-DI
 * fills no optional parameter), and an extension cannot replace a core service
 * (ExtensionManager drops such definitions). $override is there so tests can
 * sign with a key pair of their own, and it replaces the set, so a test never
 * trusts a production key by accident.
 */
final readonly class LicenseKeyring
{
	/** Signs offline license files made before key ids existed. */
	private const string LEGACY_OFFLINE_KID = 'tcms-offline-2025';

	/**
	 * Key id => public key (PEM). Every id starts `tcms-`.
	 *
	 * The production pairs `tcms-2026-a` (current) and `tcms-2027-b` (next, for
	 * rotation) are added here when they exist. A release that requires signed
	 * answers must not ship before they do.
	 */
	private const array KEYS = [
		self::LEGACY_OFFLINE_KID => <<<'EOD'
		-----BEGIN PUBLIC KEY-----
		MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAsHnTCdEdIu0+/n497Okb
		QSw2Mpq4eZOwuhz4BZet+J0sVjuzCC420u46KG0RHZ9YmPkg6ySYClCbtemziG74
		wH03dhJ7E0Q6W88QyHUU0n+5iljrKFE+OZB9GHAOQ6kT1ZvGv3HojqMtiY12OP7i
		xssTBDJus6eKX8Mp2MiRwkpJBZCMz7XDvBP8tr82SqBG/nTGJsRhjFeFWFwJdtap
		UvDp+obFif1KpXxbih3T3zAwZxhkVwnCsaZuVvmFSFZMqZIcWvLl3+YEZkZUuEBg
		MMvhypRRgR3Iibqr/WoGLbaGUgXwDpwJqsZ98WysaLDV+6Wko1VhgDoF+eadOduE
		4QIDAQAB
		-----END PUBLIC KEY-----
		EOD,
	];

	/** @var array<string,string> */
	private array $keys;

	/** @param array<string,string>|null $override key id => PEM, replacing KEYS (tests only) */
	public function __construct(?array $override = null)
	{
		$this->keys = $override ?? self::KEYS;
	}

	/** The public key for $kid, or null when this site does not trust that id. */
	public function publicKey(string $kid): ?string
	{
		return $this->keys[$kid] ?? null;
	}

	/** @return list<string> */
	public function keyIds(): array
	{
		return array_keys($this->keys);
	}

	/** The key that verifies a token with no `kid`: only offline license files have none. */
	public function legacyOfflineKid(): string
	{
		return self::LEGACY_OFFLINE_KID;
	}
}
