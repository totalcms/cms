<?php

declare(strict_types=1);

use TotalCMS\CLI\Command\BuilderFrontendCommand;
use TotalCMS\CLI\Command\BuilderInitCommand;
use TotalCMS\CLI\Command\Skill\SkillInstallCommand;
use TotalCMS\CLI\Command\StarterExportCommand;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Skill\Service\SkillInstaller;
use TotalCMS\Support\Config;
use TotalCMS\Support\PathResolver;
use TotalCMS\TotalCMS;

// skill:install, builder:init and builder:frontend write into the project
// folder, beside tcms-data. Each test points the project root (and the
// docroot) at a temp folder, so a run never writes into this checkout.

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	$this->setUpApp(bootstrap());
	$this->project = tcmsTestTempDir('cli-project');
	mkdir($this->project . '/public', 0o777, true);
	// builder:frontend wants the layout `composer create-project` makes: a
	// composer.json, and Total CMS at public/index.php.
	file_put_contents($this->project . '/composer.json', '{"name":"test/site"}');
	file_put_contents($this->project . '/public/index.php', '<?php');
	useProjectRoot($this->project);
	$this->config          = $this->app->getContainer()->get(TotalCMS::class)->container()->get(Config::class);
	$this->config->docroot = $this->project . '/public';
});

afterEach(function (): void {
	restoreProjectRoot();
	recursiveDelete($this->project);
});

describe('skill:install', function (): void {
	beforeEach(function (): void {
		$this->tester = siteCommandTester($this->app, SkillInstallCommand::class);
		$this->target = $this->project . '/.claude/skills/totalcms';
	});

	it('copies the agent skill into the project and says where', function (): void {
		$exit = $this->tester->execute([]);

		expect($exit)->toBe(0)
			->and(is_file($this->target . '/SKILL.md'))->toBeTrue()
			->and($this->tester->getDisplay())->toContain("Agent skill installed to {$this->target}")
			->toMatch('/\d+ file\(s\) written/')
			->toContain('skill:install --check');
	});

	it('reports what it wrote with --json', function (): void {
		$this->tester->execute(['--json' => true]);
		$data = json_decode($this->tester->getDisplay(), true);

		expect($data['installed'])->toBeTrue()
			->and($data['target'])->toBe($this->target)
			->and($data['copied'])->not->toBeEmpty()
			->and($data['failed'])->toBe([])
			->and($data['extensions'])->toHaveKeys(['installed', 'removed', 'skipped']);
	});

	it('--check fails until the skill is installed, then passes', function (): void {
		expect($this->tester->execute(['--check' => true]))->toBe(1)
			->and($this->tester->getDisplay())->toContain('Agent skill is not installed.');

		$this->tester->execute([]);

		expect($this->tester->execute(['--check' => true]))->toBe(0)
			->and($this->tester->getDisplay())->toContain('Agent skill is current');
	});

	it('--check names the files a newer release changed', function (): void {
		// An install made from an older release: its stamp records other hashes.
		$this->tester->execute([]);
		$stamp                         = $this->target . '/' . SkillInstaller::MANIFEST;
		$manifest                      = json_decode((string)file_get_contents($stamp), true);
		$manifest['hash']              = 'older';
		$manifest['files']['SKILL.md'] = 'older';
		file_put_contents($stamp, json_encode($manifest));

		expect($this->tester->execute(['--check' => true]))->toBe(1)
			->and($this->tester->getDisplay())->toContain('Agent skill is stale')->toContain('SKILL.md');
	});

	it('--check answers in JSON too', function (): void {
		$this->tester->execute([]);

		expect($this->tester->execute(['--check' => true, '--json' => true]))->toBe(0)
			->and(json_decode($this->tester->getDisplay(), true)['current'])->toBeTrue();
	});

	it('says there is nothing to install when the package ships no skill', function (): void {
		$package = new ReflectionProperty(PathResolver::class, 'packageRoot');
		$saved   = $package->getValue();
		$package->setValue(null, $this->project);
		try {
			$exit = $this->tester->execute([]);
		} finally {
			$package->setValue(null, $saved);
		}

		expect($exit)->toBe(0)
			->and($this->tester->getDisplay())->toContain('Skill source not found at ' . $this->project . '/resources/skill')
			->and(is_dir($this->target))->toBeFalse();
	});
});

describe('builder:init', function (): void {
	beforeEach(function (): void {
		$this->tester = siteCommandTester($this->app, BuilderInitCommand::class);
	});

	it('lists the bundled starters when given none', function (array $args): void {
		$exit = $this->tester->execute($args);

		expect($exit)->toBe(0)
			->and($this->tester->getDisplay())->toContain('Available starters:')
			->toContain('Minimal')->toContain('Blog')->toContain('Shop')
			->toContain('Usage: tcms builder:init [starter-name]');
	})->with(['no argument' => [[]], '--list' => [['starter' => 'blog', '--list' => true]]]);

	it('lists them as JSON', function (): void {
		$this->tester->execute(['--json' => true]);

		expect(array_column(json_decode($this->tester->getDisplay(), true), 'name'))->toContain('Minimal', 'Blog', 'Business', 'Portfolio', 'Shop');
	});

	it('scaffolds a starter: templates, assets in the docroot, pages, next steps', function (): void {
		$exit = $this->tester->execute(['starter' => 'minimal']);

		$display = $this->tester->getDisplay();
		expect($exit)->toBe(0)
			->and($display)->toContain('Scaffolding minimal starter...')
			->toContain('Next steps:')
			->toContain('tcms builder:frontend')
			->and(glob(cmsDataDir() . '/builder/pages/*.twig'))->not->toBeEmpty()
			->and(glob($this->project . '/public/assets/*'))->not->toBeEmpty()
			->and($this->app->getContainer()->get(ObjectFetcher::class)->fetchObject('builder-pages', 'home')->toArray()['route'])->toBe('/');
	});

	it('will not scaffold over existing pages without --force', function (): void {
		$this->tester->execute(['starter' => 'minimal']);

		expect($this->tester->execute(['starter' => 'minimal']))->toBe(1)
			->and($this->tester->getDisplay())->toContain('Templates already exist. Use --force to overwrite.')
			->and($this->tester->execute(['starter' => 'minimal', '--force' => true]))->toBe(0);
	});

	it('refuses a starter that does not exist', function (): void {
		expect($this->tester->execute(['starter' => 'nope', '--json' => true]))->toBe(1)
			->and(json_decode($this->tester->getDisplay(), true))->toMatchArray(['success' => false, 'message' => "Starter 'nope' not found"]);
	});

	it('refuses --frontend, copying nothing, when the project already has a package.json', function (): void {
		file_put_contents($this->project . '/package.json', '{}');

		expect($this->tester->execute(['starter' => 'minimal', '--frontend' => true]))->toBe(1)
			->and($this->tester->getDisplay())->toContain('already has a package.json')
			->and(glob(cmsDataDir() . '/builder/pages/*.twig'))->toBe([]);
	});
});

describe('builder:frontend', function (): void {
	beforeEach(function (): void {
		$this->tester = siteCommandTester($this->app, BuilderFrontendCommand::class);
	});

	it('lists what it would write with --dry-run, and writes nothing', function (): void {
		$exit = $this->tester->execute(['--dry-run' => true]);

		expect($exit)->toBe(0)
			->and($this->tester->getDisplay())->toContain('Dry run. Nothing was changed. Would write:')->toContain('package.json')
			->and(is_file($this->project . '/package.json'))->toBeFalse();
	});

	it('writes the pipeline with --no-build, without running npm', function (): void {
		$exit = $this->tester->execute(['--no-build' => true, '--json' => true]);

		expect($exit)->toBe(0)
			->and(json_decode($this->tester->getDisplay(), true)['success'])->toBeTrue()
			->and(is_file($this->project . '/package.json'))->toBeTrue()
			->and(is_dir($this->project . '/node_modules'))->toBeFalse();
	});

	it('refuses a project that already has a package.json', function (): void {
		file_put_contents($this->project . '/package.json', '{"name":"mine"}');

		expect($this->tester->execute([]))->toBe(1)
			->and($this->tester->getDisplay())->toContain('already has a package.json')
			->and(file_get_contents($this->project . '/package.json'))->toBe('{"name":"mine"}');
	});
});

describe('starter:export', function (): void {
	// A small site of its own, so the export reads a known project and data
	// folder: one page, one blog post, a site key and an SMTP password.
	beforeEach(function (): void {
		$this->key = str_repeat('k', 64);
		$files     = [
			'builder/pages/index.twig'        => '<h1>Home</h1>',
			'tcms-data/.system/site.key'      => $this->key,
			'tcms-data/.system/settings.json' => json_encode(['siteName' => 'Juniper', 'smtp' => ['host' => 'smtp.example.com', 'password' => 'smtp-password-123456']]),
			'tcms-data/blog/.meta.json'       => json_encode(['id' => 'blog', 'schema' => 'blog', 'count' => 1, 'totalObjects' => 1]),
			'tcms-data/blog/.index.json'      => json_encode(['objects' => [['id' => 'hello']]]),
			'tcms-data/blog/hello.json'       => json_encode(['id' => 'hello', 'title' => 'Hello']),
		];
		foreach ($files as $path => $content) {
			if (!is_dir(dirname($this->project . '/' . $path))) {
				mkdir(dirname($this->project . '/' . $path), 0o777, true);
			}
			file_put_contents($this->project . '/' . $path, $content);
		}
		$this->config->datadir = $this->project . '/tcms-data';
		// Resolved, as the exporter reports it: /var is a link to /private/var.
		$parent = tcmsTestTempDir('cli-starter');
		mkdir($parent);
		$this->dest   = realpath($parent) . '/juniper';
		$this->tester = siteCommandTester($this->app, StarterExportCommand::class);
	});

	afterEach(function (): void {
		recursiveDelete(dirname($this->dest));
	});

	it('exports the site with its content, named after the folder', function (): void {
		$exit = $this->tester->execute(['dir' => $this->dest, '--yes' => true]);

		expect($exit)->toBe(0)
			->and($this->tester->getDisplay())->toContain("Exported totalcms/starter-juniper to {$this->dest}")
			->toContain('Blanked settings: settings.json: smtp.password')
			->toContain('CREDITS.md lists 0 credited image(s).')
			->toContain('Largest files')
			->and(is_file($this->dest . '/tcms-data/blog/hello.json'))->toBeTrue()
			->and(is_file($this->dest . '/tcms-data/.system/site.key'))->toBeFalse()
			->and(json_decode((string)file_get_contents($this->dest . '/composer.json'), true)['name'])->toBe('totalcms/starter-juniper');
	});

	it('asks before taking the content, and leaves it out on no', function (): void {
		$this->tester->setInputs(['n']);

		$exit = $this->tester->execute(['dir' => $this->dest, '--name' => 'acme/juniper'], ['interactive' => true]);

		expect($exit)->toBe(0)
			->and($this->tester->getDisplay())->toContain('This site has 1 objects across 1 collections (blog). Include them in the starter?')
			->toContain('Left out the objects of: blog')
			->toContain('Exported acme/juniper')
			->and(is_file($this->dest . '/tcms-data/blog/hello.json'))->toBeFalse();
	});

	it('does not ask with --structure-only', function (): void {
		$this->tester->execute(['dir' => $this->dest, '--structure-only' => true], ['interactive' => true]);

		expect($this->tester->getDisplay())->not->toContain('Include them in the starter?')
			->toContain('Left out the objects of: blog');
	});

	it('reports the export as JSON', function (): void {
		$this->tester->execute(['dir' => $this->dest, '--json' => true, '--description' => 'A restaurant']);
		$data = json_decode($this->tester->getDisplay(), true);

		expect($data)->toBeArray()
			->and($data['destination'])->toBe($this->dest)
			->and(json_decode((string)file_get_contents($this->dest . '/composer.json'), true)['description'])->toBe('A restaurant');
	});

	it('fails, and says not to publish, when a secret reaches the output', function (): void {
		file_put_contents($this->project . '/builder/pages/index.twig', '<h1>' . $this->key . '</h1>');

		expect($this->tester->execute(['dir' => $this->dest, '--yes' => true]))->toBe(1)
			->and($this->tester->getDisplay())->toContain('A secret from this site is in the output. Do not publish it.');
	});

	it('refuses a folder that is not empty unless forced', function (): void {
		mkdir($this->dest, 0o777, true);
		file_put_contents($this->dest . '/old.txt', 'x');

		expect($this->tester->execute(['dir' => $this->dest, '--yes' => true]))->toBe(1)
			->and($this->tester->execute(['dir' => $this->dest, '--yes' => true, '--force' => true]))->toBe(0);
	});
});
