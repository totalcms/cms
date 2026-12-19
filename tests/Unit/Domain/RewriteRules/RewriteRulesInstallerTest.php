<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TotalCMS\Domain\RewriteRules\Data\RewriteBlock;
use TotalCMS\Domain\RewriteRules\Service\HtaccessFile;
use TotalCMS\Domain\RewriteRules\Service\RewriteProbe;
use TotalCMS\Domain\RewriteRules\Service\RewriteRuleBuilder;
use TotalCMS\Domain\RewriteRules\Service\RewriteRulesInstaller;
use TotalCMS\Domain\Setup\Service\ServerConfigAdvisor;
use TotalCMS\Domain\Twig\Adapter\AdminTwigAdapter;
use TotalCMS\Support\HttpClientInterface;
use TotalCMS\Support\HttpResponse;

// Utilities → Rewrite Rules writes the site's own .htaccess, the one file
// that can take every page of the site down, the admin included. So each
// case is a real folder tree, and the web server is a stand-in that answers
// the installer's test requests the way Apache would.

/**
 * The web server, as the installer's test requests see it. `rewrite` is what
 * a rewritten URL in the test folder answers; `file` what a plain file does.
 */
final class RewriteRulesInstallerTest implements HttpClientInterface
{
	/** @var list<string> */
	public array $requests = [];

	/** Answer for a plain file once the site's own .htaccess has a Total CMS block. */
	public ?int $fileAfterInstall = null;

	/** Runs once, on the first request: something that happens to the site while the test is under way. */
	public ?Closure $meanwhile = null;

	public function __construct(public string $docroot, public string $rewrite = 'works', public string $file = 'served')
	{
	}

	public function request(string $method, string $url, array $options = []): HttpResponse
	{
		$this->requests[] = $url;
		if ($this->meanwhile !== null) {
			[$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
			$meanwhile();
		}
		$path             = (string)parse_url($url, PHP_URL_PATH);
		$folder           = $this->docroot . dirname($path);
		$pong             = is_file($folder . '/pong.txt') ? (string)file_get_contents($folder . '/pong.txt') : null;

		if ($this->file === 'unreachable') {
			throw new RuntimeException('Connection refused');
		}
		if (str_ends_with($path, '/pong.txt')) {
			$installed = is_file($this->docroot . '/.htaccess') && HtaccessFile::block((string)file_get_contents($this->docroot . '/.htaccess')) !== null;
			if ($installed && $this->fileAfterInstall !== null) {
				return new HttpResponse($this->fileAfterInstall, 'Internal Server Error');
			}

			return $pong === null ? new HttpResponse(404, 'Not Found') : new HttpResponse(200, $pong);
		}

		return match ($this->rewrite) {
			'works'   => new HttpResponse(200, (string)$pong),
			'ignored' => new HttpResponse(404, 'Not Found'),
			'error'   => new HttpResponse(500, 'Internal Server Error'),
			default   => new HttpResponse(401, 'Authorization Required'),
		};
	}
}

beforeEach(function (): void {
	$this->savedServer = $_SERVER;
	$made              = tcmsTestTempDir('rewrite-rules');
	is_dir($made) || mkdir($made, 0o777, true);
	// The real path: on macOS the temp folder is behind a link.
	$this->docroot = (string)realpath($made);
	expect($this->docroot)->not->toBe('');
	$this->project     = $this->docroot . '/rw_common/plugins/stacks/tcms';
	mkdir($this->project . '/public', 0o777, true);
	mkdir($this->project . '/tcms-data', 0o777, true);
	useProjectRoot($this->project);

	$_SERVER['DOCUMENT_ROOT']   = $this->docroot;
	$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4.62 (Unix)';

	$this->file   = $this->docroot . '/.htaccess';
	$this->server = new RewriteTestServer($this->docroot);

	$advisor         = new ServerConfigAdvisor(test()->createStub(AdminTwigAdapter::class));
	$this->builder   = new RewriteRuleBuilder($advisor);
	$this->installer = new RewriteRulesInstaller($advisor, $this->builder, new RewriteProbe($this->server), new NullLogger());

	$this->site      = new RewriteBlock(siteRules: true);
	$this->save      = fn (RewriteBlock $block, bool $skipTest = false) => $this->installer->save($block, 'https://example.test', $skipTest);
	$this->backups   = fn (): array => glob($this->docroot . '/.htaccess.tcms-backup-*') ?: [];
	$this->leftovers = fn (): array => glob($this->docroot . '/tcms-rewrite-test-*') ?: [];
});

afterEach(function (): void {
	$_SERVER = $this->savedServer;
	restoreProjectRoot();
	@chmod($this->docroot, 0o777);
	recursiveDelete($this->docroot);
});

describe('the rules that are written', function (): void {
	it('keeps tcms-data private first, then page rules, then sends the rest to Total CMS', function (): void {
		$block = $this->builder->block(new RewriteBlock(true, ['blog' => '/blog/post.php']));

		$deny   = strpos($block, 'RewriteRule ^rw_common/plugins/stacks/tcms/tcms-data/ - [F,L]');
		$pretty = strpos($block, 'RewriteRule ^blog/([\w-]+)/?$ /blog/post.php?id=$1 [L,QSA]');
		$route  = strpos($block, 'RewriteRule ^ /rw_common/plugins/stacks/tcms/public/index.php [QSA,L]');

		expect($deny)->toBeInt()->and($pretty)->toBeGreaterThan($deny)->and($route)->toBeGreaterThan($pretty);
	});

	it('is safe on a server without mod_rewrite, and starts and ends with its markers', function (): void {
		$lines = explode("\n", $this->builder->block($this->site));

		expect($lines[0])->toBe(HtaccessFile::BEGIN)
			->and(end($lines))->toBe(HtaccessFile::END)
			->and($lines)->toContain('<IfModule mod_rewrite.c>', '</IfModule>', 'RewriteEngine On');
	});

	it('reads back from the file what it was built from', function (): void {
		$block = new RewriteBlock(true, ['blog' => '/blog/post.php', 'news' => '/company/news/item.php']);

		expect(HtaccessFile::read($this->builder->block($block) . "\n"))->toEqual($block);

		$pagesOnly = new RewriteBlock(false, ['blog' => '/blog/post.php']);
		expect(HtaccessFile::read($this->builder->block($pagesOnly)))->toEqual($pagesOnly)
			->and($this->builder->block($pagesOnly))->not->toContain('index.php [QSA,L]');
	});
});

describe('installing', function (): void {
	it('creates the file when there is none', function (): void {
		expect($this->installer->status()->site)->toBe('missing');

		$result = ($this->save)($this->site);

		expect($result->ok)->toBeTrue()
			->and($result->code)->toBe('installed')
			->and(file_get_contents($this->file))->toBe($this->builder->block($this->site) . "\n")
			->and($this->installer->status()->site)->toBe('installed')
			->and(($this->backups)())->toBe([]);
	});

	it('appends to a file that is there, and keeps a copy of it first', function (): void {
		$mine = "# Force HTTPS\nRewriteEngine On\nRewriteCond %{HTTPS} off\nRewriteRule ^(.*)$ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]\n";
		file_put_contents($this->file, $mine);

		$result = ($this->save)($this->site);

		expect($result->code)->toBe('installed')
			->and(file_get_contents($this->file))->toBe($mine . "\n" . $this->builder->block($this->site) . "\n");

		$backups = ($this->backups)();
		expect($backups)->toHaveCount(1)
			->and(file_get_contents($backups[0]))->toBe($mine)
			->and($result->backup)->toBe(basename($backups[0]));
	});

	it('never drops a line of the file that was there', function (string $mine): void {
		file_put_contents($this->file, $mine);

		($this->save)($this->site);
		($this->save)(new RewriteBlock(siteRules: true, prettyUrls: ['blog' => '/blog/post.php']));

		expect(file_get_contents($this->file))->toStartWith(rtrim($mine, "\r\n"));

		($this->save)(new RewriteBlock());

		// The one difference: a file that ended without a newline now ends with one.
		expect(file_get_contents($this->file))->toBe(rtrim($mine, "\r\n") . (str_contains($mine, "\r\n") ? "\r\n" : "\n"));
	})->with([
		'a WordPress file' => ["# BEGIN WordPress\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\n</IfModule>\n# END WordPress\n"],
		'no final newline' => ["Options -Indexes\nErrorDocument 404 /404.html"],
		'Windows endings'  => ["Options -Indexes\r\nAddType text/plain .txt\r\n"],
	]);

	it('appends to what the file holds when it is written, not what it held when the test began', function (): void {
		file_put_contents($this->file, "Options -Indexes\n");
		$this->server->meanwhile = fn () => file_put_contents($this->file, "Options -Indexes\nErrorDocument 404 /404.html\n");

		$result = ($this->save)($this->site);

		expect($result->code)->toBe('installed')
			->and(file_get_contents($this->file))->toBe("Options -Indexes\nErrorDocument 404 /404.html\n\n" . $this->builder->block($this->site) . "\n")
			->and(file_get_contents(($this->backups)()[0]))->toBe("Options -Indexes\nErrorDocument 404 /404.html\n");
	});

	it('writes into the file a link points at, and the link stays a link', function (): void {
		mkdir($this->docroot . '/shared');
		$real = $this->docroot . '/shared/htaccess';
		file_put_contents($real, "Options -Indexes\n");
		symlink($real, $this->file);

		($this->save)($this->site);

		expect(is_link($this->file))->toBeTrue()
			->and(file_get_contents($real))->toBe("Options -Indexes\n\n" . $this->builder->block($this->site) . "\n");
	});

	it('leaves the test folder behind in no case', function (string $rewrite): void {
		$this->server->rewrite = $rewrite;
		($this->save)($this->site);

		expect(($this->leftovers)())->toBe([]);
	})->with(['works', 'ignored', 'error', 'unclear']);

	it('adds a page rule to the block that is there, without another backup or another test', function (): void {
		file_put_contents($this->file, "Options -Indexes\n");
		($this->save)($this->site);
		$requests = count($this->server->requests);

		$result = ($this->save)($this->site->withPrettyUrl('blog', '/blog/post.php'));

		expect($result->code)->toBe('updated')
			->and($this->installer->status()->prettyUrls)->toBe(['blog' => '/blog/post.php'])
			->and(file_get_contents($this->file))->toStartWith("Options -Indexes\n\n# BEGIN Total CMS\n")
			->and(($this->backups)())->toHaveCount(1)
			->and($this->server->requests)->toHaveCount($requests);
	});

	it('says so when there is nothing to change', function (): void {
		($this->save)($this->site);
		$before = file_get_contents($this->file);

		expect(($this->save)($this->site)->code)->toBe('unchanged')
			->and(file_get_contents($this->file))->toBe($before);
	});

	it('takes its block out again, and a file it made goes with it', function (): void {
		($this->save)($this->site->withPrettyUrl('blog', '/blog/post.php'));

		expect(($this->save)($this->site)->code)->toBe('updated')
			->and($this->installer->status()->prettyUrls)->toBe([]);

		expect(($this->save)(new RewriteBlock())->code)->toBe('removed')
			->and(file_exists($this->file))->toBeFalse();
	});

	it('takes its block out of a file that had rules before, and those stay', function (): void {
		file_put_contents($this->file, "Options -Indexes\n");
		($this->save)($this->site);
		($this->save)(new RewriteBlock());

		expect(file_get_contents($this->file))->toBe("Options -Indexes\n");
	});
});

describe('the test before the first write', function (): void {
	it('refuses when the server answers a rewrite rule with an error', function (): void {
		file_put_contents($this->file, "Options -Indexes\n");
		$this->server->rewrite = 'error';

		$result = ($this->save)($this->site);

		expect($result->ok)->toBeFalse()
			->and($result->code)->toBe('test_error')
			->and(file_get_contents($this->file))->toBe("Options -Indexes\n")
			->and(($this->backups)())->toBe([]);
	});

	it('refuses when the server does not read the rules at all', function (): void {
		$this->server->rewrite = 'ignored';

		expect(($this->save)($this->site)->code)->toBe('test_ignored')
			->and(file_exists($this->file))->toBeFalse();
	});

	it('says it could not test when the site cannot be reached from the server, and installs when told to go on', function (string $rewrite, string $file): void {
		$this->server->rewrite = $rewrite;
		$this->server->file    = $file;

		expect(($this->save)($this->site)->code)->toBe('test_unknown')
			->and(file_exists($this->file))->toBeFalse();

		expect(($this->save)($this->site, true)->code)->toBe('installed')
			->and(file_get_contents($this->file))->toContain(HtaccessFile::BEGIN);
	})->with([
		'no connection'         => ['works', 'unreachable'],
		'a login in the way'    => ['unclear', 'served'],
	]);

	it('puts the file back when the site stops answering after the write', function (): void {
		file_put_contents($this->file, "Options -Indexes\n");
		$this->server->fileAfterInstall = 500;

		$result = ($this->save)($this->site);

		expect($result->ok)->toBeFalse()
			->and($result->code)->toBe('rolled_back')
			->and(file_get_contents($this->file))->toBe("Options -Indexes\n");
	});

	it('removes a file it made when the site stops answering after the write', function (): void {
		$this->server->fileAfterInstall = 500;

		expect(($this->save)($this->site)->code)->toBe('rolled_back')
			->and(file_exists($this->file))->toBeFalse();
	});
});

describe('what it will not do', function (): void {
	it('writes nothing on nginx, which does not read the file', function (): void {
		$_SERVER['SERVER_SOFTWARE'] = 'nginx/1.27.2';

		expect($this->installer->status()->canInstall)->toBeFalse()
			->and($this->installer->status()->reason)->toBe('nginx')
			->and(($this->save)($this->site)->code)->toBe('nginx')
			->and(file_exists($this->file))->toBeFalse();
	});

	it('writes nothing when it cannot tell where the site\'s folder is', function (): void {
		unset($_SERVER['DOCUMENT_ROOT']);

		expect($this->installer->status()->reason)->toBe('layout')
			->and(($this->save)($this->site)->code)->toBe('layout');
	});

	it('writes nothing into a folder it may not write to', function (): void {
		chmod($this->docroot, 0o555);
		if (is_writable($this->docroot)) {
			$this->markTestSkipped('Running as a user that may write anywhere.');
		}

		expect($this->installer->status()->reason)->toBe('not_writable')
			->and(($this->save)($this->site)->code)->toBe('not_writable');
	});

	it('writes nothing to a file it cannot read, where it would not know what to keep', function (): void {
		file_put_contents($this->file, "Options -Indexes\n");
		chmod($this->file, 0o200);

		$status = $this->installer->status();
		$result = ($this->save)($this->site, true);
		chmod($this->file, 0o644);

		expect($status->canInstall)->toBeFalse()
			->and($status->reason)->toBe('not_readable')
			->and($result->ok)->toBeFalse()
			->and($result->code)->toBe('not_readable')
			->and(file_get_contents($this->file))->toBe("Options -Indexes\n")
			->and(($this->backups)())->toBe([]);
	});

	it('leaves a block with a marker missing for a person to mend', function (): void {
		file_put_contents($this->file, "# BEGIN Total CMS\nRewriteEngine On\n");

		expect($this->installer->status()->reason)->toBe('damaged')
			->and(($this->save)($this->site)->code)->toBe('damaged')
			->and(file_get_contents($this->file))->toBe("# BEGIN Total CMS\nRewriteEngine On\n");
	});

	it('takes no page path that could carry a rule of its own', function (string $path): void {
		expect(($this->save)($this->site->withPrettyUrl('blog', $path))->code)->toBe('invalid')
			->and(file_exists($this->file))->toBeFalse();
	})->with([
		'a second line'    => ["/blog/post.php\nRewriteRule ^ https://evil.example/ [R]"],
		'a space'          => ['/blog/post.php [R=301]'],
		'up a folder'      => ['/blog/../../secret.php'],
		'not a PHP page'   => ['/blog/post.html'],
		'no leading slash' => ['blog/post.php'],
		'a pattern'        => ['/blog/(.*)/post.php'],
	]);

	it('takes no collection id that is not one', function (): void {
		expect(($this->save)($this->site->withPrettyUrl("blog)\nDeny", '/blog/post.php'))->code)->toBe('invalid');
	});
});

describe('what it reports', function (): void {
	it('names the file it would change', function (): void {
		$status = $this->installer->status();

		expect($status->file)->toBe($this->file)
			->and($status->exists)->toBeFalse()
			->and($status->canInstall)->toBeTrue()
			->and($status->reason)->toBe('');
	});

	it('sees a block somebody changed by hand as out of date, and puts it right', function (): void {
		($this->save)($this->site);
		file_put_contents($this->file, str_replace('/public/index.php', '/old/index.php', (string)file_get_contents($this->file)));

		expect($this->installer->status()->site)->toBe('outdated')
			->and(($this->save)($this->site)->code)->toBe('updated')
			->and($this->installer->status()->site)->toBe('installed');
	});

	it('sees rules pasted in by hand as in place', function (): void {
		file_put_contents($this->file, "RewriteEngine On\nRewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\nRewriteRule ^(.*)$ rw_common/plugins/stacks/tcms/public/index.php [QSA,L]\n");

		expect($this->installer->status()->site)->toBe('manual');
	});

	it('warns about another rule that takes every request first', function (): void {
		file_put_contents($this->file, "# BEGIN WordPress\nRewriteEngine On\nRewriteRule . /index.php [L]\n# END WordPress\n");

		$status = $this->installer->status();

		expect($status->site)->toBe('missing')
			->and($status->blockedBy)->toBe('/index.php');
	});

	it('sees the file a project ships with when public/ is the site\'s folder', function (): void {
		file_put_contents($this->project . '/public/.htaccess', "RewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule ^ %{ENV:TCMS_BASE}index.php [QSA,L]\n");
		$_SERVER['DOCUMENT_ROOT'] = $this->project . '/public';

		$status = $this->installer->status();

		expect($status->site)->toBe('manual')
			->and($status->file)->toBe($this->project . '/public/.htaccess');
	});
});
