<?php

declare(strict_types=1);

use Monolog\Level;
use Psr\Log\LoggerInterface;
use Tests\Fakes\RecordingLogger;
use TotalCMS\Domain\Mailer\Service\Inky2;
use TotalCMS\Domain\Mailer\Service\InkyRenderer;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

/*
 * The Inky step of the mailer. Core ships Pinky (Inky 1 in PHP). A site
 * that installs foundation/inky gets Inky 2, when it can run in this PHP:
 * it calls a native library through FFI, which many hosts do not allow. A
 * mail is never lost to the choice: whatever Inky 2 cannot do, Pinky does.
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

		public function __construct(private bool $isInstalled, private ?string $why, private ?\Throwable $versionFails, public ?\Throwable $transformFails)
		{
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
	$this->renderer = function (Inky2 $inky2, ?string $setting = null): InkyRenderer {
		$config         = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->mailer = $setting === null ? [] : ['inkyEngine' => $setting];

		return new InkyRenderer($config, $inky2, $this->factory);
	};
	$this->warnings = fn (): array => array_values(array_filter($this->log->records, fn (array $r): bool => $r['level'] === 'warning'));
});

const INKY_LAYOUT = '<container><row><columns>Caf&eacute; &amp; bar</columns></row></container>';

describe('which engine renders', function (): void {
	it('is Pinky on a site that has not installed Inky 2', function (): void {
		$inky2    = inkyRendererEngine(installed: false);
		$renderer = ($this->renderer)($inky2);

		expect($renderer->engine())->toBe('pinky')
			->and($renderer->render(INKY_LAYOUT))->toContain('class="container"')->not->toContain('inky2')
			// The package is never touched, and nothing is worth a warning.
			->and($inky2->calls)->toBe([])
			->and(($this->warnings)())->toBe([]);
	});

	it('is Inky 2 when the package is installed and answers a real call', function (): void {
		$inky2    = inkyRendererEngine();
		$renderer = ($this->renderer)($inky2);

		expect($renderer->engine())->toBe('inky2')
			->and($renderer->render(INKY_LAYOUT))->toStartWith('<!-- inky2 -->')->toContain('class="container"')
			->and(($this->warnings)())->toBe([]);
	});

	it('asks the package once, however many emails are rendered', function (): void {
		$inky2    = inkyRendererEngine();
		$renderer = ($this->renderer)($inky2);
		$renderer->render(INKY_LAYOUT);
		$renderer->render(INKY_LAYOUT);
		$renderer->engine();

		expect($inky2->calls)->toBe(['why', 'version', 'transform', 'transform']);
	});
});

describe('when Inky 2 is installed and cannot run', function (): void {
	it('renders with Pinky when the package says why it cannot', function (): void {
		$inky2    = inkyRendererEngine(why: 'FFI is not enabled for web requests.');
		$renderer = ($this->renderer)($inky2);

		expect($renderer->render(INKY_LAYOUT))->toContain('class="container"')->not->toContain('inky2')
			->and($renderer->engine())->toBe('pinky')
			->and($renderer->status()['reason'])->toBe('FFI is not enabled for web requests.')
			// It never made the call that would have failed.
			->and($inky2->calls)->toBe(['why']);
	});

	// The released package says it can run when its native library is missing:
	// only a real call finds out.
	it('renders with Pinky when the first real call throws, and remembers it', function (): void {
		$inky2    = inkyRendererEngine(versionFails: new \RuntimeException('Could not find libinky shared library'));
		$renderer = ($this->renderer)($inky2);
		$first    = $renderer->render(INKY_LAYOUT);
		$renderer->render(INKY_LAYOUT);
		$renderer->render('<p>third</p>');

		expect($first)->toContain('class="container"')->not->toContain('inky2')
			->and($renderer->status()['reason'])->toBe('Could not find libinky shared library')
			// One failed load for the whole process, and one line in the log about it.
			->and($inky2->calls)->toBe(['why', 'version'])
			->and(($this->warnings)())->toHaveCount(1)
			->and(($this->warnings)()[0]['context']['reason'])->toBe('Could not find libinky shared library');
	});

	it('survives an error that is not an exception', function (): void {
		$renderer = ($this->renderer)(inkyRendererEngine(versionFails: new \Error('FFI API is restricted')));

		expect($renderer->render(INKY_LAYOUT))->toContain('class="container"')
			->and($renderer->engine())->toBe('pinky');
	});
});

describe('when Inky 2 fails on one email', function (): void {
	it('renders that email with Pinky and goes on using Inky 2', function (): void {
		$inky2    = inkyRendererEngine(transformFails: new \RuntimeException('inky native call failed (null result)'));
		$renderer = ($this->renderer)($inky2);
		$failed   = $renderer->render(INKY_LAYOUT);
		$again    = $renderer->render(INKY_LAYOUT);

		$inky2->transformFails = null;
		$after                 = $renderer->render(INKY_LAYOUT);

		expect($failed)->toContain('class="container"')->not->toContain('inky2')
			->and($again)->toContain('class="container"')->not->toContain('inky2')
			->and($after)->toStartWith('<!-- inky2 -->')
			->and($renderer->engine())->toBe('inky2')
			// Two emails failed: the log says so once.
			->and(($this->warnings)())->toHaveCount(1)
			->and(($this->warnings)()[0]['context']['reason'])->toBe('inky native call failed (null result)');
	});
});

describe('the setting', function (): void {
	it('keeps a site on Pinky when it is pinned there, without touching Inky 2', function (): void {
		$inky2    = inkyRendererEngine();
		$renderer = ($this->renderer)($inky2, 'pinky');

		expect($renderer->engine())->toBe('pinky')
			->and($renderer->render(INKY_LAYOUT))->not->toContain('inky2')
			->and($inky2->calls)->toBe([]);
	});

	it('still sends the mail when a site is pinned to an Inky 2 that cannot run', function (): void {
		$renderer = ($this->renderer)(inkyRendererEngine(installed: false), 'inky2');

		expect($renderer->render(INKY_LAYOUT))->toContain('class="container"')
			->and($renderer->engine())->toBe('pinky')
			// Asked for by name and not there: that is worth a line in the log.
			->and(($this->warnings)())->toHaveCount(1);
	});

	it('reads anything else as auto', function (?string $setting): void {
		expect(($this->renderer)(inkyRendererEngine(), $setting)->status()['setting'])->toBe('auto');
	})->with([null, '', 'AUTO', 'inky', 'pinky2']);
});

describe('what both engines do', function (): void {
	it('lets plain HTML through with its text intact', function (string $engine): void {
		$renderer = ($this->renderer)(inkyRendererEngine(), $engine);
		$html     = $renderer->render('<p>Hello <strong>Jane</strong>, 5 &lt; 6 &amp; so on</p>');

		expect($html)->toContain('<p>Hello <strong>Jane</strong>, 5 &lt; 6 &amp; so on</p>');
	})->with(['pinky', 'inky2']);

	it('turns a v1 layout into a container table', function (string $engine): void {
		expect(($this->renderer)(inkyRendererEngine(), $engine)->render(INKY_LAYOUT))
			->toContain('<table')->toContain('class="container"')->not->toContain('<container>');
	})->with(['pinky', 'inky2']);

	it('renders nothing for an empty body', function (): void {
		$inky2 = inkyRendererEngine();

		expect(($this->renderer)($inky2)->render(''))->toBe('')
			->and($inky2->calls)->toBe([]);
	});
});

describe('what the admin is told', function (): void {
	it('names the engine in one line', function (Inky2 $inky2, ?string $setting, string $line): void {
		expect(($this->renderer)($inky2, $setting)->summary())->toBe($line);
	})->with([
		'not installed'       => [fn () => inkyRendererEngine(installed: false), null, 'Pinky (Inky 1). Inky 2 is not installed.'],
		'running'             => [fn () => inkyRendererEngine(), null, 'Inky 2 (2.0.0-test)'],
		'installed, unusable' => [fn () => inkyRendererEngine(why: 'FFI is off.'), null, 'Pinky (Inky 1). Inky 2 is installed but cannot run here: FFI is off.'],
		'pinned to Pinky'     => [fn () => inkyRendererEngine(), 'pinky', 'Pinky (Inky 1), chosen in Settings → Mailer.'],
		'pinned, missing'     => [fn () => inkyRendererEngine(installed: false), 'inky2', 'Pinky (Inky 1). Inky 2 is chosen in Settings → Mailer but is not installed.'],
	]);

	// The Server Check page draws the same facts as a badge and a note. Green
	// is Inky 2 at work, gray is Pinky by choice or by default, and amber is
	// Pinky standing in for an Inky 2 the site asked for.
	it('gives the page a badge, its color and a note', function (Inky2 $inky2, ?string $setting, string $badge, string $level, string $note): void {
		$status = ($this->renderer)($inky2, $setting)->status();

		expect([$status['badge'], $status['level'], $status['note']])->toBe([$badge, $level, $note]);
	})->with([
		'not installed'       => [fn () => inkyRendererEngine(installed: false), null, 'Pinky', 'muted', 'Inky 2 is not installed.'],
		'running'             => [fn () => inkyRendererEngine(), null, 'Inky 2', 'success', '2.0.0-test'],
		'installed, unusable' => [fn () => inkyRendererEngine(why: 'FFI is off.'), null, 'Pinky', 'warning', 'Inky 2 is installed but cannot run here: FFI is off.'],
		'pinned to Pinky'     => [fn () => inkyRendererEngine(), 'pinky', 'Pinky', 'muted', 'Chosen in Settings → Mailer.'],
		'pinned, missing'     => [fn () => inkyRendererEngine(installed: false), 'inky2', 'Pinky', 'warning', 'Inky 2 is chosen in Settings → Mailer but is not installed.'],
	]);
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

	// The released beta has isAvailable() and no whyUnavailable().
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
