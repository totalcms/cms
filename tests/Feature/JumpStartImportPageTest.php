<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\UploadedFile;
use Psr\Http\Message\ResponseInterface;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;

// Utilities → JumpStart imports nothing straight from a file. The file is
// shown first, row by row; it only adds unless the operator says otherwise;
// and a row can be left out, with whatever needs it.

beforeAll(function (): void {
	recursiveDelete(cmsDataDir());
});

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$container         = $this->app->getContainer();
	$this->schemas     = $container->get(SchemaFetcher::class);
	$this->collections = $container->get(CollectionFetcher::class);
	$this->objects     = $container->get(ObjectFetcher::class);
	signInAs($this->app, 'admin-user-test-com', 'auth');

	// Send a file to the review step, as the page's form does.
	$this->send = function (string $contents, string $name = 'site.json') use ($container): ResponseInterface {
		$path = sys_get_temp_dir() . '/tcms-package-jsimport-' . getmypid() . '-' . uniqid() . '.json';
		file_put_contents($path, $contents);

		return $this->app->handle((new Psr17Factory())->createServerRequest('POST', JUMPSTART_PAGE)
			->withHeader('X-CSRF-Token', $container->get(CSRFTokenManager::class)->getToken())
			->withParsedBody(['step' => 'review'])
			->withUploadedFiles(['jumpstart' => new UploadedFile($path, (int)filesize($path), UPLOAD_ERR_OK, $name, 'application/json')]));
	};
	$this->upload = fn (array $definition): ResponseInterface => ($this->send)((string)json_encode(['name' => 'My Site', 'version' => '1.0.0'] + $definition));
});

afterEach(function (): void {
	cleanPackageFixtures();
});

const JUMPSTART_PAGE = '/admin/utils/jumpstart';

/** The row keys a review page offers, each with whether it is ticked. */
function reviewRows(string $html): array
{
	preg_match_all('/name="keep\[\]" value="([^"]+)"[^>]*?(checked)?\s*(disabled)?\s*>/s', $html, $m, PREG_SET_ORDER);
	$rows = [];
	foreach ($m as $match) {
		$rows[$match[1]] = ($match[2] ?? '') === 'checked';
	}

	return $rows;
}

test('the page offers a file to review, and is for super admins', function (): void {
	$page = (string)get(JUMPSTART_PAGE)->getBody();

	expect($page)->toContain('name="jumpstart"')->toContain('Review Import')->toContain('name="step" value="review"');
	// The export form is still on the page.
	expect($page)->toContain('jumpstart-export-btn');

	signInAs($this->app, 'blogger-user-test-com', 'auth');
	expect(get(JUMPSTART_PAGE)->getStatusCode())->toBe(403);
	expect(post(JUMPSTART_PAGE, ['step' => 'review'])->getStatusCode())->toBe(403);
});

test('a file is shown before anything is imported, and only adds', function (): void {
	$this->app->getContainer()->get(SchemaSaver::class)->saveSchema(packageSchema('jsimp-mine', 'Mine'));

	$review = ($this->upload)(['schemas' => [packageSchema('jsimp-mine', 'Theirs'), packageSchema('jsimp-new')]]);
	$html   = (string)$review->getBody();

	expect($review->getStatusCode())->toBe(200);
	expect($html)->toContain('Import My Site?')->toContain('nothing has been changed yet');
	expect($html)->toContain('Keep yours')->toContain('Your schema is kept as it is.');
	expect(reviewRows($html))->toBe(['schema:jsimp-new' => true]);
	expect($this->schemas->schemaExists('jsimp-new'))->toBeFalse();

	$done = post(JUMPSTART_PAGE, ['step' => 'install', 'token' => stagedToken($html), 'rows' => ['schema:jsimp-new'], 'keep' => ['schema:jsimp-new']]);

	expect((string)$done->getBody())->toContain('Imported My Site');
	expect($this->schemas->schemaExists('jsimp-new'))->toBeTrue();
	expect($this->schemas->fetchSchema('jsimp-mine')->description)->toBe('Mine');

	// A token is spent by its import.
	expect(post(JUMPSTART_PAGE, ['step' => 'install', 'token' => stagedToken($html)])->getStatusCode())->toBe(400);
});

test('replacing what the site has is a choice, shown before it is made', function (): void {
	$this->app->getContainer()->get(SchemaSaver::class)->saveSchema(packageSchema('jsimp-swap', 'Mine'));
	$token = stagedToken((string)($this->upload)(['schemas' => [packageSchema('jsimp-swap', 'Theirs')]])->getBody());

	// The same waiting file, under the other choice.
	$html = (string)post(JUMPSTART_PAGE, ['step' => 'review', 'token' => $token, 'replace' => '1'])->getBody();

	expect($html)->toContain('Replaces your schema.')->toContain('name="replace" value="1" data-refresh checked');
	expect(reviewRows($html))->toBe(['schema:jsimp-swap' => true]);
	expect($this->schemas->fetchSchema('jsimp-swap')->description)->toBe('Mine');

	post(JUMPSTART_PAGE, ['step' => 'install', 'token' => $token, 'replace' => '1', 'rows' => ['schema:jsimp-swap'], 'keep' => ['schema:jsimp-swap']]);

	expect($this->schemas->fetchSchema('jsimp-swap')->description)->toBe('Theirs');
});

test('users in the file are created only when asked, and only after the yes', function (): void {
	$definition = [
		'collections' => ['custom' => [packageCollection('jsimp-members', 'auth')]],
		'objects'     => [
			['collection' => 'jsimp-members', 'id' => 'ada', 'data' => ['id' => 'ada', 'email' => 'ada@example.com', 'name' => 'Ada', 'groups' => ['admin']]],
			['collection' => 'jsimp-members', 'id' => 'bob', 'data' => ['id' => 'bob', 'email' => 'bob@example.com', 'name' => 'Bob', 'password' => 'from-the-file']],
		],
	];
	$html  = (string)($this->upload)($definition)->getBody();
	$token = stagedToken($html);

	expect($html)->toContain('2 user accounts left out: users are created only when you choose to.');
	expect(reviewRows($html))->toBe(['collection:jsimp-members' => true]);

	$html = (string)post(JUMPSTART_PAGE, ['step' => 'review', 'token' => $token, 'users' => '1'])->getBody();
	$rows = ['collection:jsimp-members', 'objects:jsimp-members'];

	expect($html)->toContain('2 new user accounts');
	// An export never carries a password, so an account without one is still created.
	expect($html)->toContain('2 user accounts are created in &quot;jsimp-members&quot;, 1 of them in the admin group. Anyone who knows a password in this file can sign in with it. 1 has no password in the file: it gets a random one');
	expect(array_keys(reviewRows($html)))->toBe($rows);

	// Without the yes, nothing is created and the file keeps waiting.
	$unticked = post(JUMPSTART_PAGE, ['step' => 'install', 'token' => $token, 'users' => '1', 'rows' => $rows, 'keep' => $rows]);
	expect($unticked->getStatusCode())->toBe(400);
	expect((string)$unticked->getBody())->toContain('Tick the box');
	expect($this->collections->collectionExists('jsimp-members'))->toBeFalse();

	$done = (string)post(JUMPSTART_PAGE, ['step' => 'install', 'token' => $token, 'users' => '1', 'trust' => '1', 'rows' => $rows, 'keep' => $rows])->getBody();

	expect($done)->not->toContain('could not be imported');
	expect($this->objects->existsObject('jsimp-members', 'ada'))->toBeTrue();
	expect($this->objects->existsObject('jsimp-members', 'bob'))->toBeTrue();
});

test('a row can be left out, and what needs it goes with it', function (): void {
	$definition = [
		'schemas'     => [packageSchema('jsimp-drink'), packageSchema('jsimp-snack')],
		'collections' => ['custom' => [packageCollection('jsimp-drinks', 'jsimp-drink'), packageCollection('jsimp-snacks', 'jsimp-snack')]],
		'objects'     => [
			['collection' => 'jsimp-drinks', 'id' => 'latte', 'data' => ['id' => 'latte', 'title' => 'Latte']],
			['collection' => 'jsimp-snacks', 'id' => 'scone', 'data' => ['id' => 'scone', 'title' => 'Scone']],
		],
	];
	$html = (string)($this->upload)($definition)->getBody();
	$rows = array_keys(reviewRows($html));

	expect($rows)->toBe(['schema:jsimp-drink', 'schema:jsimp-snack', 'collection:jsimp-drinks', 'collection:jsimp-snacks', 'objects:jsimp-drinks', 'objects:jsimp-snacks']);
	expect($html)->toContain('data-needs="schema:jsimp-drink"')->toContain('data-needs="collection:jsimp-drinks"');

	// Only the drinks schema is unticked: its collection and objects are still sent as ticked.
	$keep = array_values(array_diff($rows, ['schema:jsimp-drink']));

	// Looked at again, the rows that need it say why they are left out.
	$again = (string)post(JUMPSTART_PAGE, ['step' => 'review', 'token' => stagedToken($html), 'rows' => $rows, 'keep' => $keep])->getBody();
	expect(reviewRows($again))->toMatchArray(['schema:jsimp-drink' => false, 'collection:jsimp-drinks' => false, 'objects:jsimp-drinks' => false, 'collection:jsimp-snacks' => true]);

	$done = post(JUMPSTART_PAGE, ['step' => 'install', 'token' => stagedToken($html), 'rows' => $rows, 'keep' => $keep]);

	expect((string)$done->getBody())->toContain('Imported My Site')->not->toContain('could not be imported');
	expect($this->schemas->schemaExists('jsimp-drink'))->toBeFalse();
	expect($this->collections->collectionExists('jsimp-drinks'))->toBeFalse();
	expect($this->objects->existsObject('jsimp-snacks', 'scone'))->toBeTrue();
});

test('a file that is not a JumpStart is refused, and nothing waits', function (): void {
	$response = ($this->send)('not json at all', 'notes.json');
	$html     = (string)$response->getBody();

	expect($response->getStatusCode())->toBe(400);
	expect($html)->toContain('role="alert"')->toContain('name="jumpstart"')->not->toContain('name="token"');
	expect((string)post(JUMPSTART_PAGE, ['step' => 'review'])->getBody())->toContain('Choose a JumpStart file to import.');
});
