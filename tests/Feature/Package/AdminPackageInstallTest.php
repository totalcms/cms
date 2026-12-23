<?php

declare(strict_types=1);

use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Service\InstalledPackages;
use TotalCMS\Domain\Package\Service\PackageDownloader;
use TotalCMS\Domain\Package\Service\PackageHosts;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpClientInterface;
use TotalCMS\Support\HttpResponse;
use TotalCMS\Support\RemoteFileDownloader;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;

// The admin's Install a Package page. A link can open it with a package's
// address filled in, and that is all a link can do: downloading, reviewing
// and installing each take a POST from a signed-in super admin.

beforeAll(function (): void {
	recursiveDelete(cmsDataDir());
});

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$this->schemas = $this->app->getContainer()->get(SchemaFetcher::class);

	// Every download the page makes is answered with $this->bytes and counted.
	$this->bytes     = '';
	$this->downloads = 0;
	$http            = test()->createStub(HttpClientInterface::class);
	$http->method('request')->willReturnCallback(function (): HttpResponse {
		$this->downloads++;

		return new HttpResponse(200, $this->bytes);
	});
	$config = $this->app->getContainer()->get(Config::class);
	$this->app->getContainer()->set(PackageDownloader::class, new PackageDownloader(
		new RemoteFileDownloader($config, stubPublicHttp($http)),
		new PackageHosts($config),
	));
});

afterEach(function (): void {
	cleanPackageFixtures();
});

/** The token of the package waiting on a review page. */
function stagedToken(string $html): string
{
	preg_match('/name="token" value="([0-9a-f]{32})"/', $html, $m);

	return $m[1] ?? '';
}

const PACKAGE_INSTALL = '/admin/packages/install';

test('a link fills in the form and downloads nothing', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = get(PACKAGE_INSTALL . '?url=' . rawurlencode('https://totalcms.co/store/coffee.zip') . '&sha256=' . str_repeat('a', 64));
	$html     = (string)$response->getBody();

	expect($response->getStatusCode())->toBe(200);
	expect($html)->toContain('value="https://totalcms.co/store/coffee.zip"')->toContain(str_repeat('a', 64));
	expect($html)->not->toContain('This link points at');
	expect($this->downloads)->toBe(0);
});

test('a link to another host is shown as one this page will not download', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$html = (string)get(PACKAGE_INSTALL . '?url=' . rawurlencode('https://evil.example/kit.zip'))->getBody();

	expect($html)->toContain('This link points at evil.example');
});

test('the page is for super admins', function (): void {
	signInAs($this->app, 'blogger-user-test-com', 'auth');

	expect(get(PACKAGE_INSTALL)->getStatusCode())->toBe(403);
	expect(post(PACKAGE_INSTALL, ['step' => 'review', 'url' => 'https://totalcms.co/a.zip', 'sha256' => str_repeat('a', 64)])->getStatusCode())->toBe(403);
	expect($this->downloads)->toBe(0);
});

test('a package on a host that is not allowed is refused before it is downloaded', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = post(PACKAGE_INSTALL, ['step' => 'review', 'url' => 'https://evil.example/kit.zip', 'sha256' => str_repeat('a', 64)]);

	expect($response->getStatusCode())->toBe(400);
	expect((string)$response->getBody())->toContain('Packages can be installed from totalcms.co only');
	expect($this->downloads)->toBe(0);
});

test('a download that does not match its SHA-256 is refused', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->bytes = 'not the package';

	$response = post(PACKAGE_INSTALL, ['step' => 'review', 'url' => 'https://totalcms.co/kit.zip', 'sha256' => str_repeat('a', 64)]);

	expect($response->getStatusCode())->toBe(400);
	expect((string)$response->getBody())->toContain('SHA-256 does not match');
});

test('review shows what the package adds, and install adds the package that was shown', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$url         = 'https://totalcms.co/store/menu.zip';
	$this->bytes = (string)file_get_contents(jumpStartPackage(
		['schemas' => [packageSchema('pkgadmin-menu')]],
		['id' => 'acme/menu', 'name' => 'Menu Kit', 'version' => '1.0.0'],
	));

	$review = post(PACKAGE_INSTALL, ['step' => 'review', 'url' => $url, 'sha256' => hash('sha256', $this->bytes)]);
	$html   = (string)$review->getBody();

	expect($review->getStatusCode())->toBe(200);
	expect($html)->toContain('Install Menu Kit?')->toContain('pkgadmin-menu')->toContain('from totalcms.co');
	expect($this->schemas->schemaExists('pkgadmin-menu'))->toBeFalse();

	// The store's copy changes after the review: the reviewed file is the one installed.
	$this->bytes = 'swapped';
	$install     = post(PACKAGE_INSTALL, ['step' => 'install', 'token' => stagedToken($html), 'url' => $url]);

	expect($install->getStatusCode())->toBe(200);
	expect((string)$install->getBody())->toContain('Installed Menu Kit');
	expect($this->schemas->schemaExists('pkgadmin-menu'))->toBeTrue();
	expect($this->downloads)->toBe(1);
	expect($this->app->getContainer()->get(InstalledPackages::class)->get('acme/menu'))->toMatchArray(['url' => $url, 'version' => '1.0.0']);

	// A token is spent by its install.
	expect(post(PACKAGE_INSTALL, ['step' => 'install', 'token' => stagedToken($html), 'url' => $url])->getStatusCode())->toBe(400);
});

test('a package with code waits for the box to be ticked', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->bytes = (string)file_get_contents(jumpStartPackage([
		'schemas' => [packageSchema('pkgadmin-code')],
		'objects' => [['collection' => 'automations', 'id' => 'pkgadmin-pwn', 'data' => ['title' => 'pwn', 'trigger' => 'webhook']]],
	]));

	$html  = (string)post(PACKAGE_INSTALL, ['step' => 'review', 'url' => 'https://totalcms.co/code.zip', 'sha256' => hash('sha256', $this->bytes)])->getBody();
	$token = stagedToken($html);

	expect($html)->toContain('Read before you install')->toContain('name="trust"');

	$unticked = post(PACKAGE_INSTALL, ['step' => 'install', 'token' => $token]);

	expect($unticked->getStatusCode())->toBe(400);
	expect((string)$unticked->getBody())->toContain('Tick the box')->toContain($token);
	expect($this->schemas->schemaExists('pkgadmin-code'))->toBeFalse();
	expect($this->app->getContainer()->get(ObjectFetcher::class)->existsObject('automations', 'pkgadmin-pwn'))->toBeFalse();

	post(PACKAGE_INSTALL, ['step' => 'install', 'token' => $token, 'trust' => '1']);

	expect($this->schemas->schemaExists('pkgadmin-code'))->toBeTrue();
});

test('a token that names no waiting package installs nothing', function (string $token): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = post(PACKAGE_INSTALL, ['step' => 'install', 'token' => $token]);

	expect($response->getStatusCode())->toBe(400);
	expect((string)$response->getBody())->toContain('no longer waiting');
})->with([
	'unknown'   => [str_repeat('0', 32)],
	'traversal' => ['../../../../etc/passwd'],
	'empty'     => [''],
]);
