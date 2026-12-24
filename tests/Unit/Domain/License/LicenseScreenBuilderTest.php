<?php

declare(strict_types=1);

use Tests\Fakes\RecordingHttpClient;
use Tests\Fakes\StubLicenseValidator;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\License\Data\LicenseData;
use TotalCMS\Domain\License\Data\LicenseScreen;
use TotalCMS\Domain\License\Service\LicenseScreenBuilder;
use TotalCMS\Domain\License\Service\LicenseStatus;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Domain\License\Service\StoreLinks;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpResponse;

// The License screen replaces the embedded store. What it shows is worked out
// here, from the license answer and, for the domains block, from the verified
// token and nothing else.

/** 2026-12-24 12:00 UTC: the day every "days left" in this file is counted from. */
const SCREEN_NOW = 1798113600;

function screenConfig(string $domain = 'example.com'): Config
{
	$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->env    = 'prod';
	$config->domain = $domain;

	return $config;
}

function screenBuilder(LicenseValidator $validator, string $domain = 'example.com'): LicenseScreenBuilder
{
	return new LicenseScreenBuilder(
		$validator,
		new LicenseStatus($validator, testNullLoggerFactory()),
		new StoreLinks(screenConfig($domain)),
		static fn (): int => SCREEN_NOW,
	);
}

/** @param array<string,mixed> $answer merged over a valid Standard license */
function screenLicense(array $answer = []): StubLicenseValidator
{
	$stub          = StubLicenseValidator::with('standard');
	$stub->license = LicenseData::fromApiResponse($answer + [
		'valid'             => true,
		'trial'             => false,
		'domain'            => 'example.com',
		'edition'           => 'standard',
		'updatesValid'      => true,
		'updatesExpireDate' => '2027-06-01 00:00:00',
		'dnsVerified'       => true,
	]);

	return $stub;
}

describe('a licensed domain', function (): void {
	it('shows the license facts and, from the token, the domains block', function (): void {
		$validator = screenLicense()->withClaims([
			'mainDomain'         => 'example.com',
			'testingDomains'     => ['staging.example.com'],
			'testingDomainLimit' => 1,
			'licenseKeyHint'     => 'ABCD',
		]);

		$screen = screenBuilder($validator)->build();

		expect($screen->kind)->toBe('license')
			->and($screen->domain)->toBe('example.com')
			->and($screen->valid)->toBeTrue()
			->and($screen->edition)->toBe('standard')
			->and($screen->updatesUntil)->toBe('2027-06-01')
			->and($screen->updatesValid)->toBeTrue()
			->and($screen->renewSoon)->toBeFalse()
			->and($screen->dnsVerified)->toBeTrue()
			->and($screen->mainDomain)->toBe('example.com')
			->and($screen->isTestingDomain)->toBeFalse()
			->and($screen->testingDomains)->toBe(['staging.example.com'])
			->and($screen->testingDomainLimit)->toBe(1)
			->and($screen->licenseKeyHint)->toBe('ABCD')
			->and($screen->hasDomains())->toBeTrue()
			->and($screen->needsRegistration())->toBeFalse()
			->and($screen->buttons)->toBe(['upgrade', 'renew', 'manage'])
			->and($screen->links['renew'])->toBe('https://totalcms.co/buy/renew?domain=example.com')
			->and($screen->marketplaceReason)->toBeNull();
	});

	it('offers no upgrade from Pro or above', function (string $edition): void {
		expect(screenBuilder(screenLicense(['edition' => $edition]))->build()->buttons)->toBe(['renew', 'manage']);
	})->with(['pro', 'enterprise']);

	it('offers the upgrade below Pro', function (string $edition): void {
		expect(screenBuilder(screenLicense(['edition' => $edition]))->build()->buttons)->toBe(['upgrade', 'renew', 'manage']);
	})->with(['lite', 'standard']);

	// An edition this version does not know is not below Pro: it is unknown.
	it('offers no upgrade from an edition it does not know', function (): void {
		expect(screenBuilder(screenLicense(['edition' => 'platinum']))->build()->buttons)->toBe(['renew', 'manage']);
	});

	it('never shows "Buy extensions" until the store browser ships', function (array $answer): void {
		$screen = screenBuilder(screenLicense($answer))->build();

		expect($screen->buttons)->not->toContain('marketplace')
			->and($screen->links)->toHaveKey('marketplace');
	})->with([
		'a license'     => [[]],
		'a trial'       => [['trial' => true, 'edition' => 'trial']],
		'not licensed'  => [['valid' => false]],
		'a development' => [['edition' => 'development']],
	]);

	it('asks for a renewal when updates have ended', function (): void {
		$screen = screenBuilder(screenLicense(['updatesValid' => false, 'updatesExpireDate' => '2026-01-01 00:00:00']))->build();

		expect($screen->renewSoon)->toBeTrue()
			->and($screen->updatesValid)->toBeFalse()
			->and($screen->updatesUntil)->toBe('2026-01-01');
	});

	it('asks for a renewal when updates end within 60 days, and not before', function (string $ends, bool $soon): void {
		expect(screenBuilder(screenLicense(['updatesExpireDate' => $ends]))->build()->renewSoon)->toBe($soon);
	})->with([
		'in 30 days'  => [date('Y-m-d H:i:s', SCREEN_NOW + 30 * 86400), true],
		'in 60 days'  => [date('Y-m-d H:i:s', SCREEN_NOW + 60 * 86400), true],
		'in 61 days'  => [date('Y-m-d H:i:s', SCREEN_NOW + 61 * 86400), false],
		'in a year'   => [date('Y-m-d H:i:s', SCREEN_NOW + 365 * 86400), false],
		'unreadable'  => ['soon', false],
	]);

	it('says when this domain is a testing domain of another', function (): void {
		$validator = screenLicense(['domain' => 'staging.example.com'])->withClaims([
			'mainDomain'         => 'example.com',
			'testingDomains'     => ['staging.example.com'],
			'testingDomainLimit' => 2,
		], domain: 'staging.example.com');

		$screen = screenBuilder($validator, 'staging.example.com')->build();

		expect($screen->isTestingDomain)->toBeTrue()
			->and($screen->mainDomain)->toBe('example.com')
			->and($screen->domain)->toBe('staging.example.com')
			->and($screen->links['manage'])->toBe('https://totalcms.co/account/licenses?domain=staging.example.com');
	});

	it('keeps -1 as the limit of a license with no limit', function (): void {
		$screen = screenBuilder(screenLicense()->withClaims(['mainDomain' => 'example.com', 'testingDomains' => ['a.example.com', 'b.example.com', 'c.example.com'], 'testingDomainLimit' => -1]))->build();

		expect($screen->testingDomainLimit)->toBe(-1)
			->and($screen->testingDomains)->toHaveCount(3);
	});

	it('compares the main domain with this site\'s domain as the license manager writes it', function (): void {
		$validator = screenLicense()->withClaims(['mainDomain' => 'example.com']);

		expect(screenBuilder($validator, 'www.Example.com:8443')->build()->isTestingDomain)->toBeFalse();
	});
});

describe('what is not signed', function (): void {
	// No verified token: the old license server, or a preview. The license
	// facts still show; the domains block does not.
	it('leaves the domains block empty without a verified token', function (): void {
		$screen = screenBuilder(screenLicense())->build();

		expect($screen->kind)->toBe('license')
			->and($screen->edition)->toBe('standard')
			->and($screen->mainDomain)->toBeNull()
			->and($screen->testingDomains)->toBe([])
			->and($screen->testingDomainLimit)->toBeNull()
			->and($screen->licenseKeyHint)->toBeNull()
			->and($screen->isTestingDomain)->toBeFalse()
			->and($screen->hasDomains())->toBeFalse();
	});

	// The real validator, with an answer whose JSON says one thing and whose
	// signed token says another. The screen shows the token's side, and the
	// domains the JSON invents beside the token are not read at all.
	it('shows what the token says, never the JSON beside it', function (): void {
		$pinned = pinTotalCmsVersion('3.7.0');

		try {
			$token = signedLicenseToken(data: [
				'edition'            => 'lite',
				'updatesExpireDate'  => '2027-03-01 00:00:00',
				'mainDomain'         => 'example.com',
				'testingDomains'     => ['dev.example.com'],
				'testingDomainLimit' => 2,
				'licenseKeyHint'     => 'WXYZ',
				'entitlements'       => [['product' => 'acme/signed', 'updatesUntil' => '2027-01-01']],
			]);
			$http = new RecordingHttpClient(new HttpResponse(200, (string)json_encode([
				'valid'              => true,
				'trial'              => false,
				'domain'             => 'example.com',
				'edition'            => 'pro',
				'message'            => 'License valid',
				'validationToken'    => $token,
				'updatesValid'       => true,
				'updatesExpireDate'  => '2031-01-01 00:00:00',
				'dnsVerified'        => true,
				'mainDomain'         => 'forged.example',
				'testingDomains'     => ['forged-a.example', 'forged-b.example'],
				'testingDomainLimit' => -1,
				'licenseKeyHint'     => 'FAKE',
				'entitlements'       => ['acme/forged'],
			])));
			$cache = test()->createStub(CacheManager::class);
			$cache->method('getLicenseData')->willReturn(null);

			$screen = screenBuilder(licenseValidatorWith(screenConfig(), $cache, $http))->build();
		} finally {
			restoreTotalCmsVersion($pinned);
		}

		expect($screen->kind)->toBe('license')
			->and($screen->edition)->toBe('lite')
			->and($screen->updatesUntil)->toBe('2027-03-01')
			->and($screen->mainDomain)->toBe('example.com')
			->and($screen->testingDomains)->toBe(['dev.example.com'])
			->and($screen->testingDomainLimit)->toBe(2)
			->and($screen->licenseKeyHint)->toBe('WXYZ')
			->and(array_column($screen->products, 'product'))->toBe(['acme/signed'])
			->and($screen->buttons)->toBe(['upgrade', 'renew', 'manage'])
			->and(json_encode($screen))->not->toContain('forged')
			->and(json_encode($screen))->not->toContain('FAKE')
			->and($http->requests)->toHaveCount(1);
	});

	it('counts a trial\'s days from the token when it has an end date', function (): void {
		$validator = screenLicense(['trial' => true, 'edition' => 'trial', 'trialDaysRemaining' => 99])
			->withClaims(['trialExpiresAt' => date('Y-m-d H:i:s', SCREEN_NOW + 10 * 86400 - 3600)], 'trial');

		expect(screenBuilder($validator)->build()->trialDaysRemaining)->toBe(10);
	});

	it('gives no count for a signed trial whose token has no end date', function (): void {
		$validator = screenLicense(['trial' => true, 'edition' => 'trial', 'trialDaysRemaining' => 99])->withClaims([], 'trial');

		expect(screenBuilder($validator)->build()->trialDaysRemaining)->toBeNull();
	});
});

describe('a trial', function (): void {
	it('shows the days left and asks an unregistered trial to register', function (): void {
		$screen = screenBuilder(screenLicense(['trial' => true, 'edition' => 'trial', 'trialDaysRemaining' => 10, 'registered' => false]))->build();

		expect($screen->kind)->toBe('trial')
			->and($screen->valid)->toBeTrue()
			->and($screen->trialDaysRemaining)->toBe(10)
			->and($screen->registered)->toBeFalse()
			->and($screen->needsRegistration())->toBeTrue()
			->and($screen->buttons)->toBe(['buy', 'manage'])
			->and($screen->renewSoon)->toBeFalse();
	});

	it('does not ask a registered trial to register again', function (): void {
		$screen = screenBuilder(screenLicense(['trial' => true, 'edition' => 'trial', 'trialDaysRemaining' => 10, 'registered' => true]))->build();

		expect($screen->registered)->toBeTrue()
			->and($screen->needsRegistration())->toBeFalse()
			->and($screen->buttons)->toBe(['buy', 'manage']);
	});

	it('is still a trial once it has expired', function (): void {
		$screen = screenBuilder(screenLicense(['valid' => false, 'trial' => true, 'edition' => 'trial', 'trialDaysRemaining' => 0]))->build();

		expect($screen->kind)->toBe('trial')
			->and($screen->valid)->toBeFalse()
			->and($screen->trialDaysRemaining)->toBe(0)
			->and($screen->products)->toBe([])
			->and($screen->buttons)->toBe(['buy', 'manage']);
	});
});

describe('the other states', function (): void {
	it('knows a development domain, which the server reports as a trial that never ends', function (): void {
		$screen = screenBuilder(screenLicense(['edition' => 'development', 'trial' => true, 'trialDaysRemaining' => 999999, 'registered' => false]))->build();

		expect($screen->kind)->toBe('development')
			->and($screen->trialDaysRemaining)->toBeNull()
			->and($screen->needsRegistration())->toBeFalse()
			->and($screen->buttons)->toBe(['buy', 'manage']);
	});

	it('shows only the Manage link beside a valid offline license', function (): void {
		$validator                 = screenLicense(['entitlements' => ['acme/a']]);
		$validator->offlineDetails = ['valid' => true, 'domain' => 'example.com', 'edition' => 'pro'];

		$screen = screenBuilder($validator)->build();

		expect($screen->kind)->toBe('offline')
			->and($screen->buttons)->toBe(['manage'])
			->and($screen->products)->toBe([])
			->and($screen->needsRegistration())->toBeFalse();
	});

	// The file is there but was refused. The site runs on its online license,
	// so the screen shows that one, under the offline panel's error.
	it('falls through to the online license when the offline file is not valid', function (): void {
		$validator                 = screenLicense();
		$validator->offlineDetails = ['valid' => false, 'error' => 'Signature does not match'];

		expect(screenBuilder($validator)->build()->kind)->toBe('license');
	});

	it('asks a domain with no license and no trial to register or buy', function (): void {
		$screen = screenBuilder(screenLicense(['valid' => false, 'edition' => 'unknown', 'registered' => false, 'entitlements' => ['acme/a']]))->build();

		expect($screen->kind)->toBe('unlicensed')
			->and($screen->valid)->toBeFalse()
			->and($screen->unavailable)->toBeFalse()
			->and($screen->needsRegistration())->toBeTrue()
			->and($screen->products)->toBe([])
			->and($screen->buttons)->toBe(['buy', 'manage']);
	});

	// No answer from the license server and nothing stored. The middleware
	// sends the operator here in exactly this state, so the page must build.
	it('still builds when the license cannot be read at all', function (): void {
		$screen = screenBuilder(StubLicenseValidator::failing())->build();

		expect($screen)->toBeInstanceOf(LicenseScreen::class)
			->and($screen->kind)->toBe('unlicensed')
			->and($screen->unavailable)->toBeTrue()
			// Nothing is known, so no trial is offered: the domain may have a license.
			->and($screen->needsRegistration())->toBeFalse()
			->and($screen->edition)->toBeNull()
			->and($screen->buttons)->toBe(['buy', 'manage'])
			->and($screen->links['buy'])->toBe('https://totalcms.co/pricing?domain=example.com');
	});
});

describe('the extensions licensed to this domain', function (): void {
	it('lists one read-only row per product on the license', function (): void {
		$screen = screenBuilder(screenLicense(['entitlements' => [
			['product' => 'totalcms/commerce', 'updatesUntil' => '2027-01-01', 'scope' => 'license'],
			['product' => 'acme/a', 'updatesUntil' => null],
			'acme/a',
			'not a product id',
		]]))->build();

		expect($screen->products)->toHaveCount(2);

		[$first, $second] = $screen->products;
		expect($first->product)->toBe('acme/a')
			->and($first->name)->toBe('acme/a')
			->and($first->updatesUntil)->toBeNull()
			->and($first->action)->toBe('none')
			->and($first->url)->toBeNull()
			->and($first->installedVersion)->toBeNull()
			->and($second->product)->toBe('totalcms/commerce')
			->and($second->updatesUntil)->toBe('2027-01-01')
			->and($second->scope)->toBe('license')
			->and($second->action)->toBe('none');
	});

	it('gives every row no action and no reason, whatever the license', function (): void {
		$screen = screenBuilder(screenLicense(['entitlements' => ['acme/a', 'acme/b', 'acme/c']]))->build();

		expect(array_unique(array_column($screen->products, 'action')))->toBe(['none'])
			->and(array_filter(array_column($screen->products, 'targetVersion')))->toBe([])
			->and($screen->marketplaceReason)->toBeNull();
	});
});

describe('refreshing', function (): void {
	it('asks the license server again by default, as the page does on every load', function (): void {
		$validator = screenLicense();

		screenBuilder($validator)->build();

		expect($validator->refreshes)->toBe(1);
	});

	it('does not ask again when told not to', function (): void {
		$validator = screenLicense();

		screenBuilder($validator)->build(refresh: false);

		expect($validator->refreshes)->toBe(0);
	});

	it('shows what the refresh brought back', function (): void {
		$validator               = screenLicense(['valid' => false, 'edition' => 'unknown', 'registered' => false]);
		$validator->afterRefresh = LicenseData::fromApiResponse(['valid' => true, 'trial' => true, 'edition' => 'trial', 'trialDaysRemaining' => 45, 'registered' => true]);

		$screen = screenBuilder($validator)->build();

		expect($screen->kind)->toBe('trial')
			->and($screen->trialDaysRemaining)->toBe(45)
			->and($screen->registered)->toBeTrue();
	});
});
