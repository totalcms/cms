<?php

declare(strict_types=1);

use DI\Definition\Source\ReflectionBasedAutowiring;
use Psr\Log\AbstractLogger;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\License\Data\LicenseData;
use TotalCMS\Domain\License\Exception\LicenseException;
use TotalCMS\Domain\License\Service\LicenseTokenVerifier;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Domain\License\Service\OfflineLicenseValidator;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpClientInterface;
use TotalCMS\Support\HttpResponse;

// Step A of the signing change. A site gets one of three answers from the
// license server:
//
//   - a token signed RS256 by the license manager: it is verified, and the
//     license facts are taken from the token, not from the unsigned JSON
//   - a token signed HS256 by the old license server: checked as 3.6 checks it
//   - no token: accepted, as 3.6 accepts it
//
// The second and third go away in the release that requires a signed answer.

// The version checks compare against the running version: pin it, so neither
// version.json nor an earlier test in the worker decides them.
beforeEach(function (): void {
	$this->pinnedVersion = pinTotalCmsVersion('3.7.0');
});

afterEach(function (): void {
	restoreTotalCmsVersion($this->pinnedVersion);
});

/** @param array<string,mixed> $overrides */
function signedTestApiAnswer(?string $token, array $overrides = []): array
{
	return array_merge([
		'valid'             => true,
		'trial'             => false,
		'domain'            => 'example.com',
		'edition'           => 'pro',
		'message'           => 'License valid',
		'validationToken'   => $token,
		'updatesValid'      => true,
		'dnsVerified'       => true,
		'versionAuthorized' => true,
	], $overrides);
}

function signedTestConfig(string $domain = 'example.com'): Config
{
	$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->env    = 'prod';
	$config->domain = $domain;

	return $config;
}

/** A license server that gives $answer, and fails the test if it is asked more than $times times. */
function signedTestServer(array $answer, int $times = 1): HttpClientInterface
{
	$http = test()->createMock(HttpClientInterface::class);
	$http->expects(test()->exactly($times))->method('request')->willReturn(new HttpResponse(200, (string)json_encode($answer)));

	return $http;
}

function signedTestCache(?LicenseData $cached = null): CacheManager
{
	$cache = test()->createStub(CacheManager::class);
	$cache->method('getLicenseData')->willReturn($cached);

	return $cache;
}

/** A cached answer, an hour old unless $age says otherwise. */
function signedTestCached(?string $token, string $edition = 'pro', int $age = 3600): LicenseData
{
	return LicenseData::fromArray(['timestamp' => time() - $age] + signedTestApiAnswer($token, ['edition' => $edition, 'message' => 'from the cache']));
}

describe('LicenseValidator with an answer signed by the license manager', function (): void {
	it('takes the license facts from the token, not from the JSON around it', function (): void {
		$token  = signedLicenseToken(data: ['edition' => 'lite', 'updatesValid' => false, 'dnsVerified' => false, 'versionAuthorized' => false, 'allowedVersion' => '3.6.9']);
		$answer = signedTestApiAnswer($token, ['edition' => 'pro', 'updatesValid' => true, 'dnsVerified' => true]);

		$license = licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer($answer))->validateLicense();

		expect($license->edition)->toBe('lite')
			->and($license->valid)->toBeTrue()
			->and($license->updatesValid)->toBeFalse()
			->and($license->dnsVerified)->toBeFalse()
			->and($license->versionAuthorized)->toBeFalse()
			->and($license->allowedVersion)->toBe('3.6.9')
			->and($license->updatesExpireDate)->toBe('2027-06-01 00:00:00')
			->and($license->message)->toBe('License valid')
			->and($license->validationToken)->toBe($token);
	});

	it('is not valid when the token says so, whatever the JSON claims', function (): void {
		$answer = signedTestApiAnswer(signedLicenseToken(data: ['valid' => false]), ['valid' => true]);

		expect(licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer($answer))->validateLicense()->valid)->toBeFalse();
	});

	it('treats a fact the token leaves out as not granted', function (): void {
		$token = signedLicenseToken(['data' => ['edition' => 'pro']]);

		$license = licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer(signedTestApiAnswer($token)))->validateLicense();

		expect($license->valid)->toBeFalse()
			->and($license->updatesValid)->toBeFalse()
			->and($license->dnsVerified)->toBeFalse()
			->and($license->versionAuthorized)->toBeFalse()
			->and($license->registered)->toBeTrue()
			->and($license->entitlements)->toBe([])
			->and($license->edition)->toBe('pro');
	});

	it('reads entitlements from the token', function (): void {
		$token  = signedLicenseToken(data: ['entitlements' => [['product' => 'acme/x', 'updatesUntil' => '2027-01-01', 'scope' => 'license']]]);
		$answer = signedTestApiAnswer($token, ['entitlements' => [['product' => 'forged/y', 'updatesUntil' => null, 'scope' => 'license']]]);

		$license = licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer($answer))->validateLicense();

		expect($license->entitlements)->toHaveCount(1)
			->and($license->entitlements[0]->product)->toBe('acme/x')
			->and($license->entitlements[0]->updatesUntil)->toBe('2027-01-01');
	});

	it('gives the verified claims to the License screen', function (): void {
		$validator = licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer(signedTestApiAnswer(signedLicenseToken())));

		expect($validator->verifiedClaims()?->testingDomains())->toBe(['dev.example.com'])
			->and($validator->verifiedClaims()?->mainDomain())->toBe('example.com')
			->and($validator->verifiedClaims()?->licenseKeyHint())->toBe('ABCD');
	});

	it('accepts a token for the bare domain on a site configured with www and a port', function (): void {
		$validator = licenseValidatorWith(signedTestConfig('www.Example.com:8443'), signedTestCache(), signedTestServer(signedTestApiAnswer(signedLicenseToken())));

		expect($validator->validateLicense()->valid)->toBeTrue();
	});

	it('refuses a token signed by a key it does not trust, and never tries it as an old-server token', function (): void {
		$answer    = signedTestApiAnswer(signedLicenseToken(signWith: 'forger'));
		$validator = licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer($answer));

		expect(static fn () => $validator->validateLicense())
			->toThrow(LicenseException::class, 'License response signature is not valid: License token signature does not match');
		expect($validator->verifiedClaims())->toBeNull();
	});

	it('refuses a token issued to another domain', function (): void {
		$answer = signedTestApiAnswer(signedLicenseToken(['aud' => 'other.com']));

		expect(static fn () => licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer($answer))->validateLicense())
			->toThrow(LicenseException::class, 'issued to another domain');
	});

	// A page asks for the license several times (the sidebar status alone asks
	// six). A refused answer must not mean one request to the server for each.
	it('asks the server once in a request, however often the license is wanted', function (): void {
		$answer    = signedTestApiAnswer(signedLicenseToken(signWith: 'forger'));
		$validator = licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer($answer, times: 1));

		foreach ([1, 2, 3] as $ignored) {
			expect(static fn () => $validator->validateLicense())->toThrow(LicenseException::class, 'signature is not valid');
		}
	});

	it('asks again when a fresh check is forced, or after the stored answer is cleared', function (): void {
		$answer    = signedTestApiAnswer(signedLicenseToken(signWith: 'forger'));
		$validator = licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer($answer, times: 3));

		expect(static fn () => $validator->validateLicense())->toThrow(LicenseException::class);
		expect(static fn () => $validator->validateLicense(true))->toThrow(LicenseException::class);
		$validator->clearCache();
		expect(static fn () => $validator->validateLicense())->toThrow(LicenseException::class);
	});

	it('says in the license log that an answer was refused, when a stored one covers for it', function (): void {
		$logger = new class extends AbstractLogger {
			/** @var list<string> */
			public array $lines = [];

			public function log($level, string|Stringable $message, array $context = []): void
			{
				$this->lines[] = $level . ': ' . $message . ' ' . json_encode($context);
			}
		};
		$loggerFactory = test()->createStub(LoggerFactory::class);
		$loggerFactory->method('channelLogger')->willReturn($logger);
		$offline = test()->createStub(OfflineLicenseValidator::class);
		$offline->method('validate')->willReturn(null);

		$validator = new LicenseValidator(
			signedTestConfig(),
			signedTestCache(signedTestCached(signedLicenseToken(), age: 2 * 86400)),
			signedTestServer(signedTestApiAnswer(signedLicenseToken(signWith: 'forger'))),
			$offline,
			$loggerFactory,
			new LicenseTokenVerifier(licenseTestKeyring()),
		);

		expect($validator->validateLicense()->message)->toBe('from the cache');
		expect(implode("\n", $logger->lines))->toContain('warning: License answer refused')
			->toContain('signature does not match');
	});

	it('keeps the stored answer when a fresh one is refused', function (): void {
		$stored    = signedTestCached(signedLicenseToken(data: ['edition' => 'standard']), age: 2 * 86400);
		$validator = licenseValidatorWith(signedTestConfig(), signedTestCache($stored), signedTestServer(signedTestApiAnswer(signedLicenseToken(signWith: 'forger'))));

		$license = $validator->validateLicense();

		expect($license->edition)->toBe('standard')
			->and($license->message)->toBe('from the cache')
			->and($validator->verifiedClaims()?->data['edition'])->toBe('standard');
	});
});

describe('LicenseValidator with a stored answer', function (): void {
	it('uses a stored answer whose token still verifies, without asking the server', function (): void {
		$validator = licenseValidatorWith(signedTestConfig(), signedTestCache(signedTestCached(signedLicenseToken())), signedTestServer([], times: 0));

		expect($validator->validateLicense()->message)->toBe('from the cache')
			->and($validator->verifiedClaims()?->mainDomain())->toBe('example.com');
	});

	it('takes the facts of a stored answer from its token, so an edited cache gains nothing', function (): void {
		$stored = signedTestCached(signedLicenseToken(data: ['edition' => 'lite']), edition: 'pro');

		$license = licenseValidatorWith(signedTestConfig(), signedTestCache($stored), signedTestServer([], times: 0))->validateLicense();

		expect($license->edition)->toBe('lite')
			->and($license->timestamp)->toBe($stored->timestamp);
	});

	// Ignored, not deleted: when the reason is this server's clock, the stored
	// answer is good again once the clock is right, and the next good answer
	// from the license server replaces it either way.
	it('ignores a stored answer whose token no longer verifies, and asks again', function (): void {
		$cache = test()->createMock(CacheManager::class);
		$cache->method('getLicenseData')->willReturn(signedTestCached(signedLicenseToken(signWith: 'forger')));
		$cache->expects(test()->never())->method('clearLicenseData');
		$cache->expects(test()->once())->method('storeLicenseData');

		$fresh   = signedTestApiAnswer(signedLicenseToken(), ['message' => 'fresh']);
		$license = licenseValidatorWith(signedTestConfig(), $cache, signedTestServer($fresh))->validateLicense();

		expect($license->message)->toBe('fresh');
	});

	it('ignores a stored answer whose token has expired', function (): void {
		$expired = signedLicenseToken(['iat' => time() - 20 * 86400, 'exp' => time() - 6 * 86400]);
		$cache   = test()->createMock(CacheManager::class);
		$cache->method('getLicenseData')->willReturn(signedTestCached($expired));
		$cache->expects(test()->never())->method('clearLicenseData');

		$fresh = signedTestApiAnswer(signedLicenseToken(), ['message' => 'fresh']);

		expect(licenseValidatorWith(signedTestConfig(), $cache, signedTestServer($fresh))->validateLicense()->message)->toBe('fresh');
	});
});

describe('LicenseValidator checks a signed answer against what it can see itself', function (): void {
	// The server decides versionAuthorized for the version a request claims to
	// run. Anyone can ask for a site's domain with an old version number and
	// get a real token, so the site compares the newest version its license
	// covers with the version it is running.
	it('does not authorize a version newer than the license covers, whatever the token says', function (): void {
		$token = signedLicenseToken(data: ['versionAuthorized' => true, 'allowedVersion' => '0.0.1']);

		$license = licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer(signedTestApiAnswer($token)))->validateLicense();

		expect($license->versionAuthorized)->toBeFalse()
			->and($license->allowedVersion)->toBe('0.0.1')
			->and($license->valid)->toBeTrue();
	});

	it('authorizes the running version when the license covers it', function (?string $allowedVersion): void {
		$token = signedLicenseToken(data: ['versionAuthorized' => true, 'allowedVersion' => $allowedVersion]);

		expect(licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer(signedTestApiAnswer($token)))->validateLicense()->versionAuthorized)->toBeTrue();
	})->with(['a newer version is covered' => ['99.0.0'], 'exactly this version' => ['3.7.0'], 'the token names none' => [null]]);

	it('never authorizes a version the server refused', function (): void {
		$token = signedLicenseToken(data: ['versionAuthorized' => false, 'allowedVersion' => '99.0.0']);

		expect(licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer(signedTestApiAnswer($token)))->validateLicense()->versionAuthorized)->toBeFalse();
	});

	it('catches an old-version token put into the stored answer', function (): void {
		$stored = signedTestCached(signedLicenseToken(data: ['versionAuthorized' => true, 'allowedVersion' => '0.0.1']));

		expect(licenseValidatorWith(signedTestConfig(), signedTestCache($stored), signedTestServer([], times: 0))->validateLicense()->versionAuthorized)->toBeFalse();
	});

	// A trial token is good for 14 days. The trial it describes can end sooner.
	it('ends a trial at its signed end date, not when the token expires', function (): void {
		$token = signedLicenseToken(['kind' => 'trial'], ['trial' => true, 'edition' => 'trial', 'trialExpiresAt' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 3600)]);

		$license = licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer(signedTestApiAnswer($token, ['trial' => true])))->validateLicense();

		expect($license->valid)->toBeFalse()
			->and($license->trial)->toBeTrue();
	});

	it('keeps a trial that has not reached its end date', function (): void {
		$token = signedLicenseToken(['kind' => 'trial'], ['trial' => true, 'edition' => 'trial', 'trialExpiresAt' => gmdate('Y-m-d\\TH:i:s\\Z', time() + 3600)]);

		expect(licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer(signedTestApiAnswer($token)))->validateLicense()->valid)->toBeTrue();
	});

	it('ends a stored trial once its end date has passed', function (): void {
		$stored = signedTestCached(signedLicenseToken(['kind' => 'trial'], ['trial' => true, 'trialExpiresAt' => gmdate('Y-m-d\\TH:i:s\\Z', time() - 60)]));

		expect(licenseValidatorWith(signedTestConfig(), signedTestCache($stored), signedTestServer([], times: 0))->validateLicense()->valid)->toBeFalse();
	});

	it('leaves the server\'s verdict alone when the end date cannot be read, or the license is not a trial', function (array $data): void {
		$token = signedLicenseToken(data: $data);

		expect(licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer(signedTestApiAnswer($token)))->validateLicense()->valid)->toBeTrue();
	})->with([
		'a date that is not a date'      => [['trial' => true, 'trialExpiresAt' => 'soon']],
		'no date'                        => [['trial' => true]],
		'a license with a stale date in' => [['trial' => false, 'trialExpiresAt' => '2020-01-01T00:00:00Z']],
	]);
});

describe('LicenseValidator with the old license server', function (): void {
	it('accepts its HS256 token and takes the facts from the JSON, as 3.6 does', function (): void {
		$validator = licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer(signedTestApiAnswer(legacyLicenseToken(), ['edition' => 'standard'])));

		expect($validator->validateLicense()->edition)->toBe('standard')
			->and($validator->validateLicense()->valid)->toBeTrue()
			->and($validator->verifiedClaims())->toBeNull();
	});

	it('refuses an HS256 token signed with another secret', function (): void {
		$answer = signedTestApiAnswer(legacyLicenseToken(secret: 'not-the-secret-not-the-secret-0000'));

		expect(static fn () => licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer($answer))->validateLicense())
			->toThrow(LicenseException::class, 'JWT token validation failed');
	});

	it('refuses an HS256 token that has expired', function (): void {
		$answer = signedTestApiAnswer(legacyLicenseToken(['expiresAt' => date(DATE_ATOM, time() - 60)]));

		expect(static fn () => licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer($answer))->validateLicense())
			->toThrow(LicenseException::class, 'expired');
	});

	it('refuses a token whose header would crash the JWT library, without an error page', function (): void {
		$header = rtrim(strtr(base64_encode('{"alg":"HS256","typ":"JWT","kid":["x"]}'), '+/', '-_'), '=');

		expect(static fn () => licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer(signedTestApiAnswer($header . '.e30.x')))->validateLicense())
			->toThrow(LicenseException::class, 'JWT token validation failed');
	});

	it('refuses a token that is neither kind', function (): void {
		expect(static fn () => licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer(signedTestApiAnswer('test-token')))->validateLicense())
			->toThrow(LicenseException::class, 'JWT token validation failed');
	});

	it('accepts an answer with no token, as 3.6 does', function (): void {
		$validator = licenseValidatorWith(signedTestConfig(), signedTestCache(), signedTestServer(signedTestApiAnswer(null, ['edition' => 'lite'])));

		expect($validator->validateLicense()->edition)->toBe('lite')
			->and($validator->verifiedClaims())->toBeNull();
	});
});

describe('LicenseValidator in the container', function (): void {
	// PHP-DI fills no optional constructor parameter. From 3.5.0 until this
	// test, the offline validator and the logger were optional here, so the
	// container built every site's LicenseValidator without them: an offline
	// license file was never read, and nothing was written to the license log.
	it('is given every dependency, the offline validator among them', function (): void {
		$constructor = (new ReflectionBasedAutowiring())->autowire(LicenseValidator::class)?->getConstructorInjection();
		$declared    = (new ReflectionClass(LicenseValidator::class))->getConstructor()?->getParameters() ?? [];

		expect(array_keys($constructor?->getParameters() ?? []))->toBe(array_keys($declared))
			->and(array_map(static fn (ReflectionParameter $p): string => (string)$p->getType(), $declared))->toContain(OfflineLicenseValidator::class);
	});

	// The same thing seen from outside: a file in the data folder reaches the
	// validator the container builds. The file is not a license, so it is found
	// and refused, which is all this needs: before the fix it was not found.
	it('finds an offline license file through the validator the container builds', function (): void {
		$container = bootstrap()->getContainer();
		$storage   = $container->get(StorageAdapterInterface::class);
		$path      = '.system/' . $container->get(Config::class)->domain . '-offline-license.key';
		$storage->write($path, 'not-a-license');

		try {
			$validator = $container->get(LicenseValidator::class);

			expect($validator->hasOfflineLicense())->toBeTrue()
				->and($validator->getOfflineLicenseError())->not->toBeNull()
				->and($validator->getOfflineLicenseFilename())->toEndWith('-offline-license.key');
		} finally {
			$storage->delete($path);
		}
	});

	it('gives the offline validator every dependency too, the keyring among them', function (): void {
		$constructor = (new ReflectionBasedAutowiring())->autowire(OfflineLicenseValidator::class)?->getConstructorInjection();
		$declared    = (new ReflectionClass(OfflineLicenseValidator::class))->getConstructor()?->getParameters() ?? [];

		expect(array_keys($constructor?->getParameters() ?? []))->toBe(array_keys($declared));
	});
});
