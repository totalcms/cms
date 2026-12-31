<?php

declare(strict_types=1);

use Monolog\Level;
use Psr\Log\LoggerInterface;
use Tests\Fakes\RecordingLogger;
use TotalCMS\Domain\Mailer\Data\InkyBuild;
use TotalCMS\Domain\Mailer\Service\Inky2;
use TotalCMS\Domain\Mailer\Service\InkyRenderer;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

/*
 * The Inky step of the mailer. A site that installs foundation/inky gets
 * Inky 2, when it can run in this PHP: it calls a native library through
 * FFI, which many hosts do not allow. Core has no Inky of its own: where
 * Inky 2 does not run an email is HTML, sent as it is written. A mail is
 * never lost to it.
 *
 * Inky 2 here is a stand-in: core does not require the package, and the
 * real one needs its native library.
 */

/** A stand-in for the foundation/inky package. */
function inkyRendererEngine(bool $installed = true, ?string $why = null, ?\Throwable $versionFails = null, ?\Throwable $transformFails = null): Inky2
{
	return new class($installed, $why, $versionFails, $transformFails) extends Inky2 {
		/** @var list<string> */
		public array $calls = [];

		/** What build() answers, or what it throws. */
		public string|\Throwable $built = '<!-- built -->';

		/** @var array<string,string> the variables the last build was given */
		public array $variables = [];

		/** Whether the last build was asked for a part of a mail. */
		public ?bool $fragment = null;

		public function __construct(private bool $isInstalled, private ?string $why, private ?\Throwable $versionFails, public ?\Throwable $transformFails)
		{
		}

		/** @var list<string> every page build() was given */
		public array $pages = [];

		/** @var list<string> what Inky warns of in a build that works */
		public array $warns = [];

		/** A build fails only for a page that has this in it: where the mistake is. */
		public ?string $failsOn = null;

		public function build(string $html, array $variables = [], bool $fragment = false): InkyBuild
		{
			$this->calls[]   = 'build';
			$this->pages[]   = $html;
			$this->variables = $variables;
			$this->fragment  = $fragment;
			if ($this->built instanceof \Throwable && ($this->failsOn === null || str_contains($html, $this->failsOn))) {
				throw $this->built;
			}

			return new InkyBuild(($this->built instanceof \Throwable ? '<!-- built -->' : $this->built) . $html, $this->warns);
		}

		public function installed(): bool
		{
			return $this->isInstalled;
		}

		public function whyUnavailable(): ?string
		{
			$this->calls[] = 'why';

			return $this->why;
		}

		public function version(): string
		{
			$this->calls[] = 'version';
			if ($this->versionFails !== null) {
				throw $this->versionFails;
			}

			return '2.0.0-test';
		}

		public function transform(string $html): string
		{
			$this->calls[] = 'transform';
			if ($this->transformFails !== null) {
				throw $this->transformFails;
			}

			return '<!-- inky2 -->' . str_replace(['<container>', '</container>'], ['<table role="presentation" class="container"><tbody><tr><td>', '</td></tr></tbody></table>'], $html);
		}
	};
}

beforeEach(function (): void {
	$this->log     = new RecordingLogger();
	$log           = $this->log;
	$this->factory = new class($log) extends LoggerFactory {
		public function __construct(private LoggerInterface $log)
		{
		}

		public function channelLogger(LogChannel $channel, ?Level $level = null): LoggerInterface
		{
			return $this->log;
		}
	};
	$this->renderer = fn (Inky2 $inky2): InkyRenderer => new InkyRenderer($inky2, $this->factory);
	$this->warnings = fn (): array => array_values(array_filter($this->log->records, fn (array $r): bool => $r['level'] === 'warning'));
});

const INKY_LAYOUT = '<container><row><columns>Caf&eacute; &amp; bar</columns></row></container>';

describe('whether Inky 2 lays out email', function (): void {
	it('does not on a site that has not installed it: HTML is sent as written', function (): void {
		$inky2    = inkyRendererEngine(installed: false);
		$renderer = ($this->renderer)($inky2);

		expect($renderer->runs())->toBeFalse()
			->and($renderer->render('<p>Hello <strong>Jane</strong>, 5 &lt; 6 &amp; so on</p>'))->toBe('<p>Hello <strong>Jane</strong>, 5 &lt; 6 &amp; so on</p>')
			->and($renderer->state())->toBe(['runs' => false, 'installed' => false, 'version' => '', 'reason' => null])
			// The package is never touched, and plain HTML is worth no warning.
			->and($inky2->calls)->toBe([])
			->and(($this->warnings)())->toBe([]);
	});

	it('does when the package is installed and answers a real call', function (): void {
		$inky2    = inkyRendererEngine();
		$renderer = ($this->renderer)($inky2);

		expect($renderer->runs())->toBeTrue()
			->and($renderer->render(INKY_LAYOUT))->toStartWith('<!-- inky2 -->')->toContain('class="container"')
			->and($renderer->state())->toBe(['runs' => true, 'installed' => true, 'version' => '2.0.0-test', 'reason' => null])
			->and(($this->warnings)())->toBe([]);
	});

	it('asks the package once, however many emails are rendered', function (): void {
		$inky2    = inkyRendererEngine();
		$renderer = ($this->renderer)($inky2);
		$renderer->render(INKY_LAYOUT);
		$renderer->render(INKY_LAYOUT);
		$renderer->runs();

		expect($inky2->calls)->toBe(['why', 'version', 'transform', 'transform']);
	});

	it('renders nothing for an empty body', function (): void {
		$inky2 = inkyRendererEngine();

		expect(($this->renderer)($inky2)->render(''))->toBe('')
			->and($inky2->calls)->toBe([]);
	});
});

/*
 * Core shipped an Inky of its own (Pinky) from 3.2 to 3.6, so a template
 * from then may hold Inky tags on a site that never installed Inky 2. They
 * go out as written, and the email log says so.
 */
describe('Inky tags where Inky 2 does not run', function (): void {
	it('are sent as written, which the log says once', function (): void {
		$renderer = ($this->renderer)(inkyRendererEngine(installed: false));

		expect($renderer->render(INKY_LAYOUT))->toBe(INKY_LAYOUT)
			->and($renderer->render(INKY_LAYOUT))->toBe(INKY_LAYOUT)
			->and(($this->warnings)())->toHaveCount(1)
			->and(($this->warnings)()[0]['message'])->toContain('Inky tags', 'sent as written')
			->and(($this->warnings)()[0]['context']['reason'])->toBe('foundation/inky is not installed.');
	});

	it('are told from HTML', function (string $html, bool $inky): void {
		expect(InkyRenderer::hasInkyTags($html))->toBe($inky);
	})->with([
		'a row'                        => ['<row><columns>x</columns></row>', true],
		'a container, upper case'      => ['<CONTAINER>x</CONTAINER>', true],
		'a callout with a class'       => ['<callout class="success">x</callout>', true],
		'a spacer'                     => ['<spacer size="16"></spacer>', true],
		'an Inky 2 tag'                => ['<divider></divider>', true],
		'a self-closed tag'            => ['<spacer/>', true],
		'Inky\'s button, with a link' => ['<button class="large" href="https://example.com">Go</button>', true],
		'an HTML button'               => ['<button type="submit">Go</button>', false],
		'HTML that Inky also reads'    => ['<center><blockquote>x</blockquote></center>', false],
		'a table'                      => ['<table class="row"><tr><td class="columns">x</td></tr></table>', false],
		'a longer tag name'            => ['<rowspan>x</rowspan><cardinal>y</cardinal>', false],
		'the word in text'             => ['<p>The third row of the container</p>', false],
		'plain HTML'                   => ['<h1>Hi</h1><p><a class="button" href="#">Go</a></p>', false],
	]);
});

describe('when Inky 2 is installed and cannot run', function (): void {
	it('sends HTML as written when the package says why it cannot', function (): void {
		$inky2    = inkyRendererEngine(why: 'FFI is not enabled for web requests.');
		$renderer = ($this->renderer)($inky2);

		expect($renderer->render('<p>Hi</p>'))->toBe('<p>Hi</p>')
			->and($renderer->runs())->toBeFalse()
			->and($renderer->state())->toBe(['runs' => false, 'installed' => true, 'version' => '', 'reason' => 'FFI is not enabled for web requests.'])
			// It never made the call that would have failed.
			->and($inky2->calls)->toBe(['why']);
	});

	// The released package says it can run when its native library is missing:
	// only a real call finds out.
	it('sends HTML as written when the first real call throws, and remembers it', function (): void {
		$inky2    = inkyRendererEngine(versionFails: new \RuntimeException('Could not find libinky shared library'));
		$renderer = ($this->renderer)($inky2);
		$first    = $renderer->render('<p>first</p>');
		$renderer->render('<p>second</p>');
		$renderer->render('<p>third</p>');

		expect($first)->toBe('<p>first</p>')
			->and($renderer->state()['reason'])->toBe('Could not find libinky shared library')
			// One failed load for the whole process, and one line in the log about it.
			->and($inky2->calls)->toBe(['why', 'version'])
			->and(($this->warnings)())->toHaveCount(1)
			->and(($this->warnings)()[0]['context']['reason'])->toBe('Could not find libinky shared library');
	});

	it('says so again for an email that has Inky tags', function (): void {
		$renderer = ($this->renderer)(inkyRendererEngine(why: 'FFI is off.'));
		$renderer->render(INKY_LAYOUT);

		expect(array_column(($this->warnings)(), 'message'))->toHaveCount(2)
			->and(($this->warnings)()[1]['context']['reason'])->toBe('FFI is off.');
	});

	it('survives an error that is not an exception', function (): void {
		$renderer = ($this->renderer)(inkyRendererEngine(versionFails: new \Error('FFI API is restricted')));

		expect($renderer->render('<p>Hi</p>'))->toBe('<p>Hi</p>')
			->and($renderer->runs())->toBeFalse();
	});
});

describe('when Inky 2 fails on one email', function (): void {
	it('sends that email as written and goes on using Inky 2', function (): void {
		$inky2    = inkyRendererEngine(transformFails: new \RuntimeException('inky native call failed (null result)'));
		$renderer = ($this->renderer)($inky2);
		$failed   = $renderer->render(INKY_LAYOUT);
		$again    = $renderer->render(INKY_LAYOUT);

		$inky2->transformFails = null;
		$after                 = $renderer->render(INKY_LAYOUT);

		expect($failed)->toBe(INKY_LAYOUT)
			->and($again)->toBe(INKY_LAYOUT)
			->and($after)->toStartWith('<!-- inky2 -->')
			->and($renderer->runs())->toBeTrue()
			// Two emails failed: the log says so once.
			->and(($this->warnings)())->toHaveCount(1)
			->and(($this->warnings)()[0]['context']['reason'])->toBe('inky native call failed (null result)');
	});
});

/*
 * Inky 2 can do the whole Inky step for a mail: its tags made into tables,
 * the components given their look, and every style written onto the tags.
 * The layout service hands it the whole page, or a part of a mail when
 * there is no layout around it.
 */
describe('a mail Inky 2 builds', function (): void {
	it('is built with the variables it is given', function (): void {
		$inky2 = inkyRendererEngine();
		$html  = ($this->renderer)($inky2)->build('<html><body><callout>Note</callout></body></html>', ['primary-color' => '#123456']);

		expect($html)->toBe('<!-- built --><html><body><callout>Note</callout></body></html>')
			->and($inky2->variables)->toBe(['primary-color' => '#123456'])
			->and($inky2->fragment)->toBeFalse()
			->and($inky2->calls)->not->toContain('transform')
			->and(($this->warnings)())->toBe([]);
	});

	it('is built as a part of a mail when it has no page around it', function (): void {
		$inky2 = inkyRendererEngine();
		($this->renderer)($inky2)->build('<callout>Note</callout>', [], true);

		expect($inky2->fragment)->toBeTrue();
	});

	// The caller then takes render(), and writes the styles onto the tags itself.
	it('is not built where Inky 2 does not run', function (): void {
		$missing = inkyRendererEngine(installed: false);

		expect(($this->renderer)($missing)->build(INKY_LAYOUT))->toBeNull()
			->and(($this->renderer)(inkyRendererEngine(why: 'FFI is off.'))->build(INKY_LAYOUT))->toBeNull()
			->and($missing->calls)->toBe([]);
	});

	it('is not built when Inky 2 cannot, which is said once', function (\Throwable $fails): void {
		$inky2        = inkyRendererEngine();
		$inky2->built = $fails;
		$renderer     = ($this->renderer)($inky2);

		expect($renderer->build(INKY_LAYOUT))->toBeNull()
			->and($renderer->build(INKY_LAYOUT))->toBeNull()
			->and(($this->warnings)())->toHaveCount(1)
			->and(($this->warnings)()[0]['message'])->toContain('without Inky\'s styles')
			->and(($this->warnings)()[0]['context']['reason'])->toBe($fails->getMessage())
			->and($renderer->render(INKY_LAYOUT))->toStartWith('<!-- inky2 -->');
	})->with([
		'a variable Inky does not have' => [new \RuntimeException("SCSS compilation failed: The stylesheet has no variable 'nope'.")],
		'an error that is no exception' => [new \Error('FFI went away')],
	]);

	it('is nothing for an empty body', function (): void {
		$inky2 = inkyRendererEngine();

		expect(($this->renderer)($inky2)->build(''))->toBeNull()
			->and($inky2->calls)->not->toContain('build');
	});
});

/*
 * The theme of a mail is Sass: a `<style type="text/scss">` block sets
 * Inky's variables. Only Inky's build reads one, and Inky refuses the whole
 * mail for one mistake in it.
 */
describe('the Sass blocks of a mail', function (): void {
	it('are told from the style blocks a mail client reads', function (string $html, string $without): void {
		expect(InkyRenderer::withoutSass($html))->toBe($without);
	})->with([
		'a Sass block'            => ['<head><style type="text/scss">$primary-color: #123456;</style><style>p{margin:0}</style></head>', '<head><style>p{margin:0}</style></head>'],
		'on a line of its own'    => ["<head>\n<style type=\"text/scss\">\n\$a: 1;\n</style>\n<style>p{margin:0}</style>", "<head>\n<style>p{margin:0}</style>"],
		'single quotes, any case' => ["<STYLE media=\"all\" TYPE='text/scss'>\$a: 1;</STYLE><p>Hi</p>", '<p>Hi</p>'],
		'no quotes'               => ['<style type=text/scss>$a: 1;</style><p>Hi</p>', '<p>Hi</p>'],
		'two of them'             => ['<style type="text/scss">$a: 1;</style><p>Hi</p><style type="text/scss">$b: 2;</style>', '<p>Hi</p>'],
		'plain CSS'               => ['<style type="text/css">p{margin:0}</style>', '<style type="text/css">p{margin:0}</style>'],
		'the words in a body'     => ['<p>Write type="text/scss" on the tag.</p>', '<p>Write type="text/scss" on the tag.</p>'],
		'no style at all'         => ['<p>Hi</p>', '<p>Hi</p>'],
	]);

	it('are taken out of a mail that is only made into tables', function (): void {
		$html = '<style type="text/scss">$primary-color: #123456;</style><container>Hi</container>';

		expect(($this->renderer)(inkyRendererEngine())->render($html))->toStartWith('<!-- inky2 -->')->toContain('class="container"')->not->toContain('scss')
			->and(($this->renderer)(inkyRendererEngine(installed: false))->render($html))->toBe('<container>Hi</container>')
			->and(($this->renderer)(inkyRendererEngine(installed: false))->render('<style type="text/scss">$a: 1;</style>'))->toBe('');
	});

	it('are left to Inky in a build that works', function (): void {
		$inky2    = inkyRendererEngine();
		$renderer = ($this->renderer)($inky2);
		$html     = '<style type="text/scss">$primary-color: #123456;</style><callout>Note</callout>';

		expect($renderer->build($html))->toBe('<!-- built -->' . $html)
			->and($inky2->pages)->toBe([$html])
			->and($renderer->takeNotes())->toBe([]);
	});

	it('are left out of a second build when Inky refuses the first', function (): void {
		$inky2          = inkyRendererEngine();
		$inky2->built   = new \RuntimeException("SCSS compilation failed: Error: Expected expression.\n1 │ \$primary-color: ;");
		$inky2->failsOn = 'text/scss';
		$renderer       = ($this->renderer)($inky2);
		$html           = '<style type="text/scss">$primary-color: ;</style><callout>Note</callout>';

		expect($renderer->build($html, ['primary-color' => '#123456']))->toBe('<!-- built --><callout>Note</callout>')
			->and($inky2->pages)->toBe([$html, '<callout>Note</callout>'])
			->and($inky2->variables)->toBe(['primary-color' => '#123456'])
			->and(($this->warnings)())->toHaveCount(1)
			->and(($this->warnings)()[0]['message'])->toContain('built without them')
			->and(($this->warnings)()[0]['context']['reason'])->toContain('Expected expression', '1 │ $primary-color: ;');
	});

	// The mistake was not in the Sass: the caller takes render().
	it('do not save a mail Inky refuses without them too', function (): void {
		$inky2        = inkyRendererEngine();
		$inky2->built = new \RuntimeException('inky native call failed');
		$renderer     = ($this->renderer)($inky2);

		expect($renderer->build('<style type="text/scss">$a: 1;</style><callout>Note</callout>'))->toBeNull()
			->and($inky2->pages)->toHaveCount(2)
			->and(array_column(($this->warnings)(), 'message'))->toBe([
				'Inky 2 could not build an email with its Sass blocks, so it is built without them',
				'Inky 2 could not build an email, so it is sent without Inky\'s styles',
			]);
	});

	it('are not looked for twice in a mail that has none', function (): void {
		$inky2        = inkyRendererEngine();
		$inky2->built = new \RuntimeException('no');

		expect(($this->renderer)($inky2)->build('<callout>Note</callout>'))->toBeNull()
			->and($inky2->pages)->toHaveCount(1);
	});
});

/*
 * The default email theme is Sass the caller hands to a build: core's own
 * file. Its values are Sass defaults and its rules follow what the mail's
 * own blocks set, so it is written after them. It is what a mail keeps
 * when its own Sass is refused.
 */
describe('the default theme of a build', function (): void {
	it('is the last Sass block: at the end of the body, or of a mail that has none', function (): void {
		$inky2    = inkyRendererEngine();
		$renderer = ($this->renderer)($inky2);
		$block    = "<style type=\"text/scss\">\n\$button-radius: 8px !default;\n</style>\n";
		$renderer->build('<html><head><style type="text/scss">$a: 1;</style></head><body><p>Hi</p></body></html>', [], false, '$button-radius: 8px !default;');
		$renderer->build('<p>Part</p>', [], true, "\n\$button-radius: 8px !default;\n");
		$renderer->build('<p>Plain</p>');

		expect($inky2->pages)->toBe([
			'<html><head><style type="text/scss">$a: 1;</style></head><body><p>Hi</p>' . $block . '</body></html>',
			"<p>Part</p>\n" . $block,
			'<p>Plain</p>',
		]);
	});

	it('is Sass alone: a style tag in it would end the block', function (): void {
		expect(InkyRenderer::sassBlock('<style type="text/scss">$a: 1;</style>'))->toBe("<style type=\"text/scss\">\n\$a: 1;\n</style>\n")
			->and(InkyRenderer::sassBlock("\$a: 1;</STYLE >\n<p>text</p>"))->toBe("<style type=\"text/scss\">\n\$a: 1;\n<p>text</p>\n</style>\n")
			->and(InkyRenderer::sassBlock(" \n "))->toBe('')
			->and(InkyRenderer::sassBlock('<style></style>'))->toBe('');
	});

	it('is kept when Inky refuses the mail\'s own Sass', function (): void {
		$inky2          = inkyRendererEngine();
		$inky2->built   = new \RuntimeException('SCSS compilation failed: Error: Expected expression.');
		$inky2->failsOn = '$primary-color: ;';
		$renderer       = ($this->renderer)($inky2);
		$block          = "<style type=\"text/scss\">\n\$button-radius: 8px !default;\n</style>\n";

		expect($renderer->build('<style type="text/scss">$primary-color: ;</style><callout>Note</callout>', [], true, '$button-radius: 8px !default;'))
			->toBe("<!-- built --><callout>Note</callout>\n" . $block)
			->and($inky2->pages)->toHaveCount(2)
			->and($renderer->takeNotes())->toBe(["Inky 2 could not build an email with its Sass blocks, so it is built without them:\nSCSS compilation failed: Error: Expected expression."]);
	});

	it('is left out when Inky refuses it too, and then the mail is not saved by leaving more out', function (): void {
		$inky2          = inkyRendererEngine();
		$inky2->built   = new \RuntimeException('SCSS compilation failed.');
		$inky2->failsOn = 'text/scss';
		$renderer       = ($this->renderer)($inky2);

		expect($renderer->build('<style type="text/scss">$a: 1;</style><callout>Note</callout>', [], true, '$b: ;'))->toBe('<!-- built --><callout>Note</callout>')
			->and($inky2->pages)->toHaveCount(3)
			->and(array_column(($this->warnings)(), 'message'))->toBe([
				'Inky 2 could not build an email with its Sass blocks, so it is built without them',
				'Inky 2 could not build an email with the default email theme, so it is built without a theme',
			]);

		$inky2->failsOn = null;
		$inky2->pages   = [];

		expect($renderer->build('<callout>Note</callout>', [], true, '$b: 1;'))->toBeNull()
			->and($inky2->pages)->toHaveCount(2);
	});
});

/*
 * A send logs what Inky had to say. A preview shows it to the author, so
 * the renderer keeps it until it is asked.
 */
describe('what Inky had to say about a build', function (): void {
	it('is why it failed, once for the same reason, until it is taken', function (): void {
		$inky2          = inkyRendererEngine();
		$inky2->built   = new \RuntimeException('SCSS compilation failed: line 3');
		$inky2->failsOn = 'text/scss';
		$renderer       = ($this->renderer)($inky2);
		$renderer->build('<style type="text/scss">$a: ;</style><p>One</p>');
		$renderer->build('<style type="text/scss">$a: ;</style><p>Two</p>');

		expect($renderer->takeNotes())->toBe(["Inky 2 could not build an email with its Sass blocks, so it is built without them:\nSCSS compilation failed: line 3"])
			->and($renderer->takeNotes())->toBe([])
			->and(($this->warnings)())->toHaveCount(1);
	});

	it('is what it warned of in a build that worked, which the log says once', function (): void {
		$inky2        = inkyRendererEngine();
		$inky2->warns = ["The stylesheet has no variable 'primry-color'."];
		$renderer     = ($this->renderer)($inky2);

		expect($renderer->build('<p>One</p>'))->toBe('<!-- built --><p>One</p>')
			->and($renderer->build('<p>Two</p>'))->toBe('<!-- built --><p>Two</p>')
			->and($renderer->takeNotes())->toBe(["The stylesheet has no variable 'primry-color'."])
			->and(($this->warnings)())->toHaveCount(1)
			->and(($this->warnings)()[0]['message'])->toBe('Inky 2 built an email with a warning')
			->and(($this->warnings)()[0]['context']['reason'])->toBe("The stylesheet has no variable 'primry-color'.");
	});

	// A process that sends mail never takes them.
	it('is kept for a preview, and not without end', function (): void {
		$inky2    = inkyRendererEngine();
		$renderer = ($this->renderer)($inky2);
		foreach (range(1, 30) as $n) {
			$inky2->warns = ["warning {$n}"];
			$renderer->build('<p>Hi</p>');
		}

		expect($renderer->takeNotes())->toHaveCount(20);
	});
});

describe('the real package', function (): void {
	it('is not installed in core, and says so without an error', function (): void {
		$inky2 = new Inky2();

		expect($inky2->installed())->toBe(class_exists('Inky\\Inky'));
	});

	it('calls the package by name when it is there', function (): void {
		// A class of the same shape, under another name: core has no Inky\Inky.
		$inky2 = new Inky2(InkyRendererFakeLibrary::class, InkyRendererFakeDriver::class);

		expect($inky2->installed())->toBeTrue()
			->and($inky2->version())->toBe('9.9.9')
			->and($inky2->transform('<p>x</p>'))->toBe('[<p>x</p>]')
			->and($inky2->whyUnavailable())->toBe('no FFI here');
	});

	// The package's full build: all of Inky's styles (the page, the text,
	// the grid and the components), every style written onto the tags, and
	// what is left cut down to the rules the mail uses.
	it('asks the package to build a mail with all of Inky\'s styles', function (): void {
		$inky2 = new Inky2(InkyRendererFakeLibrary::class, InkyRendererFakeDriver::class);

		expect($inky2->build('<callout>x</callout>', ['primary-color' => '#123456'])->html)->toBe('{<callout>x</callout>}')
			->and(InkyRendererFakeLibrary::$built)->toBe([null, ['framework_css' => true, 'inline_css' => true, 'trim_css' => true, 'variables' => ['primary-color' => '#123456']]]);
	});

	// No layout was chosen for it, so its text is sent as it is written:
	// the styles of the grid and the components only.
	it('asks for a part of a mail, with the component styles, when there is no page around it', function (): void {
		$inky2 = new Inky2(InkyRendererFakeLibrary::class, InkyRendererFakeDriver::class);
		$inky2->build('<p>x</p>', [], true);

		expect(InkyRendererFakeLibrary::$built[1])->toBe(['framework_css' => 'components', 'inline_css' => true, 'trim_css' => true, 'fragment' => true]);
	});

	it('hands back what the package warned of', function (): void {
		$inky2 = new Inky2(InkyRendererFakeLibrary::class, InkyRendererFakeDriver::class);

		InkyRendererFakeLibrary::$warnings = ["The stylesheet has no variable 'primry-color'.", '', 7];
		$warned                            = $inky2->build('<p>x</p>')->warnings;
		InkyRendererFakeLibrary::$warnings = null;

		expect($warned)->toBe(["The stylesheet has no variable 'primry-color'."])
			->and($inky2->build('<p>x</p>')->warnings)->toBe([]);
	});

	it('does not take an empty answer for a mail', function (): void {
		$inky2 = new Inky2(InkyRendererFakeLibrary::class, InkyRendererFakeDriver::class);

		expect(fn () => $inky2->build(''))->toThrow(\RuntimeException::class, 'returned no HTML');
	});

	it('says so when the package cannot build', function (): void {
		$inky2 = new Inky2(InkyRendererOldDriver::class, InkyRendererFakeDriver::class);

		expect(fn () => $inky2->build('<p>x</p>'))->toThrow(\RuntimeException::class, 'build() is not available');
	});

	it('reads the older driver, which only says yes or no', function (): void {
		$inky2 = new Inky2(InkyRendererFakeLibrary::class, InkyRendererOldDriver::class);

		InkyRendererOldDriver::$available = false;
		expect($inky2->whyUnavailable())->toContain('FFI');

		InkyRendererOldDriver::$available = true;
		expect($inky2->whyUnavailable())->toBeNull();
	});
});

final class InkyRendererFakeLibrary
{
	/** @var array{?string, array<string,mixed>}|array{} the base path and the options of the last build */
	public static array $built = [];

	/** @var list<mixed>|null what the next build warns of; null for a result without the field, as an older package gives */
	public static ?array $warnings = null;

	/** @param array<string,mixed> $options */
	public static function build(string $html, ?string $basePath = null, array $options = []): object
	{
		self::$built = [$basePath, $options];
		$result      = new class($html === '' ? '' : "{{$html}}") extends \stdClass {
			/** @var list<array{tag: string, count: int}> */
			public array $components = [['tag' => 'callout', 'count' => 1], ['tag' => 'button', 'count' => 3]];

			public function __construct(public string $html)
			{
			}
		};
		if (self::$warnings !== null) {
			$result->warnings = self::$warnings;
		}

		return $result;
	}

	public static function transform(string $html): string
	{
		return "[{$html}]";
	}

	public static function version(): string
	{
		return '9.9.9';
	}
}

final class InkyRendererFakeDriver
{
	public static function whyUnavailable(): ?string
	{
		return 'no FFI here';
	}
}

final class InkyRendererOldDriver
{
	public static bool $available = true;

	public static function isAvailable(): bool
	{
		return self::$available;
	}
}
