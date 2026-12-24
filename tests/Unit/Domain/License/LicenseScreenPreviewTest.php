<?php

declare(strict_types=1);

use Tests\Fakes\StubLicenseValidator;
use TotalCMS\Domain\License\Data\LicenseScreen;
use TotalCMS\Domain\License\Service\LicenseScreenBuilder;
use TotalCMS\Domain\License\Service\LicenseScreenPreview;
use TotalCMS\Domain\License\Service\LicenseStatus;
use TotalCMS\Domain\License\Service\StoreLinks;
use TotalCMS\Support\Config;

// A development domain can look at the License screen in any license state.
// Each state is a made-up answer put through the real builder, so these tests
// pin which screen each state stands for, and that only a development domain
// is offered them.

/** 2026-12-24 12:00 UTC. */
const PREVIEW_NOW = 1798113600;

function licensePreview(string $domain = 'dev.test'): LicenseScreenPreview
{
	$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->env    = 'prod';
	$config->domain = $domain;

	$validator = StubLicenseValidator::with('pro');
	$links     = new StoreLinks($config);
	$now       = static fn (): int => PREVIEW_NOW;

	return new LicenseScreenPreview(
		new LicenseScreenBuilder($validator, new LicenseStatus($validator, testNullLoggerFactory()), $links, $now),
		$links,
		$now,
	);
}

function previewed(string $state): LicenseScreen
{
	$screen = licensePreview()->screen($state);
	expect($screen)->toBeInstanceOf(LicenseScreen::class);

	/** @var LicenseScreen $screen */
	return $screen;
}

it('draws a screen for every state it lists, for this domain', function (string $state): void {
	$screen = previewed($state);

	expect(LicenseScreen::KINDS)->toContain($screen->kind)
		->and($screen->domain)->toBe('dev.test')
		->and($screen->buttons)->not->toBeEmpty();

	foreach ($screen->links as $link) {
		expect($link)->toEndWith('?domain=dev.test');
	}
})->with(LicenseScreenPreview::STATES);

it('lists each state once', function (): void {
	expect(array_unique(LicenseScreenPreview::STATES))->toHaveCount(count(LicenseScreenPreview::STATES));
});

it('has no screen for a state it does not list', function (string $state): void {
	expect(licensePreview()->screen($state))->toBeNull();
})->with(['', 'development', 'Lite', 'trial-expired', '../offline']);

it('is offered on a development domain only', function (): void {
	$preview = licensePreview();

	expect($preview->allowedOn(new LicenseScreen(kind: 'development', domain: 'dev.test', valid: true)))->toBeTrue()
		->and($preview->allowedOn(new LicenseScreen(kind: 'development', domain: 'dev.test', valid: false)))->toBeFalse();

	foreach (['license', 'trial', 'unlicensed', 'offline'] as $kind) {
		expect($preview->allowedOn(new LicenseScreen(kind: $kind, domain: 'example.com', valid: true)))->toBeFalse("offered on {$kind}");
	}
});

it('shows the three editions with the buttons each one gets', function (): void {
	expect(previewed('lite')->edition)->toBe('lite')
		->and(previewed('lite')->buttons)->toBe(['upgrade', 'renew', 'manage'])
		->and(previewed('standard')->buttons)->toBe(['upgrade', 'renew', 'manage'])
		->and(previewed('pro')->edition)->toBe('pro')
		->and(previewed('pro')->buttons)->toBe(['renew', 'manage'])
		->and(previewed('pro')->products)->toHaveCount(2)
		->and(previewed('standard')->renewSoon)->toBeFalse()
		->and(previewed('standard')->mainDomain)->toBe('dev.test')
		->and(previewed('standard')->licenseKeyHint)->toBe('AB12');
});

it('shows updates that end soon and updates that have ended', function (): void {
	$soon  = previewed('renew_soon');
	$ended = previewed('updates_ended');

	expect($soon->updatesValid)->toBeTrue()
		->and($soon->renewSoon)->toBeTrue()
		->and($soon->updatesUntil)->toBe('2027-01-23')
		->and($ended->updatesValid)->toBeFalse()
		->and($ended->renewSoon)->toBeTrue()
		->and($ended->updatesUntil)->toBe('2026-11-24')
		->and($ended->valid)->toBeTrue();
});

it('shows a testing domain, and a license with no limit on them', function (): void {
	$testing   = previewed('testing_domain');
	$unlimited = previewed('testing_unlimited');

	expect($testing->isTestingDomain)->toBeTrue()
		->and($testing->mainDomain)->toBe('example.com')
		->and($testing->testingDomains)->toBe(['dev.test'])
		->and($unlimited->isTestingDomain)->toBeFalse()
		->and($unlimited->testingDomainLimit)->toBe(-1)
		->and($unlimited->testingDomains)->toHaveCount(3);
});

it('shows a trial before, during and after', function (): void {
	$new        = previewed('trial');
	$registered = previewed('trial_registered');
	$expired    = previewed('trial_expired');

	expect($new->kind)->toBe('trial')
		->and($new->valid)->toBeTrue()
		->and($new->trialDaysRemaining)->toBe(21)
		->and($new->needsRegistration())->toBeTrue()
		->and(previewed('trial_code')->needsRegistration())->toBeTrue()
		->and($registered->needsRegistration())->toBeFalse()
		->and($registered->trialDaysRemaining)->toBe(12)
		->and($expired->kind)->toBe('trial')
		->and($expired->valid)->toBeFalse()
		->and($expired->buttons)->toBe(['buy', 'manage']);
});

it('draws the trial form at the code step for that state only', function (): void {
	$preview = licensePreview();

	expect($preview->trialStep('trial_code'))->toBe('code')
		->and($preview->trialStep('trial'))->toBe('register')
		->and($preview->trialStep(''))->toBe('register');
});

it('shows a domain with nothing, and one whose license cannot be read', function (): void {
	$none        = previewed('unlicensed');
	$unavailable = previewed('unavailable');

	expect($none->kind)->toBe('unlicensed')
		->and($none->unavailable)->toBeFalse()
		->and($none->needsRegistration())->toBeTrue()
		->and($none->products)->toBe([])
		->and($unavailable->unavailable)->toBeTrue()
		->and($unavailable->needsRegistration())->toBeFalse();
});

it('fills the offline panel for the offline state and for no other', function (): void {
	$preview = licensePreview();
	$details = $preview->offlineDetails('offline');

	expect(previewed('offline')->kind)->toBe('offline')
		->and(previewed('offline')->buttons)->toBe(['manage'])
		->and($details)->toBeArray()
		->and($details['domain'] ?? null)->toBe('dev.test')
		->and($details['domainMatch'] ?? null)->toBeTrue()
		->and($details)->not->toHaveKey('error');

	foreach (array_diff(LicenseScreenPreview::STATES, ['offline']) as $state) {
		expect($preview->offlineDetails($state))->toBeNull();
	}
});
