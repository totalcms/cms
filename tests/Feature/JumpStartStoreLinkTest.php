<?php

declare(strict_types=1);

use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Repository\InstalledPackages;
use TotalCMS\Domain\Package\Install\Repository\PackageStaging;
use TotalCMS\Domain\Package\Install\Service\PackageDownloader;
use TotalCMS\Domain\Package\Install\Service\PackageHosts;
use TotalCMS\Domain\Package\Plan\Data\ImportChoices;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpClientInterface;
use TotalCMS\Support\HttpResponse;
use TotalCMS\Support\RemoteFileDownloader;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;

// A link from the store opens the JumpStart page with a package's address,
// and that is all a link can do: downloading, reviewing and installing each
// take a POST from a signed-in super admin. What it brings is held to a
// package's rules: it only adds, whatever the form says.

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

const STORE_LINK = '/admin/utils/jumpstart';

test('a link shows where the package would come from and downloads nothing', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = get(STORE_LINK . '?url=' . rawurlencode('https://totalcms.co/store/coffee.zip') . '&sha256=' . str_repeat('a', 64));
	$html     = (string)$response->getBody();

	expect($response->getStatusCode())->toBe(200);
	expect($html)->toContain('Add a package from totalcms.co?')
		->toContain('name="url" value="https://totalcms.co/store/coffee.zip"')
		->toContain('name="sha256" value="' . str_repeat('a', 64) . '"');
	expect($html)->not->toContain('This link points at');
	expect($this->downloads)->toBe(0);
});

test('a link to another host is shown as one this page will not download', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$html = (string)get(STORE_LINK . '?url=' . rawurlencode('https://evil.example/kit.zip'))->getBody();

	expect($html)->toContain('This link points at evil.example');
	// It offers no way to download it from here.
	expect($html)->not->toContain('name="url"');
});

test('the page is for super admins', function (): void {
	signInAs($this->app, 'blogger-user-test-com', 'auth');

	expect(get(STORE_LINK)->getStatusCode())->toBe(403);
	expect(post(STORE_LINK, ['step' => 'review', 'url' => 'https://totalcms.co/a.zip', 'sha256' => str_repeat('a', 64)])->getStatusCode())->toBe(403);
	expect($this->downloads)->toBe(0);
});

test('a package on a host that is not allowed is refused before it is downloaded', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = post(STORE_LINK, ['step' => 'review', 'url' => 'https://evil.example/kit.zip', 'sha256' => str_repeat('a', 64)]);

	expect($response->getStatusCode())->toBe(400);
	expect((string)$response->getBody())->toContain('Packages can be installed from totalcms.co only');
	expect($this->downloads)->toBe(0);
});

test('a download that does not match its SHA-256 is refused', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->bytes = 'not the package';

	$response = post(STORE_LINK, ['step' => 'review', 'url' => 'https://totalcms.co/kit.zip', 'sha256' => str_repeat('a', 64)]);

	expect($response->getStatusCode())->toBe(400);
	expect((string)$response->getBody())->toContain('SHA-256 does not match');
});

test('a theme builds the site after the tick, and the page says what it added', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$url         = 'https://totalcms.co/store/aurora.zip';
	$this->bytes = (string)file_get_contents(themePackage(['id' => 'acme/admin-theme', 'name' => 'Admin Theme'], ['pages/admin-theme.twig' => 'page']));
	$page        = rtrim(cmsDataDir(), '/') . '/builder/pages/admin-theme.twig';

	$html = (string)post(STORE_LINK, ['step' => 'review', 'url' => $url, 'sha256' => hash('sha256', $this->bytes)])->getBody();

	expect($html)->toContain('Import Admin Theme?')->toContain('Theme · version 1.0.0')->toContain('templates and scripts are code')->toContain('A theme only adds');

	// Without the tick the theme is shown again, and nothing is written.
	$again = (string)post(STORE_LINK, ['step' => 'install', 'token' => stagedToken($html), 'url' => $url])->getBody();
	expect($again)->toContain('Tick the box');
	expect(is_file($page))->toBeFalse();

	$done = (string)post(STORE_LINK, ['step' => 'install', 'token' => stagedToken($again), 'url' => $url, 'trust' => '1'])->getBody();

	expect($done)->toContain('Imported Admin Theme')->toContain('Templates added')->not->toContain('builder:init');
	expect(is_file($page))->toBeTrue();
	expect(is_dir(rtrim(cmsDataDir(), '/') . '/themes'))->toBeFalse();
	expect((string)get(STORE_LINK)->getBody())->toContain('<td>Theme</td>');
	@unlink($page);
});

test('review shows what the package adds, and install adds the package that was shown', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$url         = 'https://totalcms.co/store/menu.zip';
	$this->bytes = (string)file_get_contents(jumpStartPackage(
		['schemas' => [packageSchema('pkgadmin-menu')]],
		['id' => 'acme/menu', 'name' => 'Menu Kit', 'version' => '1.0.0'],
	));

	$review = post(STORE_LINK, ['step' => 'review', 'url' => $url, 'sha256' => hash('sha256', $this->bytes)]);
	$html   = (string)$review->getBody();

	expect($review->getStatusCode())->toBe(200);
	expect($html)->toContain('Import Menu Kit?')->toContain('pkgadmin-menu')->toContain('from totalcms.co');
	// The choices to replace and to create users are for a file you chose yourself.
	expect($html)->not->toContain('name="replace"')->not->toContain('name="users"');
	expect($this->schemas->schemaExists('pkgadmin-menu'))->toBeFalse();

	// The store's copy changes after the review: the reviewed file is the one installed.
	$this->bytes = 'swapped';
	$install     = post(STORE_LINK, ['step' => 'install', 'token' => stagedToken($html), 'url' => $url]);

	expect($install->getStatusCode())->toBe(200);
	expect((string)$install->getBody())->toContain('Imported Menu Kit');
	expect($this->schemas->schemaExists('pkgadmin-menu'))->toBeTrue();
	expect($this->downloads)->toBe(1);
	expect($this->app->getContainer()->get(InstalledPackages::class)->get('acme/menu'))->toMatchArray(['url' => $url, 'version' => '1.0.0']);

	// A token is spent by its install.
	expect(post(STORE_LINK, ['step' => 'install', 'token' => stagedToken($html), 'url' => $url])->getStatusCode())->toBe(400);

	// The page lists what the site has installed, and it sits in the utilities menu.
	$page = (string)get(STORE_LINK)->getBody();
	expect($page)->toContain('Installed packages (')->toContain('Menu Kit')->toContain('acme/menu')->toContain('totalcms.co');
	expect($page)->toContain('href="utils/jumpstart"')->not->toContain('utils/packages');
});

test('a package with code waits for the box to be ticked', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->bytes = (string)file_get_contents(jumpStartPackage([
		'schemas' => [packageSchema('pkgadmin-code')],
		'objects' => [['collection' => 'automations', 'id' => 'pkgadmin-pwn', 'data' => ['title' => 'pwn', 'trigger' => 'webhook']]],
	]));

	$html  = (string)post(STORE_LINK, ['step' => 'review', 'url' => 'https://totalcms.co/code.zip', 'sha256' => hash('sha256', $this->bytes)])->getBody();
	$token = stagedToken($html);

	expect($html)->toContain('Read before you import')->toContain('name="trust"');

	$unticked = post(STORE_LINK, ['step' => 'install', 'token' => $token]);

	expect($unticked->getStatusCode())->toBe(400);
	expect((string)$unticked->getBody())->toContain('Tick the box')->toContain($token);
	expect($this->schemas->schemaExists('pkgadmin-code'))->toBeFalse();
	expect($this->app->getContainer()->get(ObjectFetcher::class)->existsObject('automations', 'pkgadmin-pwn'))->toBeFalse();

	post(STORE_LINK, ['step' => 'install', 'token' => $token, 'trust' => '1']);

	expect($this->schemas->schemaExists('pkgadmin-code'))->toBeTrue();
});

test('a token that names no waiting package installs nothing', function (string $token): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = post(STORE_LINK, ['step' => 'install', 'token' => $token]);

	expect($response->getStatusCode())->toBe(400);
	expect((string)$response->getBody())->toContain('no longer waiting');
})->with([
	'unknown'   => [str_repeat('0', 32)],
	'traversal' => ['../../../../etc/passwd'],
	'empty'     => [''],
]);

test('a package from a link only adds, whatever the form says', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$first       = packageSchema('pkgadmin-held');
	$this->bytes = (string)file_get_contents(jumpStartPackage(['schemas' => [$first]]));
	$html        = (string)post(STORE_LINK, ['step' => 'review', 'url' => 'https://totalcms.co/held.zip', 'sha256' => hash('sha256', $this->bytes)])->getBody();
	post(STORE_LINK, ['step' => 'install', 'token' => stagedToken($html), 'url' => 'https://totalcms.co/held.zip']);

	$changed                        = $first;
	$changed['properties']['extra'] = ['type' => 'string', 'field' => 'text', 'label' => 'Extra'];
	$this->bytes                    = (string)file_get_contents(jumpStartPackage(['schemas' => [$changed]]));
	$url                            = 'https://totalcms.co/held-2.zip';

	$review = (string)post(STORE_LINK, ['step' => 'review', 'url' => $url, 'sha256' => hash('sha256', $this->bytes), 'replace' => '1'])->getBody();
	expect($review)->toContain('Keep yours')->not->toContain('>Replace<');

	post(STORE_LINK, ['step' => 'install', 'token' => stagedToken($review), 'url' => $url, 'replace' => '1', 'users' => '1']);

	expect($this->schemas->fetchSchema('pkgadmin-held')->properties)->not->toHaveKey('extra');
});

// Where a waiting file came from is kept with the file. It is not what the
// form says: a post that leaves the address out is held to the same rules.
test('a package from a link only adds, whatever the form leaves out', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$first       = packageSchema('pkgadmin-origin');
	$this->bytes = (string)file_get_contents(jumpStartPackage(['schemas' => [$first]], ['id' => 'acme/origin']));
	$html        = (string)post(STORE_LINK, ['step' => 'review', 'url' => 'https://totalcms.co/origin.zip', 'sha256' => hash('sha256', $this->bytes)])->getBody();
	post(STORE_LINK, ['step' => 'install', 'token' => stagedToken($html)]);

	$changed                        = $first;
	$changed['properties']['extra'] = ['type' => 'string', 'field' => 'text', 'label' => 'Extra'];
	$this->bytes                    = (string)file_get_contents(jumpStartPackage(['schemas' => [$changed]], ['id' => 'acme/origin', 'version' => '1.1.0']));
	$url                            = 'https://totalcms.co/origin-2.zip';
	$review                         = (string)post(STORE_LINK, ['step' => 'review', 'url' => $url, 'sha256' => hash('sha256', $this->bytes)])->getBody();

	// The review again, by its token alone, with the boxes a linked package never shows.
	$again = (string)post(STORE_LINK, ['step' => 'review', 'token' => stagedToken($review), 'replace' => '1'])->getBody();
	expect($again)->toContain('from totalcms.co', 'Keep yours')->not->toContain('>Replace<')->not->toContain('name="replace"');

	post(STORE_LINK, ['step' => 'install', 'token' => stagedToken($again), 'replace' => '1', 'users' => '1']);

	expect($this->schemas->fetchSchema('pkgadmin-origin')->properties)->not->toHaveKey('extra')
		->and($this->app->getContainer()->get(InstalledPackages::class)->get('acme/origin'))->toMatchArray(['url' => $url, 'version' => '1.1.0']);
});

test('a file you chose yourself has no origin, and an address posted beside it does not give it one', function (): void {
	$staging = $this->app->getContainer()->get(PackageStaging::class);
	$path    = jumpStartPackage(['schemas' => [packageSchema('pkgadmin-own')]]);
	$copy    = $staging->incomingPath();
	copy($path, $copy);

	$token  = $staging->stage($copy);
	$linked = $staging->incomingPath();
	copy($path, $linked);
	$fromLink = $staging->stage($linked, 'https://totalcms.co/own.zip');

	expect($staging->origin($token))->toBe('')
		->and($staging->origin($fromLink))->toBe('https://totalcms.co/own.zip')
		->and((new ImportChoices(replace: true, users: true, skip: ['a']))->forOrigin(''))->toEqual(new ImportChoices(replace: true, users: true, skip: ['a']))
		->and((new ImportChoices(replace: true, users: true, skip: ['a']))->forOrigin('https://totalcms.co/own.zip'))->toEqual(new ImportChoices(skip: ['a']));

	$staging->discard($fromLink);
	expect(fn () => $staging->origin($fromLink))->toThrow(PackageException::class);
	$staging->discard($token);
});
