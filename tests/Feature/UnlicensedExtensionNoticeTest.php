<?php

declare(strict_types=1);

use TotalCMS\Domain\Extension\Repository\ExtensionStateRepository;
use TotalCMS\Domain\Extension\Service\ExtensionDiscovery;
use TotalCMS\Domain\Extension\Service\UnlicensedExtensions;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\License\Service\Entitlements;
use TotalCMS\Domain\License\Service\ExtensionLicense;
use TotalCMS\Domain\Storage\AtomicJsonStore;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;

// A paid extension on a site that has not bought it: a notice a super admin
// can put away for 30 days. The extension is never switched off.

const NOTICE_FILE = '.system/marketplace/nag-dismissals.json';

/** The extension's row on the Extensions page. */
function paidExtensionRow(): string
{
	$page = (string)get('/admin/extensions')->getBody();
	preg_match('#<li id="ext-acme-thing-pro".*?</li>\s*(?=<li id="ext-|</ul>)#s', $page, $match);

	return $match[0] ?? '';
}

beforeEach(function (): void {
	$this->fieldTypes = snapshotExtensionFieldTypes();

	// Boot a site with the paid extension acme/thing-pro installed, and a
	// license that says what `$entitlements` says.
	$this->boot = function (Entitlements $entitlements, bool $enabled = true): void {
		recursiveDelete(cmsDataDir());
		restoreFixtures();
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_destroy();
		}

		$dir = cmsDataDir() . 'extensions/acme/thing-pro';
		mkdir($dir, 0755, true);
		file_put_contents($dir . '/extension.json', testExtensionManifest('acme/thing-pro', '1.0.0', ['name' => 'Thing Pro', 'entitlement' => 'acme/thing-pro']));
		file_put_contents($dir . '/Extension.php', testExtensionClass());
		is_dir(cmsDataDir() . '.system') || mkdir(cmsDataDir() . '.system', 0755, true);
		file_put_contents(cmsDataDir() . '.system/extensions.json', json_encode(['acme/thing-pro' => ['enabled' => $enabled, 'version' => '1.0.0']]));

		$this->setUpApp(bootstrap());
		$container = $this->app->getContainer();
		$discovery = $container->get(ExtensionDiscovery::class);
		$license   = new ExtensionLicense(static fn (): array => $discovery->discover(), $container->get(EditionFeatureService::class), $entitlements);
		$container->set(ExtensionLicense::class, $license);
		$container->set(UnlicensedExtensions::class, new UnlicensedExtensions($discovery, $container->get(ExtensionStateRepository::class), $license, $container->get(AtomicJsonStore::class)));
	};
});

afterEach(fn () => restoreExtensionFieldTypes($this->fieldTypes));

test('an enabled paid extension the site has not bought carries a notice', function (): void {
	($this->boot)(signedEntitlements([]));
	signInAs($this->app, 'admin-user-test-com');

	$row = paidExtensionRow();

	expect($row)->toContain('data-status="enabled"')
		->toContain('data-attention="true"')
		->toContain('<strong>Thing Pro is not licensed for this site.</strong>')
		->toContain('It keeps working, but it cannot be updated until you buy a license.')
		->toContain('href="https://totalcms.co/p/acme/thing-pro"')
		->toContain('/extensions/acme/thing-pro/dismiss-license-notice"')
		->toContain('Dismiss for 30 days');
	// Still running: the row offers Disable, as for any enabled extension.
	expect($row)->toContain('>Disable</button>');
});

test('dismissing puts the notice away for the whole site and changes nothing else', function (): void {
	($this->boot)(signedEntitlements([]));
	signInAs($this->app, 'admin-user-test-com');

	$response = post('/admin/extensions/acme/thing-pro/dismiss-license-notice');

	expect($response->getStatusCode())->toBe(302);
	expect($response->getHeaderLine('Location'))->toEndWith('/admin/extensions');

	$saved = json_decode((string)file_get_contents(cmsDataDir() . NOTICE_FILE), true);
	$until = strtotime((string)$saved['acme/thing-pro']);
	expect($until)->toBeGreaterThan(time() + 29 * 86400)->toBeLessThan(time() + 31 * 86400);

	$row = paidExtensionRow();
	expect($row)->not->toContain('is not licensed for this site')
		->toContain('data-attention="false"')
		// A quiet label stays, so the page still says what is true.
		->toContain('class="ext-not-licensed"')
		->toContain('data-status="enabled"');
});

test('the notice comes back when the 30 days are over', function (): void {
	($this->boot)(signedEntitlements([]));
	signInAs($this->app, 'admin-user-test-com');
	mkdir(dirname(cmsDataDir() . NOTICE_FILE), 0755, true);
	file_put_contents(cmsDataDir() . NOTICE_FILE, json_encode(['acme/thing-pro' => gmdate('Y-m-d\TH:i:s\Z', time() - 60)]));

	expect(paidExtensionRow())->toContain('is not licensed for this site');
});

test('dismissing again after the 30 days starts a new 30 days, and drops entries nobody needs', function (): void {
	($this->boot)(signedEntitlements([]));
	signInAs($this->app, 'admin-user-test-com');
	mkdir(dirname(cmsDataDir() . NOTICE_FILE), 0755, true);
	file_put_contents(cmsDataDir() . NOTICE_FILE, json_encode([
		'acme/thing-pro' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
		// Removed from the site, or bought, since it was put away.
		'acme/long-gone' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
	]));

	post('/admin/extensions/acme/thing-pro/dismiss-license-notice');

	$saved = json_decode((string)file_get_contents(cmsDataDir() . NOTICE_FILE), true);
	expect(array_keys($saved))->toBe(['acme/thing-pro']);
	expect(strtotime((string)$saved['acme/thing-pro']))->toBeGreaterThan(time() + 29 * 86400);
	expect(paidExtensionRow())->not->toContain('is not licensed for this site');
});

test('the extensions that ship with Total CMS never carry the notice', function (): void {
	// Stripe Payments names totalcms/commerce, which this license does not have.
	($this->boot)(signedEntitlements([]));
	signInAs($this->app, 'admin-user-test-com');

	$page = (string)get('/admin/extensions')->getBody();
	preg_match('#<li id="ext-totalcms-stripe".*?</li>\s*(?=<li id="ext-|</ul>)#s', $page, $match);

	expect($match[0] ?? '')->toContain('Stripe')
		->not->toContain('is not licensed for this site')
		->not->toContain('ext-not-licensed');
});

test('the extension\'s own settings page carries the notice, and Dismiss comes back to it', function (): void {
	($this->boot)(signedEntitlements([]));
	signInAs($this->app, 'admin-user-test-com');

	$page = (string)get('/admin/extensions/acme/thing-pro/settings')->getBody();
	expect($page)->toContain('Thing Pro is not licensed for this site.')->toContain('name="return" value="settings"');

	$response = post('/admin/extensions/acme/thing-pro/dismiss-license-notice', ['return' => 'settings']);
	expect($response->getHeaderLine('Location'))->toEndWith('/admin/extensions/acme/thing-pro/settings');
	expect((string)get('/admin/extensions/acme/thing-pro/settings')->getBody())->not->toContain('is not licensed for this site');
});

test('a disabled one gets the quiet label and no notice', function (): void {
	($this->boot)(signedEntitlements([]), enabled: false);
	signInAs($this->app, 'admin-user-test-com');

	expect(paidExtensionRow())->toContain('data-status="disabled"')
		->toContain('class="ext-not-licensed"')
		->not->toContain('is not licensed for this site');
});

test('a site that bought it sees nothing', function (): void {
	($this->boot)(signedEntitlements(['acme/thing-pro']));
	signInAs($this->app, 'admin-user-test-com');

	expect(paidExtensionRow())->toContain('Thing Pro')
		->not->toContain('is not licensed for this site')
		->not->toContain('ext-not-licensed');
	// Nothing to put away either.
	post('/admin/extensions/acme/thing-pro/dismiss-license-notice');
	expect(file_exists(cmsDataDir() . NOTICE_FILE))->toBeFalse();
});

test('a license that cannot say either way is never read as "not bought"', function (): void {
	// An unsigned answer: the old license server, an offline license file.
	($this->boot)(entitlements([]));
	signInAs($this->app, 'admin-user-test-com');

	expect(paidExtensionRow())->toContain('Thing Pro')
		->not->toContain('is not licensed for this site')
		->not->toContain('ext-not-licensed');
});

test('only a super admin can put a notice away', function (): void {
	($this->boot)(signedEntitlements([]));
	signInAs($this->app, 'blogger-user-test-com', 'auth');

	expect(post('/admin/extensions/acme/thing-pro/dismiss-license-notice')->getStatusCode())->toBe(403);
	expect(file_exists(cmsDataDir() . NOTICE_FILE))->toBeFalse();
});
