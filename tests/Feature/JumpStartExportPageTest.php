<?php

declare(strict_types=1);

use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;

// The export half of Utilities → JumpStart. One form builds either a
// JumpStart for yourself or a package that is safe to hand to anyone, takes
// its content a collection at a time, and says what went into the file
// before it is downloaded.

beforeAll(function (): void {
	recursiveDelete(cmsDataDir());
});

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$container = $this->app->getContainer();
	signInAs($this->app, 'admin-user-test-com', 'auth');

	// A menu with pictures, a secret and access settings, and a second
	// collection with three plain objects.
	buildShareMenu($container->get(PackageInstaller::class), (string)file_get_contents(__DIR__ . '/../test-data/test-image.jpg'), 'exp-menu');
	$container->get(JumpStartImporter::class)->importFromDefinition([
		'schemas'     => [packageSchema('exp-roast')],
		'collections' => ['custom' => [packageCollection('exp-roasts', 'exp-roast')]],
		'objects'     => [
			['collection' => 'exp-roasts', 'id' => 'house', 'data' => ['id' => 'house', 'title' => 'House']],
			['collection' => 'exp-roasts', 'id' => 'dark', 'data' => ['id' => 'dark', 'title' => 'Dark']],
			['collection' => 'exp-roasts', 'id' => 'decaf', 'data' => ['id' => 'decaf', 'title' => 'Decaf']],
		],
		'templates' => [['id' => 'exp-card', 'template' => '<p>card</p>'], ['id' => 'exp-list', 'template' => '<p>list</p>']],
	]);
});

afterEach(function (): void {
	cleanPackageFixtures();
});

const JUMPSTART_EXPORT = '/admin/utils/jumpstart/export';

/** The download a result page offers: its path, and the file behind it. */
function exportedFile(string $html): array
{
	preg_match('#href="([^"]*/utils/jumpstart/export/[0-9a-f]{32}\?as=[^"]+)" data-download#', $html, $m);
	$url      = html_entity_decode($m[1] ?? '');
	$response = get($url);
	$path     = sys_get_temp_dir() . '/tcms-package-exported-' . getmypid() . '-' . uniqid();
	file_put_contents($path, (string)$response->getBody());

	return ['url' => $url, 'response' => $response, 'path' => $path, 'body' => (string)$response->getBody()];
}

test('the form lists every collection with its size and what a share would refuse', function (): void {
	$page = (string)get('/admin/utils/jumpstart')->getBody();

	expect($page)->toContain('class="jump-export"')->toContain('name="collections[]" value="exp-roasts"');
	expect($page)->toContain('All 3 objects')->toContain('Specific objects…')->toContain('Factory sample content');
	expect($page)->toContain('Not in a share. It holds user accounts.');
	expect($page)->toContain('name="template[]" value="exp-card"')->toContain('Safe to share');
});

test('a collection\'s Export page opens the form with that collection ticked, as a share', function (): void {
	expect((string)get('/admin/collections/exp-roasts/-export')->getBody())->toContain('/utils/jumpstart?collections=exp-roasts&amp;share=1#export');

	$page = (string)get('/admin/utils/jumpstart?collections=exp-roasts&share=1')->getBody();

	expect($page)->toMatch('/name="collections\[\]" value="exp-roasts"[^>]*checked/');
	expect($page)->not->toMatch('/name="collections\[\]" value="exp-menu"[^>]*checked/');
	expect($page)->toMatch('/name="share" value="1" data-share checked/');
});

test('an export takes its content a collection at a time', function (): void {
	// A third collection, to order sample content for.
	$this->app->getContainer()->get(JumpStartImporter::class)->importFromDefinition([
		'collections' => ['custom' => [packageCollection('exp-blends', 'exp-roast')]],
	]);

	$result = post(JUMPSTART_EXPORT, [
		'collections' => ['exp-menu', 'exp-roasts', 'exp-blends'],
		'content'     => ['exp-menu' => 'all', 'exp-roasts' => 'pick', 'exp-blends' => 'sample'],
		'pick'        => ['exp-roasts' => ['dark']],
		'count'       => ['exp-blends' => '7'],
		'templates'   => 'pick',
		'template'    => ['exp-card'],
		'name'        => 'Coffee Shop',
	]);
	$html = (string)$result->getBody();

	expect($result->getStatusCode())->toBe(200);
	expect($html)->toContain('Your export is ready')->toContain('.json');

	$file = exportedFile($html);
	$data = json_decode($file['body'], true);

	expect($file['response']->getHeaderLine('Content-Type'))->toBe('application/json');
	expect($file['response']->getHeaderLine('Content-Disposition'))->toContain('.json"');
	expect($data['name'])->toBe('Coffee Shop');
	// The schemas follow their collections, with the parents and card schemas behind them.
	expect(array_column($data['schemas'], 'id'))->toEqualCanonicalizing(['exp-menu-base', 'exp-menu-badge', 'exp-menu', 'exp-roast']);
	expect(array_column($data['collections']['custom'], 'id'))->toEqualCanonicalizing(['exp-menu', 'exp-roasts', 'exp-blends']);
	expect(array_map(static fn (array $o): string => "{$o['collection']}/{$o['id']}", $data['objects']))->toEqualCanonicalizing(['exp-menu/latte', 'exp-roasts/dark']);
	expect($data['factory'])->toBe([['collection' => 'exp-blends', 'count' => 7]]);
	expect(array_column($data['templates'], 'id'))->toBe(['exp-card']);
	// Your own export keeps how the collection is reached; no secret travels either way.
	expect($data['collections']['custom'][array_search('exp-menu', array_column($data['collections']['custom'], 'id'), true)]['groups'])->toBe(['staff']);
	expect($file['body'])->not->toContain('top-secret')->not->toContain('card-secret');
});

test('images and files make the export a zip, for the collections that asked', function (): void {
	$html = (string)post(JUMPSTART_EXPORT, [
		'collections' => ['exp-menu', 'exp-roasts'],
		'content'     => ['exp-menu' => 'all', 'exp-roasts' => 'all'],
		'files'       => ['exp-menu' => '1'],
	])->getBody();

	expect($html)->toContain('Images and files');
	$file  = exportedFile($html);
	$share = readShare($file['path']);

	expect($file['response']->getHeaderLine('Content-Type'))->toBe('application/zip');
	expect($share['manifest'])->toBeNull();
	expect(count($share['jumpstart']['files']))->toBe(5);
	expect(count($share['jumpstart']['objects']))->toBe(4);
	expect(count(array_filter($share['names'], static fn (string $name): bool => str_starts_with($name, 'files/'))))->toBe(5);
});

test('safe to share makes a package, without what belongs to this site', function (): void {
	$html = (string)post(JUMPSTART_EXPORT, [
		'collections' => ['exp-menu', 'exp-roasts'],
		'content'     => ['exp-menu' => 'all', 'exp-roasts' => 'sample'],
		'count'       => ['exp-roasts' => '4'],
		'files'       => ['exp-menu' => '1'],
		'templates'   => 'all',
		'share'       => '1',
		'name'        => 'Coffee Shop',
		'id'          => 'acme/coffee-shop',
		'version'     => '2.1.0',
	])->getBody();

	expect($html)->toContain('This is a package anyone can install');
	$share = readShare(exportedFile($html)['path']);

	expect($share['manifest'])->toMatchArray(['id' => 'acme/coffee-shop', 'name' => 'Coffee Shop', 'version' => '2.1.0']);
	expect($share['jumpstart']['factory'])->toBe([['collection' => 'exp-roasts', 'count' => 4]]);
	expect(array_column($share['jumpstart']['objects'], 'id'))->toBe(['latte']);
	expect($share['jumpstart'])->not->toHaveKey('templates')->not->toHaveKey('accessGroups');
	// Public reading is kept; writing and the groups are not.
	$menu = $share['jumpstart']['collections']['custom'][array_search('exp-menu', array_column($share['jumpstart']['collections']['custom'], 'id'), true)];
	expect($menu)->not->toHaveKey('groups');
	expect($menu['publicOperations'])->toBe(['read']);

	// What comes out goes back in: the package installs without the trust question.
	$preview = $this->app->getContainer()->get(PackageInstaller::class)->preview(exportedFile($html)['path']);
	expect($preview->needsTrust())->toBeFalse();
});

test('a schema can be shared on its own', function (): void {
	$html  = (string)post(JUMPSTART_EXPORT, ['schemas' => ['exp-roast'], 'share' => '1', 'name' => 'Roast schema'])->getBody();
	$share = readShare(exportedFile($html)['path']);

	expect(array_column($share['jumpstart']['schemas'], 'id'))->toBe(['exp-roast']);
	expect($share['jumpstart']['collections'])->toBe(['reserved' => [], 'custom' => []]);

	// For yourself too: a schema with no collection ticked brings no collections and no objects.
	$own = json_decode(exportedFile((string)post(JUMPSTART_EXPORT, ['schemas' => ['exp-roast']])->getBody())['body'], true);
	expect(array_column($own['schemas'], 'id'))->toBe(['exp-roast']);
	expect($own['collections'])->toBe(['reserved' => [], 'custom' => []]);
	expect($own['objects'] ?? [])->toBe([]);
});

test('a request that cannot be exported comes back with the form as it was sent', function (): void {
	$nothing = post(JUMPSTART_EXPORT, []);
	expect($nothing->getStatusCode())->toBe(400);
	expect((string)$nothing->getBody())->toContain('Choose at least one collection, schema or template to export.');

	$refused = post(JUMPSTART_EXPORT, ['collections' => ['exp-roasts', 'auth'], 'content' => ['exp-roasts' => 'sample'], 'count' => ['exp-roasts' => '25'], 'share' => '1', 'name' => 'Nope']);
	$html    = (string)$refused->getBody();

	expect($refused->getStatusCode())->toBe(400);
	expect($html)->toContain('The collection &quot;auth&quot; cannot be shared.');
	expect($html)->toMatch('/name="collections\[\]" value="exp-roasts"[^>]*checked/');
	expect($html)->toContain('<option value="sample" selected>')->toContain('name="count[exp-roasts]" value="25"');
	expect($html)->toMatch('/name="share" value="1" data-share checked/');
});

test('a collection the site does not have is refused, as the command line refuses it', function (): void {
	$response = post(JUMPSTART_EXPORT, ['collections' => ['exp-roasts', 'exp-nowhere'], 'content' => ['exp-roasts' => 'all', 'exp-nowhere' => 'all']]);

	expect($response->getStatusCode())->toBe(400);
	expect((string)$response->getBody())->toContain('There is no collection &quot;exp-nowhere&quot;.');
});

test('a small collection lists its objects for the picker', function (): void {
	$response = get('/admin/utils/jumpstart/objects/exp-roasts');
	$html     = (string)$response->getBody();

	expect($response->getStatusCode())->toBe(200);
	expect($html)->toContain('name="pick[exp-roasts][]" value="dark"')->toContain('Decaf');
	expect(substr_count($html, 'type="checkbox"'))->toBe(3);
	expect((string)get('/admin/utils/jumpstart/objects/no-such-collection')->getBody())->toContain('no objects');
});

test('exports are for super admins, and a download needs a file that is still kept', function (): void {
	expect(get('/admin/utils/jumpstart/export/' . str_repeat('a', 32))->getStatusCode())->toBe(404);

	signInAs($this->app, 'blogger-user-test-com', 'auth');

	expect(post(JUMPSTART_EXPORT, ['collections' => ['exp-roasts']])->getStatusCode())->toBe(403);
	expect(get('/admin/utils/jumpstart/objects/exp-roasts')->getStatusCode())->toBe(403);
	expect(get('/admin/utils/jumpstart/export/' . str_repeat('a', 32))->getStatusCode())->toBe(403);
});
