<?php

declare(strict_types=1);

use Firebase\JWT\JWT;
use Psr\Log\NullLogger;
use TotalCMS\Domain\License\Repository\OfflineLicenseRepository;
use TotalCMS\Domain\License\Service\LicenseKeyring;
use TotalCMS\Domain\License\Service\OfflineLicenseValidator;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Support\Version;

// Offline licences are the air-gapped path: a signed JWT dropped on disk that
// grants Pro/Enterprise without the licence server ever being contacted. The
// only thing standing between that and a free licence is the RS256 signature
// check, so the test that matters most here is that a token we sign ourselves
// is refused.
//
// The first half signs with keys the validator does not trust, as the site's
// own validator is built. The second half ("Past the signature") hands the
// validator a test key pair, to reach the checks a forged token never gets to.

// The updates and version checks compare against this release's version and
// date: pin them, so neither version.json nor an earlier test in the worker
// decides them.
beforeEach(function (): void {
	$this->pinnedVersion = pinTotalCmsVersion('3.7.0', '2026-01-15');
});

afterEach(function (): void {
	restoreTotalCmsVersion($this->pinnedVersion);
});

/**
 * Sign a token with a freshly generated key — deliberately NOT the key the
 * validator trusts.
 *
 * @param array<string,mixed> $claims
 */
function offlineLicenseForgedToken(array $claims): string
{
	$key = openssl_pkey_new([
		'private_key_type' => OPENSSL_KEYTYPE_RSA,
		'private_key_bits' => 2048,
	]);
	openssl_pkey_export($key, $pem);

	return JWT::encode($claims, $pem, 'RS256');
}

/**
 * @param string|null $token what the repository hands back (null = no file)
 */
function offlineLicenseValidator(
	?string $token,
	string $domain = 'example.test',
	bool $exists = true,
	?OfflineLicenseRepository &$repo = null,
): OfflineLicenseValidator {
	$repo = test()->createMock(OfflineLicenseRepository::class);
	$repo->method('read')->willReturn($token);
	$repo->method('exists')->willReturn($exists);
	$repo->method('getExpectedFilename')->willReturn('example.test-offline-license.key');
	$repo->method('getUploadDirectory')->willReturn('/data/.system');

	$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->domain = $domain;

	$loggerFactory = test()->createStub(LoggerFactory::class);
	$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

	return new OfflineLicenseValidator($repo, $config, $loggerFactory, new LicenseKeyring());
}

describe('OfflineLicenseValidator signature enforcement', function (): void {
	it('refuses a licence signed with a key it does not trust', function (): void {
		// The whole security model in one assertion: anyone can produce a
		// well-formed token with perfect claims, and it must still be worthless.
		$forged = offlineLicenseForgedToken([
			'type'              => 'offline',
			'domain'            => 'example.test',
			'edition'           => 'enterprise',
			'updatesValidUntil' => '2099-01-01',
			'licenseKey'        => 'FORGED-KEY',
		]);

		expect(offlineLicenseValidator($forged)->validate())->toBeNull();
	});

	it('throws rather than returning a licence when validateToken gets a forged token', function (): void {
		$forged = offlineLicenseForgedToken([
			'type'    => 'offline',
			'domain'  => 'example.test',
			'edition' => 'pro',
		]);

		expect(fn () => offlineLicenseValidator(null)->validateToken($forged))
			->toThrow(Exception::class);
	});

	it('refuses a token that is not a JWT at all', function (): void {
		expect(offlineLicenseValidator('this-is-not-a-token')->validate())->toBeNull();
	});

	it('refuses an unsigned "none" algorithm token', function (): void {
		// alg=none is the classic JWT bypass; Firebase\JWT rejects it, but this
		// pins the behaviour so a library swap cannot quietly reintroduce it.
		$payload = rtrim(strtr(base64_encode((string)json_encode([
			'type' => 'offline', 'domain' => 'example.test', 'edition' => 'enterprise',
		])), '+/', '-_'), '=');
		$header  = rtrim(strtr(base64_encode((string)json_encode(['alg' => 'none', 'typ' => 'JWT'])), '+/', '-_'), '=');

		expect(offlineLicenseValidator("$header.$payload.")->validate())->toBeNull();
	});
});

describe('OfflineLicenseValidator when no licence is present', function (): void {
	it('reports no offline licence and validates to null', function (): void {
		$validator = offlineLicenseValidator(null, exists: false);

		expect($validator->hasOfflineLicense())->toBeFalse();
		expect($validator->validate())->toBeNull();
	});

	it('reports an offline licence exists when the repository says so', function (): void {
		expect(offlineLicenseValidator(null, exists: true)->hasOfflineLicense())->toBeTrue();
	});

	it('returns null details when there is no file', function (): void {
		expect(offlineLicenseValidator(null)->getDetails())->toBeNull();
	});
});

describe('OfflineLicenseValidator::getDetails', function (): void {
	it('reports the failure instead of throwing when the token will not decode', function (): void {
		// getDetails() is display-only — the admin screen still needs to render
		// something when the file is corrupt.
		$details = offlineLicenseValidator('garbage')->getDetails();

		expect($details)->toBeArray();
		expect($details['valid'])->toBeFalse();
		expect($details['error'] ?? '')->not->toBe('');
	});
});

describe('OfflineLicenseValidator caching', function (): void {
	it('reads the licence file once however many times validate() is called', function (): void {
		// validate() runs on license-checked requests; re-reading and
		// re-verifying RSA on every call would be wasted work.
		$repo = test()->createMock(OfflineLicenseRepository::class);
		$repo->expects(test()->once())->method('read')->willReturn(null);

		$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->domain = 'example.test';
		$loggerFactory  = test()->createStub(LoggerFactory::class);
		$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

		$validator = new OfflineLicenseValidator($repo, $config, $loggerFactory, new LicenseKeyring());

		expect($validator->validate())->toBeNull();
		expect($validator->validate())->toBeNull();
		expect($validator->validate())->toBeNull();
	});

	it('caches a rejected token too, so a bad file is not re-verified per call', function (): void {
		$repo = test()->createMock(OfflineLicenseRepository::class);
		$repo->expects(test()->once())->method('read')->willReturn('garbage');

		$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->domain = 'example.test';
		$loggerFactory  = test()->createStub(LoggerFactory::class);
		$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

		$validator = new OfflineLicenseValidator($repo, $config, $loggerFactory, new LicenseKeyring());

		expect($validator->validate())->toBeNull();
		expect($validator->validate())->toBeNull();
	});

	it('caches details lookups as well', function (): void {
		$repo = test()->createMock(OfflineLicenseRepository::class);
		$repo->expects(test()->once())->method('read')->willReturn(null);

		$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->domain = 'example.test';
		$loggerFactory  = test()->createStub(LoggerFactory::class);
		$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

		$validator = new OfflineLicenseValidator($repo, $config, $loggerFactory, new LicenseKeyring());

		expect($validator->getDetails())->toBeNull();
		expect($validator->getDetails())->toBeNull();
	});
});

describe('OfflineLicenseValidator path helpers', function (): void {
	it('surfaces where the operator should put the licence file', function (): void {
		$validator = offlineLicenseValidator(null);

		expect($validator->getExpectedFilename())->toBe('example.test-offline-license.key');
		expect($validator->getExpectedDirectory())->toBe('/data/.system');
	});
});

describe('OfflineLicenseValidator::getValidationError', function (): void {
	// The dashboard shows this ahead of every other licence status: once a
	// file is on disk, the online/cached data the validator fell back to is
	// not what the operator installed, and its warnings (DNS verification)
	// are noise on an air-gapped site.
	it('explains why a token was rejected', function (): void {
		$validator = offlineLicenseValidator(offlineLicenseForgedToken([
			'type'    => 'offline',
			'domain'  => 'example.test',
			'edition' => 'pro',
		]));

		expect($validator->validate())->toBeNull();
		expect($validator->getValidationError())->toBeString()->not->toBe('');
	});

	it('is null when there is no file', function (): void {
		expect(offlineLicenseValidator(null)->getValidationError())->toBeNull();
	});

	it('runs the validation itself when nothing has asked for it yet', function (): void {
		expect(offlineLicenseValidator('garbage')->getValidationError())->not->toBeNull();
	});
});

// ─── Past the signature ──────────────────────────────────────────────────────
// The validator takes the key to verify with as its last constructor argument
// (the site never passes one, and so uses its own). With a key pair made here,
// a test can sign a token the validator accepts, and so reach everything that
// runs after the signature: the type, domain, edition, update and version checks.

/**
 * A key pair for this process: [private PEM, public PEM]. Made once, since
 * each RSA key takes a noticeable fraction of a second.
 *
 * @return array{0: string, 1: string}
 */
function offlineSigningKeys(): array
{
	static $pair = null;
	if ($pair === null) {
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
		openssl_pkey_export($key, $private);
		$pair = [$private, (string)openssl_pkey_get_details($key)['key']];
	}

	return $pair;
}

/**
 * A token signed with offlineSigningKeys(), with claims that pass every check
 * for example.test unless $claims changes them. A claim set to null is left out.
 *
 * @param array<string,mixed> $claims
 */
function offlineSignedToken(array $claims = []): string
{
	$claims = array_filter(array_merge([
		'type'              => 'offline',
		'domain'            => 'example.test',
		'edition'           => 'pro',
		'licenseKey'        => 'T3-OFFLINE-1',
		'updatesValidUntil' => '2099-12-31',
		'issuedAt'          => '2026-01-01',
	], $claims), static fn (mixed $value): bool => $value !== null);

	return JWT::encode($claims, offlineSigningKeys()[0], 'RS256');
}

/** A validator that trusts offlineSigningKeys() and reads $token from its file. */
function trustingOfflineValidator(?string $token, string $domain = 'example.test'): OfflineLicenseValidator
{
	$repo = test()->createStub(OfflineLicenseRepository::class);
	$repo->method('read')->willReturn($token);

	$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->domain = $domain;

	$loggerFactory = test()->createStub(LoggerFactory::class);
	$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

	return new OfflineLicenseValidator($repo, $config, $loggerFactory, new LicenseKeyring(['tcms-offline-2025' => offlineSigningKeys()[1]]));
}

/**
 * Run $test with Version::date() returning null, as it does when version.json
 * fails its own signature check, and put the real answer back after.
 */
function withUnverifiableVersionDate(Closure $test): void
{
	$valid = new ReflectionProperty(Version::class, 'valid');
	$saved = $valid->getValue();
	$valid->setValue(null, false);
	try {
		$test();
	} finally {
		$valid->setValue(null, $saved);
	}
}

describe('OfflineLicenseValidator on a license it can verify', function (): void {
	it('grants the edition in a license for this domain', function (): void {
		$license = trustingOfflineValidator(offlineSignedToken(['edition' => 'enterprise']))->validate();

		expect($license)->not->toBeNull()
			->and($license->valid)->toBeTrue()
			->and($license->trial)->toBeFalse()
			->and($license->domain)->toBe('example.test')
			->and($license->edition)->toBe('enterprise')
			->and($license->dnsVerified)->toBeTrue()
			->and($license->updatesValid)->toBeTrue()
			->and($license->message)->toBe('Offline license active. Updates valid until 2099-12-31.');
	});

	it('refuses a token that is not an offline license', function (?string $type): void {
		$validator = trustingOfflineValidator(offlineSignedToken(['type' => $type]));

		expect($validator->validate())->toBeNull()
			->and($validator->getValidationError())->toBe('Not an offline license token');
	})->with(['an online token' => 'online', 'no type' => null]);

	it('refuses a license for another domain and says which', function (): void {
		$validator = trustingOfflineValidator(offlineSignedToken(['domain' => 'other.test']));

		expect($validator->validate())->toBeNull()
			->and($validator->getValidationError())
			->toBe("Domain mismatch: license is for 'other.test', but current domain is 'example.test'");
	});

	it('refuses a license that names no domain', function (): void {
		$validator = trustingOfflineValidator(offlineSignedToken(['domain' => null]));

		expect($validator->validate())->toBeNull()
			->and($validator->getValidationError())
			->toBe("Domain mismatch: license names no domain, but current domain is 'example.test'");
	});

	it('refuses an edition below Pro', function (?string $edition, string $named): void {
		$validator = trustingOfflineValidator(offlineSignedToken(['edition' => $edition]));

		expect($validator->validate())->toBeNull()
			->and($validator->getValidationError())->toBe("Edition '{$named}' is not eligible for offline license");
	})->with([
		'standard'   => ['standard', 'standard'],
		'lite'       => ['lite', 'lite'],
		'trial'      => ['trial', 'trial'],
		'no edition' => [null, 'unknown'],
	]);

	it('marks updates expired when this release is newer than the license allows', function (): void {
		$license = trustingOfflineValidator(offlineSignedToken(['updatesValidUntil' => '2001-01-01']))->validate();

		expect($license)->not->toBeNull()
			->and($license->valid)->toBeTrue()
			->and($license->updatesValid)->toBeFalse()
			->and($license->versionAuthorized)->toBeFalse()
			->and($license->message)->toBe(
				'Offline license active. Updates expired on 2001-01-01. This version (' . Version::date() . ') requires renewal.'
			);
	});

	it('counts updates as expired when the license gives no end date', function (): void {
		$license = trustingOfflineValidator(offlineSignedToken(['updatesValidUntil' => null]))->validate();

		expect($license->updatesValid)->toBeFalse()
			->and($license->message)->toBe('Offline license active. Updates status unknown.');
	});

	it('counts updates as expired when the end date is not a date', function (): void {
		expect(trustingOfflineValidator(offlineSignedToken(['updatesValidUntil' => 'soon']))->validate()->updatesValid)->toBeFalse();
	});

	it('gives the benefit of the doubt when this release date cannot be verified', function (): void {
		// version.json failing its signature must not lock a paying customer out.
		withUnverifiableVersionDate(function (): void {
			$license = trustingOfflineValidator(offlineSignedToken(['updatesValidUntil' => '2001-01-01']))->validate();

			expect($license->updatesValid)->toBeTrue();
		});
	});

	it('says the status is unknown when updates are expired and the release date cannot be read', function (): void {
		withUnverifiableVersionDate(function (): void {
			$license = trustingOfflineValidator(offlineSignedToken(['updatesValidUntil' => null]))->validate();

			expect($license->message)->toBe('Offline license active. Updates status unknown.');
		});
	});

	it('authorizes versions up to the one the license allows', function (string $allowed, bool $authorized): void {
		$license = trustingOfflineValidator(offlineSignedToken([
			'allowedVersion'    => $allowed,
			'updatesValidUntil' => '2001-01-01',
		]))->validate();

		expect($license->versionAuthorized)->toBe($authorized)
			->and($license->allowedVersion)->toBe($allowed);
	})->with([
		// An allowed version outranks the updates date either way.
		'a later version'   => ['99.0.0', true],
		'an older version'  => ['3.0.0', false],
	]);

	it('keeps a license it accepted for the rest of the request', function (): void {
		$validator = trustingOfflineValidator(offlineSignedToken());

		expect($validator->validate())->toBe($validator->validate())
			->and($validator->getValidationError())->toBeNull();
	});
});

describe('OfflineLicenseValidator::getDetails on a license it can verify', function (): void {
	it('describes the license for the license manager page', function (): void {
		$details = trustingOfflineValidator(offlineSignedToken(['allowedVersion' => '3.9.0']))->getDetails();

		expect($details)->toBe([
			'valid'             => true,
			'domain'            => 'example.test',
			'domainMatch'       => true,
			'currentDomain'     => 'example.test',
			'edition'           => 'pro',
			'licenseKey'        => 'T3-OFFLINE-1',
			'updatesValidUntil' => '2099-12-31',
			'updatesValid'      => true,
			'allowedVersion'    => '3.9.0',
			'issuedAt'          => '2026-01-01',
			'type'              => 'offline',
		]);
	});

	it('shows a license for another domain as not valid here, with both domains', function (): void {
		$details = trustingOfflineValidator(offlineSignedToken(['domain' => 'other.test']))->getDetails();

		expect($details['valid'])->toBeFalse()
			->and($details['domainMatch'])->toBeFalse()
			->and($details['domain'])->toBe('other.test')
			->and($details['currentDomain'])->toBe('example.test');
	});

	it('fills in what a sparse license leaves out', function (): void {
		$details = trustingOfflineValidator(offlineSignedToken([
			'domain'            => null, 'edition' => null, 'licenseKey' => null, 'type' => null,
			'updatesValidUntil' => null, 'issuedAt' => null,
		]))->getDetails();

		expect($details)->toMatchArray([
			'valid'             => false,
			'domain'            => 'unknown',
			'edition'           => 'unknown',
			'licenseKey'        => 'unknown',
			'type'              => 'unknown',
			'updatesValidUntil' => null,
			'updatesValid'      => false,
			'allowedVersion'    => null,
			'issuedAt'          => null,
		]);
	});
});

it('trusts only its own key on a real site', function (): void {
	// The container passes no key, so a license signed with any other one,
	// ours included, is refused there.
	$app       = bootstrap();
	$validator = $app->getContainer()->get(OfflineLicenseValidator::class);

	expect(fn () => $validator->validateToken(offlineSignedToken()))->toThrow(Exception::class);
});

allowMocksWithoutExpectations();

describe('OfflineLicenseValidator and the keyring', function (): void {
	/** A validator whose keyring holds the first offline key and one newer key, both test pairs. */
	function twoKeyOfflineValidator(string $token): OfflineLicenseValidator
	{
		$repo = test()->createStub(OfflineLicenseRepository::class);
		$repo->method('read')->willReturn($token);

		$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->domain = 'example.test';

		$loggerFactory = test()->createStub(LoggerFactory::class);
		$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

		return new OfflineLicenseValidator($repo, $config, $loggerFactory, new LicenseKeyring([
			'tcms-offline-2025' => offlineSigningKeys()[1],
			'tcms-2026-a'       => licenseTestKeys('newer')['public'],
		]));
	}

	/** @param array<string,mixed> $claims */
	function offlineTokenWithKid(string $kid, string $signWith, array $claims = []): string
	{
		return JWT::encode(array_merge([
			'type'              => 'offline',
			'domain'            => 'example.test',
			'edition'           => 'pro',
			'updatesValidUntil' => '2099-01-01',
		], $claims), licenseTestKeys($signWith)['private'], 'RS256', $kid);
	}

	it('checks a file that names a key id with that key', function (): void {
		expect(twoKeyOfflineValidator(offlineTokenWithKid('tcms-2026-a', 'newer'))->validate()?->edition)->toBe('pro');
	});

	it('still checks a file with no key id against the first offline key', function (): void {
		expect(twoKeyOfflineValidator(offlineSignedToken())->validate()?->valid)->toBeTrue();
	});

	it('refuses a file that names a key this site does not hold', function (): void {
		$validator = twoKeyOfflineValidator(offlineTokenWithKid('tcms-2031-z', 'newer'));

		expect($validator->validate())->toBeNull()
			->and($validator->getValidationError())->toBe('License is signed with an unknown key');
	});

	it('refuses a file that names one key and is signed by the other key the site holds', function (): void {
		// Signed with the first offline key, but naming the newer one.
		$token = JWT::encode(['type' => 'offline', 'domain' => 'example.test', 'edition' => 'pro'], offlineSigningKeys()[0], 'RS256', 'tcms-2026-a');

		$validator = twoKeyOfflineValidator($token);

		expect($validator->validate())->toBeNull()
			->and($validator->getValidationError())->toContain('Signature verification failed');
	});

	it('does not repeat a strange key id in the message it shows the admin', function (): void {
		$validator = twoKeyOfflineValidator(offlineTokenWithKid('<b>x</b>', 'newer'));

		expect($validator->validate())->toBeNull()
			->and($validator->getValidationError())->toBe('License is signed with an unknown key')
			->and($validator->getDetails()['error'] ?? '')->not->toContain('<b>');
	});

	it('refuses a file whose header would crash the JWT library, without an error page', function (): void {
		$header    = rtrim(strtr(base64_encode('{"alg":"RS256","typ":"JWT","kid":["k1"]}'), '+/', '-_'), '=');
		$validator = twoKeyOfflineValidator($header . '.e30.x');

		expect($validator->validate())->toBeNull()
			->and($validator->getValidationError())->not->toBeNull()
			->and($validator->getDetails()['valid'] ?? null)->toBeFalse();
	});

	it('refuses a file with no key id that is signed by a newer key', function (): void {
		$token = JWT::encode(['type' => 'offline', 'domain' => 'example.test', 'edition' => 'pro'], licenseTestKeys('newer')['private'], 'RS256');

		expect(twoKeyOfflineValidator($token)->validate())->toBeNull();
	});

	it('reads the paid products written into the file', function (): void {
		$token = offlineTokenWithKid('tcms-2026-a', 'newer', [
			'entitlements' => [['product' => 'totalcms/commerce', 'updatesUntil' => '2027-01-01', 'scope' => 'license']],
		]);

		$license = twoKeyOfflineValidator($token)->validate();

		expect($license?->entitlements)->toHaveCount(1)
			->and($license?->entitlements[0]->product)->toBe('totalcms/commerce')
			->and($license?->entitlements[0]->updatesUntil)->toBe('2027-01-01');
	});

	it('has no paid products when the file names none', function (): void {
		expect(twoKeyOfflineValidator(offlineSignedToken())->validate()?->entitlements)->toBe([]);
	});
});
