<?php

declare(strict_types=1);

use Slim\App;
use TotalCMS\Domain\AccessGroup\Data\AccessGroupData;
use TotalCMS\Domain\AccessGroup\Repository\AccessGroupRepository;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\RewriteRules\Service\HtaccessFile;
use TotalCMS\Domain\Setup\Data\SetupState;
use TotalCMS\Domain\Setup\Repository\SetupStateRepository;
use TotalCMS\Domain\Setup\Service\SetupStateManager;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;

/*
 * Utilities → Rewrite Rules and the wizard's Install button, through the
 * real routes. The site is a folder tree made for the test, with the install
 * several folders under the document root, as a Stacks site has it. The
 * suite has no network, so the installer's test request gets no answer:
 * "could not test" is the first result, as on a host that cannot reach
 * itself, and "install without the test" is how the file gets written.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->app->getContainer()->get(CollectionSaver::class)->saveCollection(['id' => 'blog', 'name' => 'Blog', 'schema' => 'blog']);

	$this->savedServer = $_SERVER;
	$made              = tcmsTestTempDir('rewrite-rules-site');
	is_dir($made) || mkdir($made, 0o777, true);
	$this->docroot = (string)realpath($made);
	$project       = $this->docroot . '/rw_common/plugins/stacks/tcms';
	mkdir($project . '/public', 0o777, true);
	mkdir($project . '/tcms-data', 0o777, true);
	useProjectRoot($project);
	$_SERVER['DOCUMENT_ROOT']   = $this->docroot;
	$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4.62 (Unix)';

	$this->file = $this->docroot . '/.htaccess';
	$this->page = fn (): string => (string)get('/admin/utils/rewrite-rules')->assertOk()->getBody();

	signInAs($this->app, 'admin-user-test-com', 'auth');
});

afterEach(function (): void {
	$_SERVER = $this->savedServer;
	restoreProjectRoot();
	recursiveDelete($this->docroot);
});

/** Sign in as a fixture user whose group is given exactly these utility pages. */
function rewriteRulesSignIn(App $app, string $user, string $group, array $utils): void
{
	$repo  = $app->getContainer()->get(AccessGroupRepository::class);
	$found = $repo->findById($group);
	expect($found)->not->toBeNull();

	$permissions          = $found->permissions;
	$permissions['utils'] = ['all' => false, 'allowed' => $utils];
	$repo->save(new AccessGroupData(['id' => $group, 'description' => $found->description, 'operations' => $found->operations, 'permissions' => $permissions]));

	signInAs($app, $user, 'auth');
}

describe('the page', function (): void {
	test('shows the site rules, the file they go in, and an Install button', function (): void {
		$html = ($this->page)();

		expect($html)->toContain('<h1>Rewrite Rules</h1>')
			->toContain(htmlspecialchars($this->file))
			->toContain('RewriteRule ^ /rw_common/plugins/stacks/tcms/public/index.php [QSA,L]')
			->toContain('name="do" value="install-site"')
			->toContain('name="csrf_token"');
	});

	test('shows the rules as text: a line such as <IfModule> is not read as a tag', function (): void {
		expect(($this->page)())->toContain('&lt;IfModule mod_rewrite.c&gt;')
			->not->toContain('<IfModule');
	});

	test('shows what a file or a form holds as text, never as markup', function (): void {
		file_put_contents($this->file, "RewriteEngine On\nRewriteRule ^ /<b>elsewhere</b>.php [L]\n");
		post('/admin/utils/rewrite-rules/save', ['do' => 'add-pretty', 'collection' => '"><script>alert(1)</script>', 'path' => '/x/<i>post</i>.php'])->assertStatus(302);

		$html = ($this->page)();
		expect($html)->toContain('/&lt;b&gt;elsewhere&lt;/b&gt;.php')
			->not->toContain('<b>elsewhere</b>')
			->not->toContain('<script>alert(1)</script>')
			->not->toContain('<i>post</i>');

		$built = (string)post('/admin/utils/rewrite-rules', ['collection' => 'blog', 'path' => '/blog/"><i>post</i>.php'])->assertOk()->getBody();
		expect($built)->not->toContain('<i>post</i>');
	});

	test('still builds the pretty URL rules for a collection', function (): void {
		$html = (string)post('/admin/utils/rewrite-rules', ['collection' => 'blog', 'path' => '/blog/post.php'])->assertOk()->getBody();

		expect($html)->toContain('RewriteRule ^blog/([\w-]+)/?$ /blog/post.php?id=$1 [L,QSA]')
			->toContain('name="do" value="add-pretty"');
	});

	test('says so when the collection is not there, without an error', function (): void {
		$html = (string)post('/admin/utils/rewrite-rules', ['collection' => 'no-such-collection', 'path' => '/x/post.php'])->assertOk()->getBody();

		expect($html)->not->toContain('Error rendering template')
			->not->toContain('name="do" value="add-pretty"');
	});

	test('offers no button on nginx, which does not read the file', function (): void {
		$_SERVER['SERVER_SOFTWARE'] = 'nginx/1.27.2';

		expect(($this->page)())->not->toContain('name="do" value="install-site"')
			->toContain('try_files $uri $uri/ /rw_common/plugins/stacks/tcms/public/index.php?$query_string;');
	});
});

describe('saving', function (): void {
	test('writes nothing when the test request gets no answer, and says how to go on', function (): void {
		post('/admin/utils/rewrite-rules/save', ['do' => 'install-site'])->assertStatus(302);

		expect(file_exists($this->file))->toBeFalse()
			->and(($this->page)())->toContain('name="skip_test" value="1"');
	});

	test('installs the site rules, and the page then says they are installed', function (): void {
		file_put_contents($this->file, "Options -Indexes\n");

		$response = post('/admin/utils/rewrite-rules/save', ['do' => 'install-site', 'skip_test' => '1']);

		expect($response->getStatusCode())->toBe(302)
			->and($response->getHeaderLine('Location'))->toEndWith('/utils/rewrite-rules')
			->and((string)file_get_contents($this->file))->toStartWith("Options -Indexes\n\n" . HtaccessFile::BEGIN)
			->toContain('RewriteRule ^ /rw_common/plugins/stacks/tcms/public/index.php [QSA,L]');

		$html = ($this->page)();
		expect($html)->toContain('name="do" value="remove-site"')
			->not->toContain('name="do" value="install-site"')
			->toContain('.htaccess.tcms-backup-');
	});

	test('adds a collection\'s pretty URLs above the last rule, and takes them out again', function (): void {
		post('/admin/utils/rewrite-rules/save', ['do' => 'install-site', 'skip_test' => '1'])->assertStatus(302);
		post('/admin/utils/rewrite-rules/save', ['do' => 'add-pretty', 'collection' => 'blog', 'path' => '/blog/post.php'])->assertStatus(302);

		$rules = (string)file_get_contents($this->file);
		expect($rules)->toContain('RewriteRule ^blog/([\w-]+)/?$ /blog/post.php?id=$1 [L,QSA]')
			->and(strpos($rules, '/blog/post.php?id=$1'))->toBeLessThan((int)strpos($rules, '/public/index.php [QSA,L]'))
			->and(($this->page)())->toContain('name="do" value="remove-pretty"');

		post('/admin/utils/rewrite-rules/save', ['do' => 'remove-pretty', 'collection' => 'blog'])->assertStatus(302);
		expect((string)file_get_contents($this->file))->not->toContain('/blog/post.php');
	});

	test('takes no rule for a collection that does not exist, or an action it does not know', function (array $body): void {
		post('/admin/utils/rewrite-rules/save', $body + ['skip_test' => '1'])->assertStatus(302);

		expect(file_exists($this->file))->toBeFalse();
	})->with([
		'no such collection' => [['do' => 'add-pretty', 'collection' => 'no-such-collection', 'path' => '/x/post.php']],
		'a path with a rule' => [['do' => 'add-pretty', 'collection' => 'blog', 'path' => "/blog/post.php\nRewriteRule ^ /x [R]"]],
		'unknown action'     => [['do' => 'write-anything']],
	]);

	test('says why in words when the file cannot be written', function (): void {
		file_put_contents($this->file, "Options -Indexes\n");
		chmod($this->file, 0o444);

		post('/admin/utils/rewrite-rules/save', ['do' => 'install-site', 'skip_test' => '1'])->assertStatus(302);
		$html = ($this->page)();
		chmod($this->file, 0o644);

		expect($html)->toContain('rewrite-notice')
			->toContain('The web server is not allowed to write this file.')
			->not->toContain('rewrite_rules.result_')
			->and(file_get_contents($this->file))->toBe("Options -Indexes\n");
	});

	test('is refused without the CSRF token', function (): void {
		TotalCMS\Slim\Pest\withHeader('X-CSRF-Token', 'not-the-token');

		expect(post('/admin/utils/rewrite-rules/save', ['do' => 'install-site', 'skip_test' => '1'])->getStatusCode())->toBe(403)
			->and(file_exists($this->file))->toBeFalse();
	});
});

describe('who may use it', function (): void {
	test('the page needs its grant, and the old Pretty URL grant is not one', function (): void {
		rewriteRulesSignIn($this->app, 'editor-user-test-com', 'editor', ['pretty-url']);
		get('/admin/utils/rewrite-rules')->assertForbidden();

		rewriteRulesSignIn($this->app, 'editor-user-test-com', 'editor', ['rewrite-rules']);
		get('/admin/utils/rewrite-rules')->assertOk();
	});

	test('writing the file is for a super admin: a user with the page sees the rules and no button', function (): void {
		rewriteRulesSignIn($this->app, 'editor-user-test-com', 'editor', ['rewrite-rules']);

		expect(($this->page)())->not->toContain('name="do" value="install-site"');
		expect(post('/admin/utils/rewrite-rules/save', ['do' => 'install-site', 'skip_test' => '1'])->getStatusCode())->toBe(403)
			->and(file_exists($this->file))->toBeFalse();
	});
});

describe('the Server Checker', function (): void {
	test('says the rules are missing and links to the page', function (): void {
		expect((string)get('/admin/utils/server-checker')->assertOk()->getBody())
			->toContain('href="utils/rewrite-rules"')
			->toContain('Not installed');
	});
});

describe('the setup wizard', function (): void {
	beforeEach(function (): void {
		// The wizard on its last step. The admin it made at the account step is
		// signed in, as the wizard leaves them.
		$this->app->getContainer()->get(SetupStateRepository::class)->write(new SetupState(['environment', 'data-path', 'account', 'license', 'error-monitoring']));
		expect($this->app->getContainer()->get(SetupStateManager::class)->isSetupComplete())->toBeFalse();
	});

	test('offers an Install button that still works once the step has been shown', function (): void {
		$html = (string)get('/setup/server-config')->assertOk()->getBody();

		expect($html)->toContain('action="/admin/utils/rewrite-rules/save"')
			->toContain('name="csrf_token"')
			->toContain('name="do" value="install-site"')
			->toContain(htmlspecialchars($this->file))
			->toContain('&lt;IfModule mod_rewrite.c&gt;')
			->not->toContain('<IfModule');

		// Showing the last step is what completes setup and closes the wizard,
		// so the button cannot post to a wizard address.
		expect($this->app->getContainer()->get(SetupStateManager::class)->isSetupComplete())->toBeTrue();

		$response = post('/admin/utils/rewrite-rules/save', ['do' => 'install-site', 'skip_test' => '1']);

		expect($response->getStatusCode())->toBe(302)
			->and($response->getHeaderLine('Location'))->toEndWith('/utils/rewrite-rules')
			->and((string)file_get_contents($this->file))->toContain('RewriteRule ^ /rw_common/plugins/stacks/tcms/public/index.php [QSA,L]')
			->and(($this->page)())->toContain('The rules are installed.');
	});

	test('shows the rules and no button to a visitor who is not signed in', function (): void {
		session_destroy();
		$this->setUpApp(bootstrap());

		$html = (string)get('/setup/server-config')->assertOk()->getBody();

		expect($html)->toContain('&lt;IfModule mod_rewrite.c&gt;')
			->not->toContain('name="do" value="install-site"');
	});
});
