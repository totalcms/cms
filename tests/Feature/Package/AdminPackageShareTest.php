<?php

declare(strict_types=1);

use TotalCMS\Domain\Package\Service\PackageInstaller;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;

// The admin's Share page: pick collections, download a package. Super admins
// only, and the download is the same file `tcms package:share` writes.

beforeAll(function (): void {
	recursiveDelete(cmsDataDir());
});

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());

	$kit = jumpStartPackage([
		'schemas'     => [packageSchema('adminshare-menu')],
		'collections' => ['custom' => [packageCollection('adminshare-menu', 'adminshare-menu')]],
		'objects'     => [['collection' => 'adminshare-menu', 'id' => 'latte', 'data' => ['id' => 'latte', 'title' => 'Latte']]],
	], ['name' => 'Seed']);
	$this->app->getContainer()->get(PackageInstaller::class)->install($kit);
});

afterEach(function (): void {
	cleanPackageFixtures();
});

const PACKAGE_SHARE = '/admin/utils/packages/share';

test('the page lists what can be shared, and ticks the collection a Share button named', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = get(PACKAGE_SHARE . '?collections=adminshare-menu');
	$html     = (string)$response->getBody();

	expect($response->getStatusCode())->toBe(200);
	expect($html)->toContain('Share What You Built')
		->toContain('name="collections[]" value="adminshare-menu" checked')
		->toContain('1 object')
		->toContain('What never goes into a share');
	// Content is off until asked for; its images follow it by default.
	expect($html)->toContain('name="content" value="1">')->toContain('name="files" value="1" checked>');
	// The users collection is listed as one that stays, with the reason.
	expect($html)->not->toContain('name="collections[]" value="auth"');
	expect($html)->toContain('It holds user accounts.');
});

test('the Packages page and a collection\'s Export page both lead to it', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	expect((string)get('/admin/utils/packages')->getBody())->toContain('/utils/packages/share"');
	expect((string)get('/admin/collections/adminshare-menu/-export')->getBody())->toContain('/utils/packages/share?collections=adminshare-menu');
});

test('sharing downloads a package with what was picked', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = post(PACKAGE_SHARE, ['name' => 'Coffee Shop', 'description' => 'A menu.', 'collections' => ['adminshare-menu'], 'content' => '1', 'files' => '1']);
	$bytes    = (string)$response->getBody();

	expect($response->getStatusCode())->toBe(200);
	expect($response->getHeaderLine('Content-Type'))->toBe('application/zip');
	expect($response->getHeaderLine('Content-Disposition'))->toBe('attachment; filename="coffee-shop-1.0.0.zip"');
	expect((int)$response->getHeaderLine('Content-Length'))->toBe(strlen($bytes));

	$path = tcmsTestTempDir('tcms-package') . '.zip';
	file_put_contents($path, $bytes);
	$zip = new ZipArchive();
	expect($zip->open($path))->toBeTrue();
	$definition = json_decode((string)$zip->getFromName('jumpstart.json'), true);
	$zip->close();
	unlink($path);

	expect($definition['collections']['custom'][0]['id'])->toBe('adminshare-menu');
	expect($definition['objects'])->toBe([['collection' => 'adminshare-menu', 'id' => 'latte', 'data' => ['title' => 'Latte']]]);
});

test('a share that cannot be made shows the form again, as it was filled in', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = post(PACKAGE_SHARE, ['name' => 'Coffee Shop', 'collections' => ['auth'], 'content' => '1']);
	$html     = (string)$response->getBody();

	expect($response->getStatusCode())->toBe(400);
	expect($html)->toContain('The collection &quot;auth&quot; cannot be shared. It holds user accounts.')
		->toContain('value="Coffee Shop"')
		->toContain('name="content" value="1" checked>');
});

test('a signed-in user who is not a super admin is refused', function (): void {
	signInAs($this->app, 'blogger-user-test-com', 'auth');

	expect(get(PACKAGE_SHARE)->getStatusCode())->toBe(403);
	expect(post(PACKAGE_SHARE, ['name' => 'Kit', 'collections' => ['adminshare-menu']])->getStatusCode())->toBe(403);
});
