<?php

declare(strict_types=1);

use Firebase\JWT\JWT;
use TotalCMS\Domain\License\Data\LicenseTokenClaims;
use TotalCMS\Domain\License\Exception\LicenseException;
use TotalCMS\Domain\License\Service\LicenseKeyring;
use TotalCMS\Domain\License\Service\LicenseTokenVerifier;

// A signed answer from the license manager is the only proof a site has that
// its license is real. Every test here is one way a token can be wrong, and
// each must be refused: a forger gets to choose everything except the
// signature.

function licenseVerifier(?LicenseKeyring $keys = null, ?int $now = null): LicenseTokenVerifier
{
	return new LicenseTokenVerifier(
		$keys ?? licenseTestKeyring(),
		$now === null ? null : static fn (): int => $now,
	);
}

describe('LicenseTokenVerifier::verify', function (): void {
	it('returns the claims of a good token', function (): void {
		$claims = licenseVerifier()->verify(signedLicenseToken(), 'example.com');

		expect($claims)->toBeInstanceOf(LicenseTokenClaims::class)
			->and($claims->kind)->toBe('license')
			->and($claims->domain)->toBe('example.com')
			->and($claims->expiresAt - $claims->issuedAt)->toBe(1209600)
			->and($claims->data['edition'])->toBe('pro')
			->and($claims->mainDomain())->toBe('example.com')
			->and($claims->testingDomains())->toBe(['dev.example.com'])
			->and($claims->testingDomainLimit())->toBe(2)
			->and($claims->licenseKeyHint())->toBe('ABCD')
			->and($claims->trialExpiresAt())->toBeNull();
	});

	it('refuses a token it cannot trust', function (Closure $token, string $why): void {
		expect(static fn () => licenseVerifier()->verify($token(), 'example.com'))
			->toThrow(LicenseException::class, $why);
	})->with([
		'an unknown kid'            => [static fn (): string => signedLicenseToken(kid: 'other-kid'), 'unknown key'],
		'no kid'                    => [static fn (): string => signedLicenseToken(kid: null), 'names no key'],
		'signed by another key'     => [static fn (): string => signedLicenseToken(signWith: 'other-kid'), 'signature'],
		'an HS256 token'            => [static fn (): string => legacyLicenseToken(), 'RS256'],
		'another domain'            => [static fn (): string => signedLicenseToken(['aud' => 'evil.com']), 'another domain'],
		'no aud'                    => [static fn (): string => signedLicenseToken(['aud' => null]), 'another domain'],
		'the wrong issuer'          => [static fn (): string => signedLicenseToken(['iss' => 'evil.com']), 'issuer'],
		'a kind not asked for'      => [static fn (): string => signedLicenseToken(['kind' => 'whoami']), 'kind'],
		'no exp'                    => [static fn (): string => signedLicenseToken(['exp' => null]), 'expiry'],
		'no iat'                    => [static fn (): string => signedLicenseToken(['iat' => null]), 'issue time'],
		'data that is not a map'    => [static fn (): string => signedLicenseToken(['data' => 'valid']), 'no license data'],
		'garbage'                   => [static fn (): string => 'not-a-token', 'not a signed token'],
		'an empty string'           => [static fn (): string => '', 'not a signed token'],
		'iat ahead, behind an nbf'  => [static fn (): string => signedLicenseToken(['nbf' => time() - 60, 'iat' => time() + 900]), 'future'],
		'a kid that is a list'      => [static fn (): string => rtrim(strtr(base64_encode('{"alg":"RS256","typ":"JWT","kid":["test-kid"]}'), '+/', '-_'), '=') . '.e30.x', 'names no key'],
		'alg none'                  => [static fn (): string => rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT","kid":"test-kid"}'), '+/', '-_'), '=') . '.e30.', 'RS256'],
	]);

	// The first offline key signs offline license files and nothing else. If it
	// could also sign an online answer, the oldest key, which has to stay
	// usable for old offline files, would be able to make any license.
	it('refuses a token signed with the offline file key, though the keyring holds it', function (): void {
		$keys  = licenseTestKeyring('tcms-offline-2025', 'test-kid');
		$token = signedLicenseToken(kid: 'tcms-offline-2025');

		expect($keys->publicKey('tcms-offline-2025'))->not->toBeNull();
		expect(static fn () => licenseVerifier($keys)->verify($token, 'example.com'))
			->toThrow(LicenseException::class, 'offline license files only');
	});

	it('refuses to compare against a site domain that normalizes to nothing', function (string $siteDomain): void {
		expect(static fn () => licenseVerifier()->verify(signedLicenseToken(['aud' => '']), $siteDomain))
			->toThrow(LicenseException::class, 'no domain');
	})->with(['empty' => [''], 'a dot' => ['.'], 'a bare scheme' => ['http://'], 'spaces' => ['   ']]);

	it('refuses every token when the keyring is empty', function (): void {
		expect(static fn () => licenseVerifier(new LicenseKeyring([]))->verify(signedLicenseToken(), 'example.com'))
			->toThrow(LicenseException::class, 'unknown key');
	});

	it('allows a clock that is up to five minutes off, and no more', function (): void {
		$now = 1_800_000_000;

		$expired = static fn (int $secondsAgo): string => signedLicenseToken(['iat' => $now - 5000, 'exp' => $now - $secondsAgo]);
		expect(licenseVerifier(now: $now)->verify($expired(299), 'example.com')->kind)->toBe('license');
		expect(static fn () => licenseVerifier(now: $now)->verify($expired(301), 'example.com'))
			->toThrow(LicenseException::class, 'expired');

		$issuedIn = static fn (int $seconds): string => signedLicenseToken(['iat' => $now + $seconds, 'exp' => $now + 5000]);
		expect(licenseVerifier(now: $now)->verify($issuedIn(299), 'example.com')->kind)->toBe('license');
		expect(static fn () => licenseVerifier(now: $now)->verify($issuedIn(400), 'example.com'))
			->toThrow(LicenseException::class, 'future');
	});

	it('leaves the JWT library\'s clock as it found it', function (): void {
		JWT::$timestamp = 123;
		JWT::$leeway    = 7;

		try {
			licenseVerifier(now: time())->verify(signedLicenseToken(), 'example.com');
			expect(JWT::$timestamp)->toBe(123)->and(JWT::$leeway)->toBe(7);

			// A bad signature fails inside the library, after the clock was set.
			expect(static fn () => licenseVerifier(now: time())->verify(signedLicenseToken(signWith: 'other-kid'), 'example.com'))
				->toThrow(LicenseException::class, 'signature does not match');
			expect(JWT::$timestamp)->toBe(123)->and(JWT::$leeway)->toBe(7);
		} finally {
			JWT::$timestamp = null;
			JWT::$leeway    = 0;
		}
	});

	it('accepts only the kinds it is asked for', function (): void {
		$trial = signedLicenseToken(['kind' => 'trial']);

		expect(licenseVerifier()->verify($trial, 'example.com')->kind)->toBe('trial')
			->and(licenseVerifier()->verify(signedLicenseToken(['kind' => 'whoami']), 'example.com', ['whoami'])->kind)->toBe('whoami');
		expect(static fn () => licenseVerifier()->verify($trial, 'example.com', ['license']))
			->toThrow(LicenseException::class, 'kind');
	});

	// The license manager puts the normalized domain in `aud`. A site's own
	// domain comes from the Host header or config, so it is normalized the same
	// way before the two are compared. This table is shared with the license
	// manager's DomainNameTest (its spec, "The same rule runs in T3"): a change
	// to one is a change to both.
	it('matches the site domain to aud the way the license manager normalizes it', function (string $siteDomain, string $aud): void {
		expect(LicenseTokenVerifier::normalizeDomain($siteDomain))->toBe($aud)
			->and(licenseVerifier()->verify(signedLicenseToken(['aud' => $aud]), $siteDomain)->domain)->toBe($aud);
	})->with([
		'uppercase'            => ['Example.COM', 'example.com'],
		'spaces around it'     => [' example.com ', 'example.com'],
		'www'                  => ['www.example.com', 'example.com'],
		'only one www'         => ['www.www.example.com', 'www.example.com'],
		'a port'               => ['example.com:8443', 'example.com'],
		'a trailing dot'       => ['example.com.', 'example.com'],
		'a scheme and a path'  => ['https://www.Example.com/admin', 'example.com'],
		'an IDN'               => ['münchen.de', 'xn--mnchen-3ya.de'],
		'an IDN with ß'        => ['faß.de', 'xn--fa-hia.de'],
		'a URL in the query'   => ['example.com/path?u=http://evil.com', 'example.com'],
		'a subdomain'          => ['shop.example.co.uk', 'shop.example.co.uk'],
	]);

	it('does not treat a www token as good for the bare domain\'s neighbour', function (): void {
		expect(static fn () => licenseVerifier()->verify(signedLicenseToken(['aud' => 'example.com']), 'www2.example.com'))
			->toThrow(LicenseException::class, 'another domain');
	});
});

describe('LicenseTokenVerifier::algorithm', function (): void {
	it('reads the algorithm from the header without verifying anything', function (): void {
		expect(LicenseTokenVerifier::algorithm(signedLicenseToken(signWith: 'other-kid')))->toBe('RS256')
			->and(LicenseTokenVerifier::algorithm(legacyLicenseToken(secret: 'not-the-secret-not-the-secret-0000')))->toBe('HS256');
	});

	it('answers null for anything else', function (string $token): void {
		expect(LicenseTokenVerifier::algorithm($token))->toBeNull();
	})->with([
		'garbage'      => ['garbage'],
		'empty'        => [''],
		'three dots'   => ['..'],
		'alg none'     => [rtrim(strtr(base64_encode('{"alg":"none"}'), '+/', '-_'), '=') . '.e30.'],
		'not json'     => [rtrim(strtr(base64_encode('nope'), '+/', '-_'), '=') . '.e30.x'],
		'alg a number' => [rtrim(strtr(base64_encode('{"alg":5}'), '+/', '-_'), '=') . '.e30.x'],
	]);
});
