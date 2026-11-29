<?php

declare(strict_types=1);

use Odan\Session\PhpSession;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\CLI\Command\TwigCheckCommand;
use TotalCMS\Domain\Builder\Service\BuilderTemplatePaths;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Domain\Template\Service\TemplateSaver;
use TotalCMS\Domain\Twig\Compat\Data\TwigCompatIssue;
use TotalCMS\Domain\Twig\Compat\Data\TwigCompatKind;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatCollector;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatScanner;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatStore;
use TotalCMS\Domain\Twig\Service\DashboardRenderer;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Support\PathResolver;
use TotalCMS\TotalCMS;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;

/**
 * Twig 4 readiness: Total CMS 3.8 moves to Twig 4, so 3.7 finds what the
 * site's templates use that Twig 4 refuses — by compiling them afresh, and by
 * catching the notices renders raise — and shows it to admins.
 */
beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$this->tcms = $this->app->getContainer();
	@unlink(cmsDataDir() . '/' . TwigCompatStore::FILE);
	$this->builderDir = $this->tcms->get(BuilderTemplatePaths::class)->dataDir();
	recursiveDelete($this->builderDir . '/twig4-test');
});

afterEach(function (): void {
	@unlink(cmsDataDir() . '/' . TwigCompatStore::FILE);
	recursiveDelete($this->builderDir . '/twig4-test');
});

function twig4Store(): TwigCompatStore
{
	return test()->tcms->get(TwigCompatStore::class);
}

function twig4Scanner(): TwigCompatScanner
{
	return test()->tcms->get(TwigCompatScanner::class);
}

/** @return list<string> kind:line for each issue */
function twig4Summary(array $issues): array
{
	return array_map(static fn (TwigCompatIssue $i): string => $i->kind->value . ':' . $i->line, $issues);
}

function writeBuilderTemplate(string $relative, string $content): void
{
	$path = test()->builderDir . '/' . $relative;
	@mkdir(dirname($path), 0777, true);
	file_put_contents($path, $content);
}

describe('checking a template', function (): void {
	it('finds what Twig 4 refuses at compile time, with the line', function (): void {
		$issues = twig4Scanner()->check('probe.twig', "{{ 'a' ~ 1 + 2 }}\n{{ x|spaceless }}\n{% if true %}{% macro m() %}{% endmacro %}{% endif %}");

		expect(twig4Summary($issues))->toBe(['precedence:1', 'spaceless:2', 'tag_root:3'])
			->and($issues[0]->template)->toBe('probe.twig')
			->and($issues[0]->source)->toBe(TwigCompatIssue::SOURCE_SCAN);
	});

	it('finds nothing in a template Twig 4 accepts', function (): void {
		expect(twig4Scanner()->check('probe.twig', "{{ 'a' ~ (1 + 2) }}\n{%- for i in [1] -%}{{ i }}{%- endfor -%}"))->toBe([]);
	});

	it('reports a syntax error as one issue', function (): void {
		$issues = twig4Scanner()->check('probe.twig', "line one\n{% if %}");

		expect($issues)->toHaveCount(1)
			->and($issues[0]->kind)->toBe(TwigCompatKind::SyntaxError)
			->and($issues[0]->line)->toBe(2);
	});

	it('does not record what it checks', function (): void {
		twig4Scanner()->check('probe.twig', '{{ x|spaceless }}');

		expect(twig4Store()->issues())->toBe([]);
	});
});

describe('renders', function (): void {
	it('record a macro called with an extra argument, at the calling line', function (): void {
		$html = $this->tcms->get(TwigEngine::class)->renderString("{% macro m(a) %}{{ a }}{% endmacro %}\n\n{{ _self.m(1, 2) }}");

		$issues = twig4Store()->issues();
		expect(trim($html))->toBe('1')
			->and(twig4Summary($issues))->toBe(['macro_arguments:3'])
			->and($issues[0]->source)->toBe(TwigCompatIssue::SOURCE_RENDER)
			->and($issues[0]->isStringTemplate())->toBeTrue();
	});

	it('find the line of a macro called by the wrong case from the stack', function (): void {
		$this->tcms->get(TwigEngine::class)->renderString("{% macro myMac() %}ok{% endmacro %}\n{{ _self.mymac() }}");

		expect(twig4Summary(twig4Store()->issues()))->toBe(['macro_case:2']);
	});

	it('count a repeat instead of adding it again', function (): void {
		$engine = $this->tcms->get(TwigEngine::class);
		$twig   = "{% macro m(a) %}{% endmacro %}{{ _self.m(1, 2) }}";
		$engine->renderString($twig);
		$engine->renderString($twig);

		// Within the hour a repeat sighting is not even written.
		expect(twig4Store()->issues())->toHaveCount(1);
	});

	it('are not recorded inside a capture that asks not to', function (): void {
		[$html, $raised] = $this->tcms->get(TwigCompatCollector::class)->capture(
			fn (): string => $this->tcms->get(TwigEngine::class)->renderString('{% macro m(a) %}{% endmacro %}{{ _self.m(1, 2) }}'),
			record: false,
		);

		expect(twig4Summary($raised))->toBe(['macro_arguments:1'])
			->and(twig4Store()->issues())->toBe([]);
	});

	it('hand every other error on to the handler that was there before', function (): void {
		$seen = [];
		set_error_handler(function (int $errno, string $message) use (&$seen): bool {
			$seen[] = $message;

			return true;
		});

		try {
			$this->tcms->get(TwigCompatCollector::class)->capture(function (): void {
				trigger_error('not from twig', E_USER_DEPRECATED);
			});
		} finally {
			restore_error_handler();
		}

		expect($seen)->toBe(['not from twig'])
			->and(twig4Store()->issues())->toBe([]);
	});
});

describe('the scan', function (): void {
	it('checks the site\'s builder templates and skips history snapshots', function (): void {
		writeBuilderTemplate('twig4-test/old.twig', "ok\n{{ x|spaceless }}");
		writeBuilderTemplate('twig4-test/.history/old.twig', '{{ x|spaceless }}');
		writeBuilderTemplate('twig4-test/fine.twig', '{{ x }}');

		$result = twig4Scanner()->scan();
		$mine   = array_values(array_filter($result['issues'], static fn (TwigCompatIssue $i): bool => str_starts_with($i->template, 'twig4-test/')));

		expect(array_map(static fn (TwigCompatIssue $i): string => $i->template . ':' . $i->line, $mine))->toBe(['twig4-test/old.twig:2'])
			->and(twig4Scanner()->templateNames())->toContain('twig4-test/fine.twig')
			->and(twig4Scanner()->templateNames())->not->toContain('twig4-test/.history/old.twig')
			->and(twig4Store()->lastScan()['scanned'])->toBe($result['scanned']);
	});

	it('keeps what renders recorded, which a compile cannot find', function (): void {
		$this->tcms->get(TwigEngine::class)->renderString('{% macro m(a) %}{% endmacro %}{{ _self.m(1, 2) }}');
		twig4Scanner()->scan();

		expect(array_map(static fn (TwigCompatIssue $i): string => $i->kind->value, twig4Store()->issues()))->toContain('macro_arguments');
	});

	it('runs once per Total CMS version', function (): void {
		expect(twig4Scanner()->scanIfStale())->toBeTrue()
			->and(twig4Scanner()->scanIfStale())->toBeFalse();
	});

	it('gives the editor every issue of a template named without .twig, as builder URLs are', function (): void {
		writeBuilderTemplate('twig4-test/page.twig', "{% macro m(a) %}{% endmacro %}\n{{ x|spaceless }}\n{{ _self.m(1, 2) }}");
		twig4Scanner()->scan();
		$this->tcms->get(TwigEngine::class)->render('twig4-test/page.twig');

		$issues = twig4Scanner()->editorIssues('twig4-test/page');

		expect(twig4Summary($issues))->toBe(['spaceless:2', 'macro_arguments:3'])
			->and(array_unique(array_map(static fn (TwigCompatIssue $i): string => $i->template, $issues)))->toBe(['twig4-test/page.twig']);
	});

	it('forgets a template\'s issues once it is saved fixed', function (): void {
		writeBuilderTemplate('twig4-test/page.twig', '{{ x|spaceless }}');
		twig4Scanner()->scan();
		expect(twig4Store()->issuesFor('twig4-test/page.twig'))->toHaveCount(1);

		$this->tcms->get(TemplateSaver::class)->saveTemplate('page', '{{ x }}', 'twig4-test');

		expect(twig4Store()->issuesFor('twig4-test/page.twig'))->toBe([]);
	});
});

describe('the admin', function (): void {
	beforeEach(function (): void {
		$session = $this->tcms->get(PhpSession::class);
		if (!$session->isStarted()) {
			$session->start();
		}
		$session->set(SessionKeys::AUTH_USER, 'admin');
		$session->set(SessionKeys::AUTH_COLLECTION, 'auth');
		$this->csrf = $this->tcms->get(CSRFTokenManager::class)->getToken();
	});

	it('alerts on the dashboard when a template needs a fix', function (): void {
		writeBuilderTemplate('twig4-test/page.twig', '{{ x|spaceless }}');
		twig4Scanner()->scan();

		$messages = array_column($this->tcms->get(DashboardRenderer::class)->dashboardAlerts(), 'message');
		expect(implode("\n", $messages))->toContain('1 template uses Twig features that stop working in Total CMS 3.8.');
	});

	it('lists each issue in the Twig Debugger report', function (): void {
		writeBuilderTemplate('twig4-test/page.twig', "\n{{ x|spaceless }}");

		$body = (string)post('/admin/utils/twig-debugger/scan', ['csrf_token' => $this->csrf])->assertOk()->getBody();

		expect($body)->toContain('Twig 4 readiness')
			->toContain('twig4-test/page.twig')
			->toContain('The spaceless filter is gone')
			->toContain('Line 2');
	});

	it('warns in the playground as the snippet renders', function (): void {
		$body = (string)post('/admin/playground', ['twig' => '{{ "a" ~ 1 + 2 }}', 'csrf_token' => $this->csrf], ['HX-Request' => 'true'])->assertOk()->getBody();

		expect($body)->toContain('Twig 4 will refuse this template (1)')
			->toContain('Operator order changes')
			->and(twig4Store()->issues())->toBe([]);
	});

	it('sends the builder editor its warning with the preview', function (): void {
		writeBuilderTemplate('twig4-test/page.twig', 'saved');

		$response = post('/admin/builder/preview', [
			'path'       => 'twig4-test/page.twig',
			'content'    => "{% macro m(a) %}{% endmacro %}\n{{ _self.m(1, 2) }}",
			'csrf_token' => $this->csrf,
		])->assertOk();
		$warning = base64_decode($response->getHeaderLine('X-Twig4-Warning'), true);

		expect($warning)->toContain('Too many macro arguments')
			->toContain('Line 2')
			->and(twig4Store()->issues())->toBe([]);
	});
});

it('fails twig:check while a template needs a fix', function (): void {
	writeBuilderTemplate('twig4-test/page.twig', '{{ x|spaceless }}');
	$totalcms = $this->createStub(TotalCMS::class);
	$totalcms->method('container')->willReturn($this->tcms);
	$app = new Application();
	$app->addCommand(new TwigCheckCommand($totalcms));
	$tester = new CommandTester($app->find('twig:check'));

	$exit = $tester->execute(['--json' => true]);
	$json = json_decode($tester->getDisplay(), true);

	expect($exit)->toBe(1)
		->and($json['passed'])->toBeFalse()
		->and(array_column($json['issues'], 'template'))->toContain('twig4-test/page.twig');
});

/**
 * The templates Total CMS ships must already be ready for Twig 4: the scan
 * leaves them out of every site's report because this keeps them clean.
 */
it('ships no template that Twig 4 refuses', function (): void {
	$scanner = twig4Scanner();
	$found   = [];
	foreach ([PathResolver::packageRoot() . '/resources/templates', PathResolver::packageRoot() . '/resources/builder'] as $root) {
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if (!$file instanceof SplFileInfo || !str_ends_with($file->getFilename(), '.twig')) {
				continue;
			}
			$name = 'bundled/' . substr($file->getPathname(), strlen($root) + 1);
			foreach ($scanner->check($name, (string)file_get_contents($file->getPathname())) as $issue) {
				$found[] = "{$name}:{$issue->line} {$issue->message}";
			}
		}
	}

	expect($found)->toBe([]);
});
