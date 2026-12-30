<?php

declare(strict_types=1);

use Tests\Fakes\StubLicenseValidator;
use TotalCMS\Domain\License\Data\LicenseData;
use TotalCMS\Domain\License\Service\LicenseScreenPreview;

use function TotalCMS\Slim\Pest\get;

// Utilities → License Manager. The page used to frame the store from the
// license server. It now draws this domain's license itself, and sends the
// operator to totalcms.co, in a new tab, for anything that costs money.

beforeEach(function (): void {
	// Start from the fixture users: without this the file ran on whatever
	// the test before it in the same worker left in the data folder.
	recursiveDelete(cmsDataDir());
	restoreFixtures();

	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
});

/** The test site's domain (config/local.test.php). */
const SCREEN_DOMAIN = 'totalcms.test';

/** @param array<string,mixed> $answer merged over a valid Standard license */
function screenPageLicense(array $answer = []): StubLicenseValidator
{
	$stub          = StubLicenseValidator::with('standard');
	$stub->license = LicenseData::fromApiResponse($answer + [
		'valid'             => true,
		'trial'             => false,
		'domain'            => SCREEN_DOMAIN,
		'edition'           => 'standard',
		'updatesValid'      => true,
		'updatesExpireDate' => '2031-06-01 00:00:00',
		'dnsVerified'       => true,
	]);

	return $stub;
}

/** The License page as a super admin sees it with $license. */
function licensePage(StubLicenseValidator $license, string $user = 'admin-user-test-com', string $query = ''): string
{
	$app = bootstrapWithLicense($license);
	test()->setUpApp($app);
	signInAs($app, $user, 'auth');

	$response = get('/admin/utils/license-manager' . $query);
	expect($response->getStatusCode())->toBe(200);

	return (string)$response->getBody();
}

/** The `<a>` whose text is $label, whole. */
function licenseButton(string $html, string $label): ?string
{
	return preg_match('#<a\b[^>]*class="dash-button[^"]*"[^>]*>\s*' . preg_quote($label, '#') . '\s*</a>#', $html, $m) === 1 ? $m[0] : null;
}

it('frames nothing and never names the old store', function (StubLicenseValidator $license): void {
	$html = licensePage($license);

	expect($html)->not->toContain('<iframe')
		->and($html)->not->toContain('license.totalcms.co/store')
		->and($html)->not->toContain('license-iframe-container')
		->and($html)->toContain('id="license-screen"');
})->with([
	'a license'    => [fn () => screenPageLicense()],
	'a trial'      => [fn () => screenPageLicense(['trial' => true, 'edition' => 'trial', 'trialDaysRemaining' => 10])],
	'no license'   => [fn () => screenPageLicense(['valid' => false, 'edition' => 'unknown', 'registered' => false])],
	'no answer'    => [fn () => StubLicenseValidator::failing()],
]);

it('shows a licensed domain its license, with the domains block from the token', function (): void {
	$html = licensePage(screenPageLicense()->withClaims([
		'mainDomain'         => SCREEN_DOMAIN,
		'testingDomains'     => ['staging.example.com'],
		'testingDomainLimit' => 1,
		'licenseKeyHint'     => 'ABCD',
	], domain: SCREEN_DOMAIN));

	expect($html)->toContain("This domain's license")
		->and($html)->toContain('Standard')
		->and($html)->toContain('2031-06-01')
		->and($html)->toContain('staging.example.com')
		->and($html)->toContain('1 of 1')
		->and($html)->toContain('&hellip;ABCD')
		->and($html)->toContain('localhost and .test domains are unlimited')
		->and($html)->not->toContain('Renewal needed')
		->and($html)->not->toContain('name="email"');
});

it('links out to the store in a new tab, with this domain and nothing else', function (): void {
	$html = licensePage(screenPageLicense());

	foreach ([
		'Upgrade'               => 'https://totalcms.co/buy/tcms-upgrade?domain=totalcms.test',
		'Renew'                 => 'https://totalcms.co/buy/renew?domain=totalcms.test',
		'Manage on totalcms.co' => 'https://totalcms.co/account/licenses?domain=totalcms.test',
	] as $label => $href) {
		$link = licenseButton($html, $label);

		expect($link)->not->toBeNull("no {$label} button")
			->and($link)->toContain('href="' . $href . '"')
			->and($link)->toContain('target="_blank"')
			->and($link)->toContain('rel="noopener"');
	}

	// Not yet: the store browser brings these.
	expect($html)->not->toContain('Buy extensions')
		->and($html)->not->toContain('totalcms.co/marketplace')
		->and($html)->not->toContain('Buy a license');

	// Every link that leaves the admin for the store names the domain only.
	preg_match_all('#href="(https://totalcms\.co[^"]*)"#', $html, $m);
	expect($m[1])->not->toBe([]);
	foreach ($m[1] as $url) {
		expect(parse_url(html_entity_decode($url), PHP_URL_QUERY))->toBe('domain=totalcms.test');
	}
});

it('offers a Pro license no upgrade', function (): void {
	$html = licensePage(screenPageLicense(['edition' => 'pro']));

	expect(licenseButton($html, 'Upgrade'))->toBeNull()
		->and($html)->not->toContain('tcms-upgrade')
		->and(licenseButton($html, 'Renew'))->not->toBeNull();
});

it('says a renewal is needed and makes Renew the main button', function (): void {
	$html = licensePage(screenPageLicense(['updatesValid' => false, 'updatesExpireDate' => '2026-01-01 00:00:00']));

	expect($html)->toContain('Renewal needed')
		->and(licenseButton($html, 'Renew'))->toContain('class="dash-button"')
		->and(licenseButton($html, 'Upgrade'))->toContain('class="dash-button transparent"');
});

it('shows "unlimited" for a license with no limit on testing domains, never a count of -1', function (): void {
	$html = licensePage(screenPageLicense()->withClaims([
		'mainDomain'         => SCREEN_DOMAIN,
		'testingDomains'     => ['a.example.com', 'b.example.com'],
		'testingDomainLimit' => -1,
	], domain: SCREEN_DOMAIN));

	// The cell's own text, not the whole page: on one CI run something else
	// on the page held a "-1", and a search of the whole page failed on it.
	preg_match('#<dd>\s*([^<]*\(unlimited\))#', $html, $cell);

	expect(trim($cell[1] ?? ''))->toBe('2 (unlimited)')
		->and($html)->not->toContain('of -1');
});

it('says which domain a testing domain belongs to', function (): void {
	$html = licensePage(screenPageLicense()->withClaims([
		'mainDomain'         => 'example.com',
		'testingDomains'     => [SCREEN_DOMAIN],
		'testingDomainLimit' => 2,
	], domain: SCREEN_DOMAIN));

	expect($html)->toContain('Testing domain of example.com')
		->and($html)->toContain('1 of 2');
});

it('leaves the domains block out when no token was verified', function (): void {
	$html = licensePage(screenPageLicense());

	expect($html)->toContain("This domain's license")
		->and($html)->not->toContain('Main domain')
		->and($html)->not->toContain('Testing domains')
		->and($html)->not->toContain('License key');
});

it('gives an unregistered trial the registration form and Buy a license', function (): void {
	$html = licensePage(screenPageLicense(['trial' => true, 'edition' => 'trial', 'trialDaysRemaining' => 10, 'registered' => false]));

	expect($html)->toContain('Days left: 10')
		->and($html)->toContain('Not registered')
		->and($html)->toContain('id="license-trial"')
		->and($html)->toContain('name="name"')
		->and($html)->toContain('name="email"')
		->and($html)->toMatch('#hx-post="[^"]*/api/license/trial/register"#')
		->and($html)->toContain('hx-target="#license-trial"');

	$buy = licenseButton($html, 'Buy a license');
	expect($buy)->toContain('href="https://totalcms.co/pricing?domain=totalcms.test"')
		->and($buy)->toContain('target="_blank"')
		->and($buy)->toContain('rel="noopener"')
		->and(licenseButton($html, 'Renew'))->toBeNull()
		->and(licenseButton($html, 'Upgrade'))->toBeNull();
});

it('shows a registered trial as registered, with no form', function (): void {
	$html = licensePage(screenPageLicense(['trial' => true, 'edition' => 'trial', 'trialDaysRemaining' => 30, 'registered' => true]));

	expect($html)->toContain('Days left: 30')
		->and($html)->toContain('Registered')
		->and($html)->not->toContain('Not registered')
		->and($html)->not->toContain('id="license-trial"')
		->and(licenseButton($html, 'Buy a license'))->not->toBeNull();
});

// The license middleware sends an operator here when the license is not
// valid, so this page is the one that must always open.
it('opens with an expired trial', function (): void {
	$html = licensePage(screenPageLicense(['valid' => false, 'trial' => true, 'edition' => 'trial', 'trialDaysRemaining' => 0, 'registered' => true]));

	expect($html)->toContain('Expired')
		->and($html)->toContain('This trial has ended')
		->and(licenseButton($html, 'Buy a license'))->not->toBeNull();
});

it('opens for a domain with no license and no trial, with the form', function (): void {
	$html = licensePage(screenPageLicense(['valid' => false, 'edition' => 'unknown', 'registered' => false]));

	expect($html)->toContain('This domain has no license and no trial.')
		->and($html)->toContain('id="license-trial"')
		->and(licenseButton($html, 'Buy a license'))->not->toBeNull();
});

it('opens when the license cannot be read at all, and says so', function (): void {
	$html = licensePage(StubLicenseValidator::failing());

	// What is not known is not guessed at: no "No license", no trial offer.
	expect($html)->toContain('The license server could not be reached')
		->and($html)->not->toContain('This domain has no license and no trial.')
		->and($html)->not->toContain('id="license-trial"')
		->and(licenseButton($html, 'Buy a license'))->not->toBeNull()
		->and(licenseButton($html, 'Manage on totalcms.co'))->not->toBeNull();
});

it('tells a development domain it needs no license', function (): void {
	$html = licensePage(screenPageLicense(['edition' => 'development', 'trial' => true, 'trialDaysRemaining' => 999999, 'registered' => false]));

	// The screen itself, without the layout around it.
	$screen = substr($html, (int)strpos($html, 'id="license-screen"'));

	expect($html)->toContain('This is a development domain.')
		->and($screen)->not->toContain('999999')
		->and($screen)->not->toContain('Days left')
		->and($html)->not->toContain('id="license-trial"')
		->and(licenseButton($html, 'Buy a license'))->not->toBeNull()
		->and(licenseButton($html, 'Manage on totalcms.co'))->not->toBeNull();
});

it('lists the extensions licensed to this domain, read-only', function (): void {
	$html = licensePage(screenPageLicense(['entitlements' => [
		['product' => 'totalcms/commerce', 'updatesUntil' => '2027-01-01'],
		['product' => 'acme/b', 'updatesUntil' => null],
	]]));

	expect($html)->toContain('Extensions licensed to this domain')
		->and($html)->toContain('totalcms/commerce')
		->and($html)->toContain('2027-01-01')
		->and($html)->toContain('acme/b')
		->and($html)->toContain('No limit')
		// No Install, no Update, no store tab: those come with the store browser.
		->and($html)->not->toContain('marketplace')
		->and($html)->not->toMatch('#<button[^>]*>\s*(Install|Update)#')
		->and($html)->not->toContain('license-store-tabs');
});

it('says when no extensions are licensed', function (): void {
	expect(licensePage(screenPageLicense()))->toContain('No paid extensions are licensed to this domain.');
});

// Admin templates do not escape on their own. A value from the license
// answer or the token is printed escaped, wherever it lands.
it('escapes everything the license server sends', function (): void {
	$evil = '<script>alert(1)</script>';
	$html = licensePage(screenPageLicense(['edition' => $evil, 'updatesExpireDate' => $evil])->withClaims([
		'mainDomain'         => 'main' . $evil,
		'testingDomains'     => ['testing' . $evil],
		'testingDomainLimit' => 2,
		'licenseKeyHint'     => 'hint' . $evil,
	], domain: SCREEN_DOMAIN));

	expect($html)->not->toContain($evil)
		->and($html)->not->toContain('<script>alert')
		->and($html)->toContain('main&lt;script&gt;')
		->and($html)->toContain('testing&lt;script&gt;')
		->and($html)->toContain('hint&lt;script&gt;');
});

it('keeps the offline panel, and shows only Manage beside a valid offline license', function (): void {
	$license                 = screenPageLicense(['entitlements' => ['acme/a']]);
	$license->offlineDetails = [
		'valid'             => true,
		'domain'            => SCREEN_DOMAIN,
		'currentDomain'     => SCREEN_DOMAIN,
		'domainMatch'       => true,
		'edition'           => 'pro',
		'licenseKey'        => 'XXXX-OFFLINE',
		'updatesValidUntil' => '2030-01-01',
		'updatesValid'      => true,
		'issuedAt'          => '2026-01-01',
	];

	$html = licensePage($license);

	expect($html)->toContain('offline-license-panel')
		->and($html)->toContain('Offline License')
		->and($html)->toContain('XXXX-OFFLINE')
		->and(licenseButton($html, 'Manage on totalcms.co'))->not->toBeNull()
		->and(licenseButton($html, 'Renew'))->toBeNull()
		->and(licenseButton($html, 'Upgrade'))->toBeNull()
		->and(licenseButton($html, 'Buy a license'))->toBeNull()
		->and($html)->not->toContain("This domain's license")
		->and($html)->not->toContain('Extensions licensed to this domain')
		->and($html)->not->toContain('id="license-trial"');
});

// Previews: a development domain can look at the screen in another license
// state. Only the picture changes, and only there.

function developmentDomain(): StubLicenseValidator
{
	return screenPageLicense(['edition' => 'development', 'trial' => true, 'trialDaysRemaining' => 999999, 'registered' => false]);
}

/** The part of the page the License screen draws. */
function licenseScreenSection(string $html): string
{
	return (string)strstr((string)strstr($html, 'id="license-screen"'), '</section>', true);
}

it('offers a development domain every state to preview', function (): void {
	$html = licenseScreenSection(licensePage(developmentDomain()));

	expect($html)->toContain('Preview a license state')
		->and($html)->toContain('This is a development domain.')
		->and($html)->not->toContain('This is not this domain')
		->and($html)->toContain('<a href="utils/license-manager" aria-current="page">');

	foreach (LicenseScreenPreview::STATES as $state) {
		expect($html)->toContain('href="utils/license-manager?preview=' . $state . '"');
	}
});

it('draws the previewed state in place of the development card', function (): void {
	$html = licenseScreenSection(licensePage(developmentDomain(), query: '?preview=updates_ended'));

	expect($html)->toContain('Preview: Updates ended.')
		->and($html)->toContain('This is not this domain')
		->and($html)->toContain("This domain's license")
		->and($html)->toContain('Renewal needed')
		->and($html)->not->toContain('This is a development domain.')
		->and($html)->toContain('href="utils/license-manager?preview=updates_ended" aria-current="page"')
		->and(licenseButton($html, 'Renew'))->toContain('https://totalcms.co/buy/renew?domain=totalcms.test');
});

it('draws a previewed trial form that cannot be sent', function (string $state, string $field): void {
	$html = licenseScreenSection(licensePage(developmentDomain(), query: '?preview=' . $state));

	expect($html)->toContain('name="' . $field . '"')
		->and($html)->toContain('type="submit" disabled>')
		->and(preg_match('#type="submit">#', $html))->toBe(0);
})->with([
	'the first step' => ['trial', 'name'],
	'the code step'  => ['trial_code', 'code'],
	'no license'     => ['unlicensed', 'email'],
]);

it('leaves the real trial form able to send', function (): void {
	$html = licenseScreenSection(licensePage(screenPageLicense(['valid' => false, 'edition' => 'unknown', 'registered' => false])));

	expect($html)->toContain('type="submit">')
		->and($html)->not->toContain('type="submit" disabled');
});

it('draws the offline panel for a previewed offline license', function (): void {
	$html = licenseScreenSection(licensePage(developmentDomain(), query: '?preview=offline'));

	expect($html)->toContain('offline-license-panel')
		->and($html)->toContain('PREVIEW-0000-0000-AB12')
		->and(licenseButton($html, 'Manage on totalcms.co'))->not->toBeNull()
		->and(licenseButton($html, 'Buy a license'))->toBeNull();
});

it('shows a development domain its real state for a state that does not exist', function (): void {
	$html = licenseScreenSection(licensePage(developmentDomain(), query: '?preview=nonsense'));

	expect($html)->toContain('This is a development domain.')
		->and($html)->not->toContain('This is not this domain');
});

it('never previews anywhere but a development domain', function (StubLicenseValidator $license, string $shown): void {
	$html = licenseScreenSection(licensePage($license, query: '?preview=pro'));

	expect($html)->toContain($shown)
		->and($html)->not->toContain('Preview a license state')
		->and($html)->not->toContain('This is not this domain')
		->and($html)->not->toContain('?preview=');
})->with([
	'a license'  => [fn () => screenPageLicense(['edition' => 'lite']), 'Lite'],
	'a trial'    => [fn () => screenPageLicense(['trial' => true, 'edition' => 'trial', 'trialDaysRemaining' => 10]), 'Days left: 10'],
	'no license' => [fn () => screenPageLicense(['valid' => false, 'edition' => 'unknown', 'registered' => false]), 'No license'],
	'no answer'  => [fn () => StubLicenseValidator::failing(), 'could not be reached'],
]);
