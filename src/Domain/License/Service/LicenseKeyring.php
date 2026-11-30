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
	 *   - tcms-offline-2025  offline license files made before key ids existed.
	 *                        Never an online answer: LicenseTokenVerifier
	 *                        refuses a token that names it.
	 *   - tcms-2026-a        current: license and trial answers, new offline
	 *                        files, marketplace responses.
	 *   - tcms-2027-b        next, so the license manager can change keys
	 *                        without waiting for sites to update.
	 *
	 * LicenseKeyringTest pins the fingerprint of each one.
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
		'tcms-2026-a' => <<<'EOD'
		-----BEGIN PUBLIC KEY-----
		MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEA211N6xB4cRq7E+++HVD0
		swcSoSLq/MWonNQ6U2Uv2LmjOygvTLo9aXBv12OaGs32jwoFxE6gbp2I5skYJyn6
		/460szBe2Gj8KLgVEDciR5i7hJT5KEahnvbc8O8x6/J8ZsOEPTyyme8Eii6D3nax
		HjmaCoONHsv60NW8brDk6Cj/SKIUhGaFGA+WbZODZx6LCX2/uMpxISmMUe4yxfwq
		4bYvc3o7cvm0QBi/LUOSDst9g59phg6WpnN7dk3+Exr3U8Ni6QG5ss5lvHz8rRm9
		Ypo5ChfjhHaREH64TsmpxerxjXJFv/v4B61m7yOEfH5VKdPz3zpgvAtoL7vFEnkd
		qxvd2+TfxULffB7GQcP9IzuEjo68lsJy67MqhdAGZnECtu2/oLNcT9u+oH1Xe0Ar
		B8MJ7CjA5Tf6CmoLieCy7IZSPxj3jRcFI7Cg3b9ML+atwRYu6lkSepreEH6L1cY2
		fSBp0kQBjeG1kqH0MyqTqnskKhdrGqbPSgEZnD+zcZNlAgMBAAE=
		-----END PUBLIC KEY-----
		EOD,
		'tcms-2027-b' => <<<'EOD'
		-----BEGIN PUBLIC KEY-----
		MIIBojANBgkqhkiG9w0BAQEFAAOCAY8AMIIBigKCAYEA2NhXnSVKQqmFJhI1EI8B
		LLWQppdQmbC8mSdLV8whhzZRQNEghwQsRmOk2Sgfa81MaluRssvRsrM0RpN7pf9Q
		j7yKSSL6jUoE+Tv9Sv1EmTvNP3OGHcFbcGpM2L9VO5dzZXubjnuVR5HEx0sQRzlB
		VA4PhQeNHB0ivNpYp17pXpgHaHu2k9XwvHt1RcYvPhnqhYs/bvQPA/WwiHyfitc0
		PDbHN8ds/moAyoFqa8YYd0Diuvcfuv6drQGePr7xUpjQ/VdSa0B4CQiDefAYpCjC
		DDv+zrAeakgkkBfI3PSIEiLKsv+e0T4vZ/ls1WGctWgphANqhZ0W0guEwZXmUgk4
		PNNhmHuIGq299aWCec6R+DDIaVdD02VRe937QOz8rOm7Unoq578UuBP1s4FZ6HMa
		y0D/tibLCMVWYQFApaTsH791hLULeBGjHX44ZNvDPHG1Wu4tuhulLi76GqcJWORX
		LSaxdv9yuH1jAAgPoUAuAhIgPMUdylBEa6DXsUDZuUIzAgMBAAE=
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
