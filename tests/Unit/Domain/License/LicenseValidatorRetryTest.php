<?php

declare(strict_types=1);

use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\License\Data\LicenseData;
use TotalCMS\Domain\License\Exception\LicenseException;
use TotalCMS\Domain\License\Exception\UnknownDomainException;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpClientInterface;
use TotalCMS\Support\HttpResponse;

// When the license server cannot be reached, or its answer is refused, every
// request that needs the license would ask it again. During a fault on the
// server that is every site at once, on every request. So after a failed
// attempt a site waits five minutes before it asks again, and uses its stored
// answer meanwhile. Asking on purpose (the License Manager page, the emergency
// cache clear) does not wait.

/**
 * A license cache that remembers, so one test can play several requests.
 * $state is an object so that every closure in a test sees the same one:
 * `license` (?LicenseData) and `pause` (?array{until:int, reason:string}).
 */
function retryTestCache(ArrayObject $state): CacheManager
{
	$state['license'] ??= null;
	$state['pause'] ??= null;

	$cache = test()->createStub(CacheManager::class);
	$cache->method('getLicenseData')->willReturnCallback(static function () use ($state): ?LicenseData {
		return $state['license'];
	});
	$cache->method('storeLicenseData')->willReturnCallback(static function (string $key, mixed $data) use ($state): bool {
		$state['license'] = $data;

		return true;
	});
	$cache->method('clearLicenseData')->willReturnCallback(static function () use ($state): bool {
		$state['license'] = null;
		$state['pause']   = null;

		return true;
	});
	$cache->method('pauseLicenseChecks')->willReturnCallback(static function (string $key, int $seconds, string $reason) use ($state): bool {
		$state['pause'] = ['until' => time() + $seconds, 'reason' => $reason];

		return true;
	});
	$cache->method('licenseCheckPause')->willReturnCallback(static function () use ($state): ?array {
		return $state['pause'];
	});

	return $cache;
}

function retryTestConfig(string $domain = 'example.com'): Config
{
	$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->env    = 'prod';
	$config->domain = $domain;

	return $config;
}

/** A license server that is asked exactly $times times, and answers $answer, or fails when $answer is null. */
function retryTestServer(?array $answer, int $times): HttpClientInterface
{
	$http   = test()->createMock(HttpClientInterface::class);
	$called = $http->expects(test()->exactly($times))->method('request');
	$answer === null
		? $called->willThrowException(new RuntimeException('Connection timed out'))
		: $called->willReturn(new HttpResponse(200, (string)json_encode($answer)));

	return $http;
}

/** A new request: a new validator over the same stored state. */
function retryTestRequest(ArrayObject $state, HttpClientInterface $server): LicenseValidator
{
	return licenseValidatorWith(retryTestConfig(), retryTestCache($state), $server);
}

function retryTestAnswer(?string $token, string $message = 'License valid'): array
{
	return ['valid' => true, 'trial' => false, 'domain' => 'example.com', 'edition' => 'pro', 'message' => $message, 'validationToken' => $token, 'updatesValid' => true];
}

function retryTestStored(int $age): LicenseData
{
	return LicenseData::fromArray(['timestamp' => time() - $age] + retryTestAnswer(signedLicenseToken(), 'stored'));
}

describe('LicenseValidator waits before it asks the license server again', function (): void {
	it('does not ask again in the next request after an answer was refused', function (): void {
		$state   = new ArrayObject();
		$refused = retryTestAnswer(signedLicenseToken(signWith: 'forger'));

		expect(static fn () => retryTestRequest($state, retryTestServer($refused, times: 1))->validateLicense())
			->toThrow(LicenseException::class, 'signature does not match');

		expect($state['pause']['until'] ?? 0)->toBeGreaterThan(time() + 290)->toBeLessThanOrEqual(time() + 300);

		// The next request: the server is not asked, and the reason is still given.
		expect(static fn () => retryTestRequest($state, retryTestServer($refused, times: 0))->validateLicense())
			->toThrow(LicenseException::class, 'signature does not match');
	});

	it('does not ask again after the server could not be reached', function (): void {
		$state = new ArrayObject();

		expect(static fn () => retryTestRequest($state, retryTestServer(null, times: 1))->validateLicense())
			->toThrow(LicenseException::class, 'Connection timed out');
		expect(static fn () => retryTestRequest($state, retryTestServer(null, times: 0))->validateLicense())
			->toThrow(LicenseException::class, 'Connection timed out');
	});

	it('uses the stored answer while it waits', function (): void {
		$state = new ArrayObject(['license' => retryTestStored(age: 2 * 86400)]);

		expect(retryTestRequest($state, retryTestServer(null, times: 1))->validateLicense()->message)->toBe('stored');
		expect(retryTestRequest($state, retryTestServer(null, times: 0))->validateLicense()->message)->toBe('stored');
	});

	it('asks at once when a fresh check is forced', function (): void {
		$state = new ArrayObject(['license' => retryTestStored(age: 2 * 86400)]);
		retryTestRequest($state, retryTestServer(null, times: 1))->validateLicense();

		$fresh = retryTestRequest($state, retryTestServer(retryTestAnswer(signedLicenseToken(), 'fresh'), times: 1))->validateLicense(forceRefresh: true);

		expect($fresh->message)->toBe('fresh');
		// The fresh answer is used from now on, so the wait no longer matters.
		expect(retryTestRequest($state, retryTestServer(null, times: 0))->validateLicense()->message)->toBe('fresh');
	});

	it('asks at once after the stored license is cleared', function (): void {
		$state = new ArrayObject();
		expect(static fn () => retryTestRequest($state, retryTestServer(null, times: 1))->validateLicense())->toThrow(LicenseException::class);

		$validator = retryTestRequest($state, retryTestServer(retryTestAnswer(signedLicenseToken(), 'fresh'), times: 1));
		$validator->clearCache();

		expect($state['pause'])->toBeNull()
			->and($validator->validateLicense()->message)->toBe('fresh');
	});

	it('asks again once the wait is over', function (): void {
		$state = new ArrayObject(['pause' => ['until' => time() - 1, 'reason' => 'earlier']]);

		expect(retryTestRequest($state, retryTestServer(retryTestAnswer(signedLicenseToken(), 'fresh'), times: 1))->validateLicense()->message)->toBe('fresh');
	});

	it('does not wait after a good answer', function (): void {
		$state = new ArrayObject();
		retryTestRequest($state, retryTestServer(retryTestAnswer(signedLicenseToken()), times: 1))->validateLicense();

		expect($state['pause'])->toBeNull();
	});

	it('does not ask while a stored answer is still fresh, wait or no wait', function (): void {
		$state = new ArrayObject(['license' => retryTestStored(age: 3600)]);

		expect(retryTestRequest($state, retryTestServer(null, times: 0))->validateLicense()->message)->toBe('stored');
	});
});

// The command line has no Host header. With no `domain` in tcms.php and no
// address recorded by a page request, config/defaults.php leaves the literal
// 'unknown'. That is not a site: the server has nothing to say about it, and
// with auto_trial the question alone can start a trial for it.
describe('LicenseValidator does not ask about a domain it does not know', function (): void {
	it('does not ask the license server, and says what is missing', function (string $domain): void {
		$state     = new ArrayObject();
		$validator = licenseValidatorWith(retryTestConfig($domain), retryTestCache($state), retryTestServer(null, times: 0));

		expect(static fn () => $validator->validateLicense())
			->toThrow(UnknownDomainException::class, "Set 'domain' in config/tcms.php, or load a page of the site in a browser");
		// Asked again in the same run, and asked on purpose: still no request.
		expect(static fn () => $validator->validateLicense())->toThrow(UnknownDomainException::class);
		expect(static fn () => $validator->validateLicense(forceRefresh: true))->toThrow(UnknownDomainException::class);
	})->with(['unknown', '']);

	it('sets no wait, so the first run that knows the domain asks at once', function (): void {
		$state = new ArrayObject();

		expect(static fn () => licenseValidatorWith(retryTestConfig('unknown'), retryTestCache($state), retryTestServer(null, times: 0))->validateLicense())
			->toThrow(UnknownDomainException::class);

		expect($state['pause'])->toBeNull()
			->and(retryTestRequest($state, retryTestServer(retryTestAnswer(signedLicenseToken(), 'fresh'), times: 1))->validateLicense()->message)->toBe('fresh');
	});

	it('uses a stored answer when there is one, as when the server cannot be reached', function (): void {
		$stored = LicenseData::fromArray(['timestamp' => time() - 2 * 86400] + retryTestAnswer(null, 'stored'));
		$state  = new ArrayObject(['license' => $stored]);

		expect(licenseValidatorWith(retryTestConfig('unknown'), retryTestCache($state), retryTestServer(null, times: 0))->validateLicense()->message)->toBe('stored');
	});

	it('is a license failure like any other to code that only asks whether there is a license', function (): void {
		expect(new UnknownDomainException())->toBeInstanceOf(LicenseException::class);
	});
});
