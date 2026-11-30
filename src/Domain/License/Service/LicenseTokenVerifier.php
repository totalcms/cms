<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Service;

use Closure;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use TotalCMS\Domain\License\Data\LicenseTokenClaims;
use TotalCMS\Domain\License\Exception\LicenseException;

/**
 * Checks a token signed by the license manager on totalcms.co.
 *
 * The only verifier: license and trial answers use it directly, and the
 * marketplace client wraps it for its own kinds. A token passes when it is
 * RS256, names a key in LicenseKeyring, carries that key's signature, comes
 * from totalcms.co, was issued to this site's domain, is of a kind the caller
 * asked for, and is inside its dates.
 */
final readonly class LicenseTokenVerifier
{
	private const string ISSUER = 'totalcms.co';

	/** How far this server's clock and the license manager's may differ, in seconds. */
	private const int CLOCK_SKEW = 300;

	/** @param (Closure(): int)|null $now the current Unix time; tests pass one, a site uses time() */
	public function __construct(
		private LicenseKeyring $keys,
		private ?Closure $now = null,
	) {
	}

	/**
	 * @param string       $expectedDomain this site's domain, as configured; it is normalized here
	 * @param list<string> $kinds          the token kinds the caller accepts
	 *
	 * @throws LicenseException with the reason, when the token cannot be trusted
	 */
	public function verify(string $jwt, string $expectedDomain, array $kinds = ['license', 'trial']): LicenseTokenClaims
	{
		$now    = $this->now instanceof Closure ? ($this->now)() : time();
		$claims = $this->decode($jwt, $this->publicKeyFor($jwt), $now);

		if (($claims['iss'] ?? null) !== self::ISSUER) {
			throw new LicenseException('License token is from the wrong issuer');
		}

		$siteDomain = self::normalizeDomain($expectedDomain);
		if ($siteDomain === '') {
			throw new LicenseException('This site has no domain to check the license token against');
		}

		$domain = $claims['aud'] ?? null;
		if (!is_string($domain) || $domain !== $siteDomain) {
			throw new LicenseException('License token was issued to another domain');
		}

		$kind = $claims['kind'] ?? null;
		if (!is_string($kind) || !in_array($kind, $kinds, true)) {
			throw new LicenseException('License token is of the wrong kind');
		}

		[$issuedAt, $expiresAt] = $this->dates($claims, $now);

		$data = $claims['data'] ?? null;
		if (!is_array($data) || ($data !== [] && array_is_list($data))) {
			throw new LicenseException('License token carries no license data');
		}

		/** @var array<string,mixed> $data */
		return new LicenseTokenClaims($kind, $domain, $issuedAt, $expiresAt, $data);
	}

	/**
	 * The public key a token must be checked with, from what its header says.
	 *
	 * @throws LicenseException when it is not an RS256 token that names a key this site trusts
	 */
	private function publicKeyFor(string $jwt): string
	{
		$header = self::header($jwt);
		if ($header === null) {
			throw new LicenseException('License response is not a signed token');
		}
		if (($header['alg'] ?? null) !== 'RS256') {
			throw new LicenseException('License token is not signed with RS256');
		}

		$kid = $header['kid'] ?? null;
		if (!is_string($kid) || $kid === '') {
			throw new LicenseException('License token names no key');
		}

		// The first offline key verifies old offline license files, and that is
		// all it may do. It has to stay usable for those files for good, so it
		// must not also be able to sign a license answer.
		if ($kid === $this->keys->legacyOfflineKid()) {
			throw new LicenseException('License token is signed with the key for offline license files only');
		}

		return $this->keys->publicKey($kid) ?? throw new LicenseException('License token is signed with an unknown key');
	}

	/**
	 * The token's issue and expiry times. The JWT library checks these dates
	 * only when a token has them, so a token without them is refused here.
	 *
	 * @param array<string,mixed> $claims
	 *
	 * @return array{int, int}
	 */
	private function dates(array $claims, int $now): array
	{
		$expiresAt = $claims['exp'] ?? null;
		if (!is_int($expiresAt)) {
			throw new LicenseException('License token has no expiry');
		}

		$issuedAt = $claims['iat'] ?? null;
		if (!is_int($issuedAt)) {
			throw new LicenseException('License token has no issue time');
		}
		if ($issuedAt > $now + self::CLOCK_SKEW) {
			throw new LicenseException('License token is dated in the future');
		}

		return [$issuedAt, $expiresAt];
	}

	/**
	 * The signing algorithm a token claims, read without verifying anything:
	 * `RS256` (the license manager), `HS256` (the old license server), or null
	 * for anything else. It decides which check a token gets, never whether it
	 * passes.
	 */
	public static function algorithm(string $jwt): ?string
	{
		$algorithm = self::header($jwt)['alg'] ?? null;

		return in_array($algorithm, ['RS256', 'HS256'], true) ? $algorithm : null;
	}

	/** The key id a token names in its header, read without verifying anything. */
	public static function keyId(string $jwt): ?string
	{
		$kid = self::header($jwt)['kid'] ?? null;

		return is_string($kid) && $kid !== '' ? $kid : null;
	}

	/**
	 * A domain as the license manager writes it in a token's `aud`.
	 *
	 * A site's own domain comes from the Host header or config/tcms.php, so it
	 * can be `www.Example.com:8443`. The steps and their order are the license
	 * manager's (its spec, § Domain normalization): trim, lowercase, drop a
	 * scheme and path, a port, one trailing dot and one leading `www.`, then
	 * IDN to punycode. Both projects test the same table. A difference in one
	 * step would make every site with that kind of domain refuse its license.
	 */
	public static function normalizeDomain(string $domain): string
	{
		$domain = strtolower(trim($domain));

		// Only a scheme at the start: `example.com/?u=http://evil.com` is example.com.
		$domain = (string)preg_replace('#^[a-z][a-z0-9+.\-]*://#', '', $domain);
		$domain = explode('/', $domain, 2)[0];
		$domain = (string)preg_replace('/:\d+$/', '', $domain);

		if (str_ends_with($domain, '.')) {
			$domain = substr($domain, 0, -1);
		}
		if (str_starts_with($domain, 'www.')) {
			$domain = substr($domain, 4);
		}

		// idn_to_ascii() comes from intl or from Symfony's polyfill; neither is a
		// requirement of this package, so a site without both keeps the name as it is.
		if (preg_match('/[^\x00-\x7f]/', $domain) === 1 && function_exists('idn_to_ascii')) {
			// Non-transitional on purpose, and named: IDNA_DEFAULT means one thing
			// with intl and another with the polyfill (faß.de would become fass.de,
			// which is somebody else's domain).
			$ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
			if ($ascii !== false) {
				$domain = $ascii;
			}
		}

		return $domain;
	}

	/**
	 * Check the signature and the dates, and return the claims.
	 *
	 * The JWT library reads the time and the allowed skew from static
	 * properties, so they are set for this one call and put back.
	 *
	 * @return array<string,mixed>
	 */
	private function decode(string $jwt, string $publicKey, int $now): array
	{
		$timestamp = JWT::$timestamp;
		$leeway    = JWT::$leeway;

		JWT::$timestamp = $now;
		JWT::$leeway    = self::CLOCK_SKEW;

		try {
			$payload = JWT::decode($jwt, new Key($publicKey, 'RS256'));
		} catch (ExpiredException $e) {
			throw new LicenseException('License token has expired', 0, $e);
		} catch (BeforeValidException $e) {
			throw new LicenseException('License token is dated in the future', 0, $e);
		} catch (SignatureInvalidException $e) {
			throw new LicenseException('License token signature does not match', 0, $e);
		} catch (\Throwable $e) {
			throw new LicenseException('License token could not be read: ' . $e->getMessage(), 0, $e);
		} finally {
			JWT::$timestamp = $timestamp;
			JWT::$leeway    = $leeway;
		}

		$claims = json_decode((string)json_encode($payload), true);

		return is_array($claims) ? $claims : [];
	}

	/** @return array<string,mixed>|null the decoded header, or null when $jwt is not three dot-separated parts with a JSON header */
	private static function header(string $jwt): ?array
	{
		$parts = explode('.', $jwt);
		if (count($parts) !== 3) {
			return null;
		}

		$json = base64_decode(strtr($parts[0], '-_', '+/'), true);
		if ($json === false) {
			return null;
		}

		$header = json_decode($json, true);

		return is_array($header) ? $header : null;
	}
}
