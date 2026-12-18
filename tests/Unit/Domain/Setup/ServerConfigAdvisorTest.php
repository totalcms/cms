<?php

declare(strict_types=1);

use TotalCMS\Domain\Setup\Service\ServerConfigAdvisor;
use TotalCMS\Domain\Twig\Adapter\AdminTwigAdapter;

// The setup wizard's server step hands these rules to an operator to paste
// into their web server. A wrong prefix routes every page to a 404, and a
// missing deny rule leaves tcms-data (users, password hashes, API keys)
// downloadable. So each layout below is a real folder tree, and the rules are
// checked as text an operator would paste.

beforeEach(function (): void {
	$this->savedServer = $_SERVER;
	$this->docroot     = tcmsTestTempDir('server-advisor');
	$this->advisor     = new ServerConfigAdvisor(test()->createStub(AdminTwigAdapter::class));
});

afterEach(function (): void {
	$_SERVER = $this->savedServer;
	restoreProjectRoot();
	recursiveDelete($this->docroot);
});

/**
 * Lay out a project at $relative under the docroot: public/ and tcms-data/.
 * $relative '' makes the project root the docroot itself.
 */
function advisorProject(string $docroot, string $relative, bool $dataInside = true): string
{
	$root = rtrim($docroot . '/' . $relative, '/');
	mkdir($root . '/public', 0o777, true);
	if ($dataInside) {
		mkdir($root . '/tcms-data', 0o777, true);
	}
	useProjectRoot($root);

	return $root;
}

describe('ServerConfigAdvisor::detectServer', function (): void {
	it('groups servers by the rules they read', function (string $software, string $family): void {
		$_SERVER['SERVER_SOFTWARE'] = $software;

		expect($this->advisor->detectServer())->toBe($family)
			->and($this->advisor->serverSoftware())->toBe($software);
	})->with([
		'Apache'    => ['Apache/2.4.62 (Unix)', 'apache'],
		'LiteSpeed' => ['LiteSpeed', 'apache'],
		'nginx'     => ['nginx/1.27.2', 'nginx'],
		'OpenResty' => ['openresty/1.25.3.1', 'nginx'],
		'Caddy'     => ['Caddy', 'unknown'],
		'nothing'   => ['', 'unknown'],
	]);

	it('says unknown when the server sends no name at all', function (): void {
		unset($_SERVER['SERVER_SOFTWARE']);

		expect($this->advisor->detectServer())->toBe('unknown')
			->and($this->advisor->serverSoftware())->toBe('');
	});
});

describe('ServerConfigAdvisor with public/ as the docroot', function (): void {
	beforeEach(function (): void {
		$root                     = advisorProject($this->docroot, '', dataInside: false);
		$_SERVER['DOCUMENT_ROOT'] = $root . '/public';
	});

	it('needs no prefix and no deny rule', function (): void {
		expect($this->advisor->publicUrlPrefix())->toBe('')
			->and($this->advisor->installUrlPrefix())->toBe('')
			->and($this->advisor->tcmsDataReachable())->toBeFalse();
	});

	it('routes to /index.php', function (): void {
		expect($this->advisor->apacheRewrite())
			->toContain('RewriteRule ^ /index.php [QSA,L]')
			->not->toContain('tcms-data');
		expect($this->advisor->layout())->toBe('docroot');
		expect($this->advisor->nginxConfig())
			->toContain('try_files $uri $uri/ /index.php?$query_string;')
			->not->toContain('deny all');
	});
});

describe('ServerConfigAdvisor with the project in a folder under the docroot', function (): void {
	// The Stacks layout: a site whose docroot holds the CMS several folders down.
	beforeEach(function (): void {
		advisorProject($this->docroot, 'rw_common/plugins/stacks/tcms');
		$_SERVER['DOCUMENT_ROOT'] = $this->docroot . '/';
	});

	it('finds the path to public/ and to the install', function (): void {
		expect($this->advisor->publicUrlPrefix())->toBe('/rw_common/plugins/stacks/tcms/public')
			->and($this->advisor->installUrlPrefix())->toBe('/rw_common/plugins/stacks/tcms');
	});

	it('sees that tcms-data can be reached by URL', function (): void {
		expect($this->advisor->tcmsDataReachable())->toBeTrue()
			->and($this->advisor->tcmsDataUrlPath())->toBe('/rw_common/plugins/stacks/tcms/tcms-data/');
	});

	it('blocks tcms-data before anything else in the Apache rules', function (): void {
		$rules = $this->advisor->apacheRewrite();

		expect($rules)->toContain('RewriteRule ^rw_common/plugins/stacks/tcms/tcms-data/ - [F,L]')
			->toContain('RewriteRule ^ /rw_common/plugins/stacks/tcms/public/index.php [QSA,L]');
		expect(strpos($rules, '[F,L]'))->toBeLessThan((int)strpos($rules, '[QSA,L]'));
	});

	// A relative target is answered with a 404 on hosts that cannot map it
	// back to a URL (IONOS), and a bare RewriteEngine line is an error on
	// every page of a server without mod_rewrite.
	it('writes an absolute target inside IfModule', function (): void {
		$lines = explode("\n", $this->advisor->apacheRewrite());

		expect($lines[0])->toBe('<IfModule mod_rewrite.c>')
			->and(end($lines))->toBe('</IfModule>')
			->and($this->advisor->apacheRules()['route'])->toBe([
				'RewriteCond %{REQUEST_FILENAME} !-f',
				'RewriteCond %{REQUEST_FILENAME} !-d',
				'RewriteRule ^ /rw_common/plugins/stacks/tcms/public/index.php [QSA,L]',
			]);
	});

	it('knows the document root and that the install is inside it', function (): void {
		expect($this->advisor->documentRoot())->toBe(realpath($this->docroot))
			->and($this->advisor->layout())->toBe('subfolder');
	});

	it('blocks tcms-data in the nginx block too', function (): void {
		$config = $this->advisor->nginxConfig();

		expect($config)->toContain("location ~* /rw_common/plugins/stacks/tcms/tcms-data/ {\n\tdeny all;\n\treturn 403;\n}")
			->toContain('try_files $uri $uri/ /rw_common/plugins/stacks/tcms/public/index.php?$query_string;');
	});
});

describe('ServerConfigAdvisor when the paths cannot be related', function (): void {
	it('gives no prefix without a document root', function (): void {
		advisorProject($this->docroot, 'site');
		unset($_SERVER['DOCUMENT_ROOT']);

		expect($this->advisor->publicUrlPrefix())->toBe('')
			->and($this->advisor->tcmsDataUrlPath())->toBe('')
			->and($this->advisor->layout())->toBe('unknown');
	});

	it('gives no prefix when the document root does not exist', function (): void {
		advisorProject($this->docroot, 'site');
		$_SERVER['DOCUMENT_ROOT'] = $this->docroot . '/missing';

		expect($this->advisor->publicUrlPrefix())->toBe('')
			->and($this->advisor->tcmsDataUrlPath())->toBe('')
			->and($this->advisor->layout())->toBe('unknown');
	});

	it('gives no prefix when the project is outside the document root', function (): void {
		// A docroot whose name starts the same way must not count as a parent.
		advisorProject($this->docroot, 'www-cms');
		mkdir($this->docroot . '/www');
		$_SERVER['DOCUMENT_ROOT'] = $this->docroot . '/www';

		expect($this->advisor->publicUrlPrefix())->toBe('')
			->and($this->advisor->tcmsDataReachable())->toBeFalse()
			->and($this->advisor->layout())->toBe('unknown');
	});

	it('uses the real folder when public/ is a link to one with another name', function (): void {
		// Some hosts link public/ to the folder they serve: the rules have to
		// name the folder the web server sees.
		$root = $this->docroot . '/cms';
		mkdir($root, 0o777, true);
		mkdir($this->docroot . '/web');
		symlink($this->docroot . '/web', $root . '/public');
		useProjectRoot($root);
		$_SERVER['DOCUMENT_ROOT'] = $this->docroot;

		expect($this->advisor->publicUrlPrefix())->toBe('/web')
			->and($this->advisor->installUrlPrefix())->toBe('/web');
	});
});

describe('ServerConfigAdvisor::hasApacheHtaccess', function (): void {
	beforeEach(function (): void {
		$this->root = advisorProject($this->docroot, '');
	});

	it('is false with no file', function (): void {
		expect($this->advisor->hasApacheHtaccess())->toBeFalse();
	});

	it('is false for an empty placeholder', function (): void {
		touch($this->root . '/public/.htaccess');

		expect($this->advisor->hasApacheHtaccess())->toBeFalse();
	});

	it('is true for a file with rules in it', function (): void {
		file_put_contents($this->root . '/public/.htaccess', "RewriteEngine On\n");

		expect($this->advisor->hasApacheHtaccess())->toBeTrue();
	});
});

it('asks the admin adapter for the cron command', function (): void {
	$adapter = test()->createStub(AdminTwigAdapter::class);
	$adapter->method('processJobQueueCommand')->willReturn('* * * * * php resources/bin/tcms jobs:process');

	expect((new ServerConfigAdvisor($adapter))->cronCommand())->toBe('* * * * * php resources/bin/tcms jobs:process');
});
