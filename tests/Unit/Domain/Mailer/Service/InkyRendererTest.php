<?php

declare(strict_types=1);

use Monolog\Level;
use Psr\Log\LoggerInterface;
use Tests\Fakes\RecordingLogger;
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

		public function build(string $html, array $variables = [], bool $fragment = false): string
		{
			$this->calls[]   = 'build';
			$this->variables = $variables;
			$this->fragment  = $fragment;

			return $this->built instanceof \Throwable ? throw $this->built : $this->built . $html;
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

	// The package's full build: the styles of the grid and the components
	// only, every style written onto the tags, and what is left cut down to
	// the rules the mail uses.
	it('asks the package to build a mail with the component styles', function (): void {
		$inky2 = new Inky2(InkyRendererFakeLibrary::class, InkyRendererFakeDriver::class);

		expect($inky2->build('<callout>x</callout>', ['primary-color' => '#123456']))->toBe('{<callout>x</callout>}')
			->and(InkyRendererFakeLibrary::$built)->toBe([null, ['framework_css' => 'components', 'inline_css' => true, 'trim_css' => true, 'variables' => ['primary-color' => '#123456']]]);
	});

	it('asks for a part of a mail when there is no page around it', function (): void {
		$inky2 = new Inky2(InkyRendererFakeLibrary::class, InkyRendererFakeDriver::class);
		$inky2->build('<p>x</p>', [], true);

		expect(InkyRendererFakeLibrary::$built[1])->toBe(['framework_css' => 'components', 'inline_css' => true, 'trim_css' => true, 'fragment' => true]);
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

	/** @param array<string,mixed> $options */
	public static function build(string $html, ?string $basePath = null, array $options = []): object
	{
		self::$built = [$basePath, $options];

		return new class($html === '' ? '' : "{{$html}}") {
			/** @var list<array{tag: string, count: int}> */
			public array $components = [['tag' => 'callout', 'count' => 1], ['tag' => 'button', 'count' => 3]];

			public function __construct(public string $html)
			{
			}
		};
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
