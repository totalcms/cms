<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\TotalFormFactory;
use TotalCMS\Domain\Builder\Service\BuilderPreviewService;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Mailer\Data\RenderedBulkMessage;
use TotalCMS\Domain\Mailer\Service\BulkMailerService;
use TotalCMS\Domain\Mailer\Service\EmailLayout;
use TotalCMS\Domain\Mailer\Service\EmailSender;
use TotalCMS\Domain\Mailer\Service\EmailService;
use TotalCMS\Domain\Mailer\Service\Inky2;
use TotalCMS\Domain\Mailer\Service\InkyRenderer;
use TotalCMS\Domain\Mailer\Service\MailerFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Seo\Service\SeoSettingsLoader;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;

/*
 * The page a mail is put in is a Twig template: the Default layout core
 * ships (a logo and the site's name above a white sheet, the mail's own
 * body in the sheet, a footer under it), or an email template of Site
 * Builder. A mailer template chooses None, the site's layout or a named
 * template; a mail without one follows the site. A body is a fragment; a
 * few classes give it a button, detail rows, a code and a note. Styles are
 * written onto the tags, since Gmail and Outlook drop a style block.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c                = $this->app->getContainer();
	$this->config           = $this->c->get(Config::class);
	$this->config->siteName = 'Larkspur & Co';
	$this->layout           = fn (): EmailLayout => $this->c->get(EmailLayout::class);
	$this->set              = function (array $mailer = [], array $commerce = []): void {
		$this->config->mailer   = $mailer + $this->config->mailer;
		$this->config->commerce = $commerce + $this->config->commerce;
	};
	// A site without Inky 2, so these tests say the same on a machine that
	// has foundation/inky installed. With Inky 2, Inky writes the styles
	// onto the tags, in its own spelling: see 'a mail built by Inky 2'.
	$this->noInky2 = new class extends Inky2 {
		public function installed(): bool
		{
			return false;
		}
	};
	$this->c->set(Inky2::class, $this->noInky2);
	/** Save a mailer template with this body, on the site's layout as the admin form starts one. */
	$this->template = function (string $bodyHtml, array $more = []): void {
		$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('mailer');
		$this->c->get(ObjectSaver::class)->saveObject('mailer', array_filter($more, fn (mixed $value): bool => $value !== null) + [
			'layout' => 'default',
			'id' => 'layout-notice', 'name' => 'Notice', 'active' => true,
			'to' => 'owner@site.test', 'subject' => 'News for {{ data.name }}', 'bodyHtml' => $bodyHtml,
		]);
	};
	/** Send the template through EmailService, and hand back the mail the sender was given. */
	$this->sendTemplate = function (array $vars = []): array {
		$real   = $this->c->get(EmailSender::class);
		$sent   = [];
		$sender = $this->createStub(EmailSender::class);
		$sender->method('send')->willReturnCallback(function (array $email) use (&$sent, $real): OperationResult {
			// What the real sender would put on the wire.
			$sent[] = $real->prepare($email);

			return OperationResult::success('sent');
		});
		$this->c->set(EmailSender::class, $sender);
		$result = $this->c->get(EmailService::class)->sendEmail('layout-notice', ['name' => 'Jane'], vars: $vars);
		expect($result->success)->toBeTrue($result->message);

		return $sent[0];
	};
	/**
	 * Put an email template in Site Builder, as the admin's template form
	 * would. Give each test its own id: the test environment compiles a
	 * template once and never looks at the file again.
	 */
	$this->emailTemplate = function (string $id, string $source): void {
		$file = cmsDataDir() . 'builder/email/' . $id . '.twig';
		is_dir(dirname($file)) || mkdir(dirname($file), 0755, true);
		file_put_contents($file, $source);
	};
	/** The style attribute of the first tag matching the pattern. */
	$this->style = function (string $html, string $tag): string {
		preg_match('~<' . $tag . '[^>]*\sstyle="([^"]*)"~i', $html, $found);

		return $found[1] ?? '';
	};
});

const SHELL_BODY = '<h1>Thank you</h1><p>Your order is on its way.</p>';

describe('which mails are wrapped', function (): void {
	it('wraps a body that is a fragment', function (): void {
		$html = ($this->layout)()->apply(SHELL_BODY, null, ['subject' => 'Your order <1042>']);

		expect($html)->toStartWith('<!doctype html>')
			->toContain('<title>Your order &lt;1042&gt;</title>')
			->toContain('Larkspur &amp; Co')
			->toContain('Your order is on its way.')
			->and(substr_count($html, '<body'))->toBe(1)
			->and(substr_count($html, '<h1'))->toBe(1);
	});

	it('leaves a body that is already a page alone', function (string $page): void {
		expect(($this->layout)()->apply($page))->toBe($page);
	})->with([
		'doctype' => ["<!DOCTYPE html>\n<p>Hi</p>"],
		'html'    => ['<html lang="en"><p>Hi</p></html>'],
		'body'    => ['<body><p>Hi</p></body>'],
	]);

	it('leaves a body alone when the sender says so', function (): void {
		expect(($this->layout)()->apply(SHELL_BODY, false))->toBe(SHELL_BODY);
	});

	it('leaves a body alone when the choice is None', function (): void {
		expect(($this->layout)()->apply(SHELL_BODY, 'none'))->toBe(SHELL_BODY)
			// A template's body still gets its Inky step, and nothing more.
			->and(($this->layout)()->compose(SHELL_BODY, 'none'))->toContain(SHELL_BODY)->not->toContain('mail-sheet', 'Larkspur');
	});

	// The switch of the first 3.7 betas is gone: the site always has a
	// layout, and a mailer template is what says None.
	it('gives the Default layout to a site that still has the old switch saved', function (mixed $saved): void {
		($this->set)(['layout' => $saved]);

		expect(($this->layout)()->template('default'))->toBe(EmailLayout::BUILT_IN_TEMPLATE)
			->and(($this->layout)()->apply(SHELL_BODY))->toContain('class="mail-sheet"');
	})->with([true, false, null, '', 0]);

	// A sender that holds a page and wants the layout all the same says so:
	// the page's own wrapper comes off, any style block stays.
	it('takes a body out of its page when told to wrap even a page', function (): void {
		$html = ($this->layout)()->apply('<html><head><style>.mine{color:#123456}</style></head><body><h1>Hello</h1><p class="mine">Styled by me</p></body></html>', true);

		expect(substr_count($html, '<body'))->toBe(1)
			->and(substr_count($html, '<html'))->toBe(1)
			->and($html)->toContain('Larkspur &amp; Co')
			->and(($this->style)($html, 'p class="mine"'))->toContain('color: #123456');
	});

	it('sends nothing for an empty body', function (): void {
		expect(($this->layout)()->apply(''))->toBe('');
	});

	it('knows a page from a fragment', function (): void {
		expect(EmailLayout::isFullPage('<p>the body of the letter</p>'))->toBeFalse()
			->and(EmailLayout::isFullPage('<table><tbody><tr><td>x</td></tr></tbody></table>'))->toBeFalse()
			->and(EmailLayout::isFullPage(" <!doctype html>\n<html>"))->toBeTrue()
			->and(EmailLayout::isFullPage('<BODY class="x">'))->toBeTrue();
	});
});

describe('which layout a mail gets', function (): void {
	it('knows a stored choice of an email template', function (string $choice, bool $is): void {
		expect(EmailLayout::isTemplateChoice($choice))->toBe($is);
	})->with([
		['email/letter', true],
		['email/shop/receipt-2', true],
		['email/v1.2', true],
		['email', false],
		['email/', false],
		['email/../layouts/default', false],
		['email/.hidden', false],
		['email/a//b', false],
		['layouts/default', false],
		['default', false],
		['none', false],
		['', false],
	]);

	it('is none, the site\'s, or the named template', function (): void {
		($this->emailTemplate)('letter', '{{ body }}');
		($this->emailTemplate)('shop/receipt', '{{ body }}');
		$layout = ($this->layout)();

		expect($layout->template('none'))->toBeNull()
			->and($layout->template('default'))->toBe('email/layouts/default.twig')
			->and($layout->template('email/letter'))->toBe('email/letter.twig')
			->and($layout->template('email/shop/receipt'))->toBe('email/shop/receipt.twig');
	});

	it('is the site\'s when the named template is gone, and the Default when the site\'s is gone', function (): void {
		($this->emailTemplate)('brand', '{{ body }}');
		($this->set)(['layout' => 'email/brand']);

		expect(($this->layout)()->template('email/deleted'))->toBe('email/brand.twig')
			->and(($this->layout)()->template('not a layout'))->toBe('email/brand.twig');

		($this->set)(['layout' => 'email/also-deleted']);

		expect(($this->layout)()->template('default'))->toBe('email/layouts/default.twig')
			->and(($this->layout)()->template('email/deleted'))->toBe('email/layouts/default.twig');
	});

	it('is the site\'s for a mail that has no mailer template', function (): void {
		($this->emailTemplate)('no-template', '<html><body><section class="brand">{{ body }}</section></body></html>');
		($this->set)(['layout' => 'email/no-template']);

		expect($this->c->get(EmailSender::class)->prepare(['bodyHtml' => SHELL_BODY])['bodyHtml'])->toMatch('~<section class="brand">\s*<h1>Thank you</h1>~')->not->toContain('mail-sheet');
	});

	it('never reads a template outside the email templates', function (): void {
		is_dir(cmsDataDir() . 'builder/pages') || mkdir(cmsDataDir() . 'builder/pages', 0755, true);
		file_put_contents(cmsDataDir() . 'builder/pages/secret.twig', 'A PAGE {{ body }}');
		($this->set)(['layout' => 'pages/secret']);

		expect(($this->layout)()->template('pages/secret'))->toBe('email/layouts/default.twig')
			->and(($this->layout)()->apply(SHELL_BODY, 'email/../pages/secret'))->not->toContain('A PAGE');
	});
});

describe('an email template of Site Builder', function (): void {
	it('is given the mail and the settings of the layout', function (): void {
		($this->emailTemplate)('vars', '<!doctype html><html><body><p id="vars">' . implode('|', [
			'{{ subject|e }}', '{{ siteName|e }}', '{{ showName ? "name" : "no name" }}', '[{{ logo }}]', '{{ accent }}', '{{ accentText }}', '{{ accentTint }}',
			'{{ footer|join(" / ")|e }}', '{{ unsubscribeUrl|e }}',
		]) . '</p><div id="body">{{ body }}</div></body></html>');
		($this->set)(['layoutAccent' => '#1e3a8a', 'layoutShowName' => false, 'layoutFooter' => "Line <one>\nLine two"]);

		$html = ($this->layout)()->apply('<p>Body</p>', 'email/vars', ['subject' => 'Hi <you>', 'unsubscribeUrl' => 'https://shop.example/u?a=1&b=2']);

		expect($html)->toContain('<p id="vars">Hi &lt;you&gt;|Larkspur &amp; Co|no name|[]|#1e3a8a|#ffffff|', '<div id="body"><p>Body</p></div>')
			->toMatch('~\|#[0-9a-f]{6}\|Line &lt;one&gt; / Line two\|https://shop\.example/u\?a=1&amp;b=2</p>~');
	});

	it('has its style block written onto the tags, and keeps a media query in the block', function (): void {
		($this->emailTemplate)('styled', '<html><head><style>.sheet p { color: #123456; } a.button { background: {{ accent }}; } @media (max-width: 500px) { .sheet { padding: 0 !important; } }</style></head><body><div class="sheet">{{ body }}</div></body></html>');
		$html = ($this->layout)()->apply('<p>Hi</p><a class="button" href="#">Go</a>', 'email/styled');

		expect(($this->style)($html, 'p'))->toContain('color: #123456')
			->and(($this->style)($html, 'a class="button"'))->toContain('background: ' . EmailLayout::DEFAULT_ACCENT)
			->and($html)->toContain('@media (max-width: 500px)');
	});

	// A page that is wrapped all the same has its own style block in the head.
	// A layout's author does not have to carry it over: it lands in the head of their page.
	it('keeps the styles of a page it wraps, without being asked', function (): void {
		($this->emailTemplate)('plain', '<html><head><title>x</title></head><body>{{ body }}</body></html>');
		$html = ($this->layout)()->apply('<html><head><style>.mine{color:#654321}</style></head><body><p class="mine">Hi</p></body></html>', true);

		expect($html)->toContain('class="mail-sheet"');

		($this->set)(['layout' => 'email/plain']);
		$html = ($this->layout)()->apply('<html><head><style>.mine{color:#654321}</style></head><body><p class="mine">Hi</p></body></html>', true);

		expect(($this->style)($html, 'p class="mine"'))->toContain('color: #654321')
			->and(substr_count($html, '<body'))->toBe(1);
	});

	it('gives way to the Default layout when it cannot be rendered', function (string $broken): void {
		($this->emailTemplate)('broken', $broken);
		$html = ($this->layout)()->apply(SHELL_BODY, 'email/broken');

		expect($html)->toContain('class="mail-sheet"', 'Your order is on its way.')->not->toContain('cms-twig-error', 'Error rendering');
	})->with([
		'a syntax error'    => ['<html>{% if %}{{ body }}</html>'],
		'an unknown filter' => ['<html>{{ body|nosuchfilter }}</html>'],
		'a missing include' => ['<html>{% include "email/nowhere.twig" %}{{ body }}</html>'],
	]);

	// libxml gives a page without a doctype the HTML 4 one, which puts some
	// mail clients in quirks mode.
	it('is sent as an HTML5 page, whether or not it says so', function (string $source): void {
		($this->emailTemplate)('bare', $source);
		$html = ($this->layout)()->apply(SHELL_BODY, 'email/bare');

		expect($html)->toStartWith('<!doctype html>')->toContain('Your order is on its way.')
			->and(substr_count(strtolower($html), '<!doctype'))->toBe(1);
	})->with([
		'a fragment'             => ['<div class="mine">{{ body }}</div>'],
		'a page with no doctype' => ['<html><body>{{ body }}</body></html>'],
		'a page with one'        => ["<!DOCTYPE html>\n<html><body>{{ body }}</body></html>"],
	]);

	it('gives way to the Default layout when it renders nothing', function (): void {
		($this->emailTemplate)('empty', '{# nothing yet #}  ');

		expect(($this->layout)()->apply(SHELL_BODY, 'email/empty'))->toContain('class="mail-sheet"', 'Your order is on its way.');
	});

	it('can be a copy of the Default layout, which then renders the same', function (): void {
		($this->emailTemplate)('copy', EmailLayout::builtInSource());

		expect(EmailLayout::builtInSource())->toContain('<td class="mail-sheet">', '{{ body }}')
			->and(($this->layout)()->apply(SHELL_BODY, 'email/copy', ['subject' => 'S']))->toBe(($this->layout)()->apply(SHELL_BODY, 'default', ['subject' => 'S']));
	});

	it('renders the layout the docs print as an example', function (): void {
		$doc = (string)file_get_contents(dirname(__DIR__, 2) . '/resources/docs/notifications/mailer.md');
		expect(preg_match('~```twig\n(<!DOCTYPE html>.*?</html>)\n```~s', $doc, $found))->toBe(1);
		($this->emailTemplate)('docs-example', $found[1]);

		$html = ($this->layout)()->apply('<h1>Hello</h1><p><a class="button" href="https://example.com/x">Go</a></p><p class="note">Small</p>', 'email/docs-example', ['subject' => 'S', 'unsubscribeUrl' => 'https://example.com/u']);

		// Its own page, not the Default it would fall back to, with its styles on the tags.
		expect($html)->toContain('class="column"', '<h1 style="', 'Unsubscribe')->not->toContain('mail-sheet')
			->and($html)->toMatch('~<a class="button" href="https://example.com/x" style="[^"]*background: #2563eb~')
			->and($html)->toMatch('~<p class="note" style="[^"]*font-size: 13px~');
	});

	it('is previewed around a sample mail that shows every kind of thing a body holds', function (): void {
		$sample = ($this->layout)()->sampleVariables();

		expect($sample['body'])->toContain('<h1>', '<h2>', '<h3>', 'class="button"', 'class="details"', 'class="total"', 'class="code"', 'class="note"', '<ul>', '<hr>')
			->and($sample)->toHaveKeys(['subject', 'siteName', 'showName', 'logo', 'accent', 'accentText', 'accentTint', 'footer', 'unsubscribeUrl']);

		$preview = $this->c->get(BuilderPreviewService::class)->render('email/letter.twig', '<main>{{ siteName|e }}: {{ body }}</main>', '', '');

		expect($preview)->toContain('<main>Larkspur &amp; Co: ', 'Thanks for your order')->not->toContain('Preview error');
	});
});

describe('the look', function (): void {
	it('writes the styles onto the tags, where every mail client reads them', function (): void {
		$html = ($this->layout)()->apply(SHELL_BODY);

		expect(($this->style)($html, 'h1'))->toContain('font-size: 25px')
			->and(($this->style)($html, 'p'))->toContain('margin: 0 0 16px')
			// The page is grey, the sheet white with a hairline border.
			->and($html)->toContain('#f4f3f1')->toContain('border: 1px solid #e7e5e4');
	});

	// A table with a fixed width does not obey max-width, so on a phone the
	// mail would be 600px wide and scroll sideways. The column is as wide as
	// its window up to 600px; Outlook on Windows, which ignores max-width,
	// gets the 600 from a table only it reads.
	it('is 600px wide at most, and narrower on a phone', function (): void {
		$html = ($this->layout)()->apply(SHELL_BODY);
		preg_match('~<table[^>]*class="mail-column"[^>]*>~', $html, $column);

		expect($column[0])->toContain('width="100%"')->not->toContain('width="600"')
			->and(($this->style)($html, 'table role="presentation" class="mail-column"'))->toContain('max-width: 600px')->toMatch('~(?<!max-)width: 100%~')->not->toMatch('~(?<!max-)width: 600px~')
			->and($html)->toContain('<!--[if mso]><table role="presentation" width="600"')->toContain('<!--[if mso]></td></tr></table><![endif]-->');
	});

	it('gives a button the accent color and a text color that can be read on it', function (string $accent, string $text): void {
		($this->set)(['layoutAccent' => $accent]);
		$style = ($this->style)(($this->layout)()->apply('<p><a class="button" href="https://example.com/a?b=1&amp;c=2">Go</a></p>'), 'a class="button"');

		expect($style)->toContain('background: ' . strtolower($accent))->toContain("color: {$text}");
	})->with([
		'orange takes dark text' => ['#F97318', '#1c1917'],
		'navy takes white text'  => ['#1e3a8a', '#ffffff'],
		'three digits'           => ['#fc0', '#1c1917'],
	]);

	it('uses its own accent when the setting is not a color', function (mixed $accent): void {
		($this->set)(['layoutAccent' => $accent]);

		expect(($this->style)(($this->layout)()->apply('<a class="button" href="#">Go</a>'), 'a class="button"'))->toContain('background: ' . EmailLayout::DEFAULT_ACCENT);
	})->with(['', 'red; } body { display:none', null, 42]);

	it('reads the color a color field saves', function (): void {
		($this->set)(['layoutAccent' => ['hex' => '#0F766E', 'oklch' => ['l' => 50, 'c' => 0.1, 'h' => 180]]]);

		expect(($this->style)(($this->layout)()->apply('<a class="button" href="#">Go</a>'), 'a class="button"'))->toContain('background: #0f766e');
	});

	it('styles detail rows, with a total under a dark rule', function (): void {
		$html = ($this->layout)()->apply('<table class="details"><tr><td>Edition</td><td>Pro</td></tr><tr class="total"><td>Total</td><td>$225.00</td></tr></table>');

		expect(($this->style)($html, 'table class="details"'))->toContain('width: 100%')->toContain('border-collapse: collapse')
			->and($html)
			->toMatch('~<td style="[^"]*border-top: 1px solid #e7e5e4[^"]*">Edition</td>~')
			->toMatch('~<td style="[^"]*text-align: right[^"]*">Pro</td>~')
			->toMatch('~<td style="[^"]*border-top: 2px solid #1c1917[^"]*font-weight: 700[^"]*">Total</td>~');
	});

	it('puts a code on a tint of the accent, with the accent beside it', function (): void {
		($this->set)(['layoutAccent' => '#F97318']);
		$style = ($this->style)(($this->layout)()->apply('<p class="code">TCMS-7F2A-91C4</p>'), 'p class="code"');

		expect($style)->toContain('border-left: 4px solid #f97318')->toContain('monospace')
			->toMatch('~background: #f[0-9a-f]{5}~');
	});

	it('makes a note small and muted', function (): void {
		expect(($this->style)(($this->layout)()->apply('<p class="note">This link works for a day.</p>'), 'p class="note"'))->toContain('color: #78716c');
	});

	it('leaves a plain table alone, as Inky lays out with tables', function (): void {
		$html = ($this->layout)()->apply('<table class="row"><tbody><tr><th class="columns">x</th></tr></tbody></table>');

		// A cell gets the font, which Outlook does not pass down into a table, and nothing else.
		expect(($this->style)($html, 'th class="columns"'))->toStartWith('font-family:')->not->toContain('border')->not->toContain('padding')
			->and(($this->style)($html, 'table class="row"'))->toBe('');
	});

	// Inky's button is a table: the color goes on its cell, where a button
	// Inky 2 colors another way (secondary, success) says its own.
	it('gives the button Inky makes the same look', function (): void {
		$html = ($this->layout)()->apply('<table class="button"><tr><td><table><tr><td class="inner"><a href="#">Go</a></td></tr></table></td></tr></table>');

		expect(($this->style)($html, 'td class="inner"'))->toContain('background: ' . EmailLayout::DEFAULT_ACCENT, 'border-radius: 8px')
			->and(($this->style)($html, 'a href="#"'))->toContain('padding: 12px 22px', 'border-radius: 8px', 'text-decoration: none', 'color: #ffffff')->not->toContain('background');
	});
});

describe('the logo', function (): void {
	// The SEO settings are the one place a site keeps its logo. A stand-in
	// for them says what the site uploaded, by property.
	beforeEach(function (): void {
		$this->seoImages = function (array $images, ?\Throwable $fails = null, array $sizes = []): void {
			$seo = $this->createStub(SeoSettingsLoader::class);
			$seo->method('imageSize')->willReturnCallback(static fn (string $property): ?array => $sizes[$property] ?? null);
			$seo->method('imageUrl')->willReturnCallback(function (string $property, array $transform) use ($images, $fails): string {
				expect($transform)->toBe(EmailLayout::LOGO_IMAGE);

				return $fails === null ? ($images[$property] ?? '') : throw $fails;
			});
			$this->c->set(SeoSettingsLoader::class, $seo);
		};
	});

	it('shows the site name alone when the site has no logo', function (): void {
		expect(($this->layout)()->apply(SHELL_BODY))->not->toContain('<img')->toContain('Larkspur &amp; Co');
	});

	it('is the Organization Logo of the SEO settings', function (): void {
		($this->seoImages)(['organizationLogo' => 'https://site.test/imageworks/seo-site/seo-site/organizationLogo.png?h=72&fit=max&fm=png', 'icon' => 'https://site.test/icon.png']);

		expect(($this->layout)()->apply(SHELL_BODY))
			->toMatch('~<img src="https://site\.test/imageworks/seo-site/seo-site/organizationLogo\.png\?h=72&amp;fit=max&amp;fm=png"[^>]*height="36"~')
			->not->toContain('icon.png');
	});

	it('is the site Icon when there is no Organization Logo', function (): void {
		($this->seoImages)(['icon' => 'https://site.test/imageworks/seo-site/seo-site/icon.png?h=72']);

		expect(($this->layout)()->apply(SHELL_BODY))->toContain('<img src="https://site.test/imageworks/seo-site/seo-site/icon.png?h=72"');
	});

	// A mail client given only a height can draw the file at its own width.
	it('says how wide it is, from the size the image was saved with', function (): void {
		($this->seoImages)(['organizationLogo' => 'https://site.test/logo.png'], null, ['organizationLogo' => ['width' => 600, 'height' => 200], 'icon' => ['width' => 512, 'height' => 512]]);

		expect(($this->layout)()->apply(SHELL_BODY))->toMatch('~<img src="https://site\.test/logo\.png" width="108" height="36" style="[^"]*width: 108px; height: 36px;~');
	});

	it('takes the size of the Icon when the Icon is the logo', function (): void {
		($this->seoImages)(['icon' => 'https://site.test/icon.png'], null, ['organizationLogo' => ['width' => 600, 'height' => 200], 'icon' => ['width' => 512, 'height' => 512]]);

		expect(($this->layout)()->apply(SHELL_BODY))->toContain('<img src="https://site.test/icon.png" width="36" height="36"');
	});

	it('says only the height when the size is not known', function (): void {
		($this->seoImages)(['organizationLogo' => 'https://site.test/logo.png']);

		expect(($this->layout)()->apply(SHELL_BODY))->toMatch('~<img src="https://site\.test/logo\.png" height="36"~')->not->toMatch('~<img[^>]* width="~');
	});

	it('is 36 high, and less high when that would pass 220 wide', function (int $width, int $height, array $shown): void {
		expect(EmailLayout::logoBox($width, $height))->toBe($shown);
	})->with([
		'square'          => [512, 512, ['width' => 36, 'height' => 36]],
		'three to one'    => [600, 200, ['width' => 108, 'height' => 36]],
		'just fits'       => [2200, 360, ['width' => 220, 'height' => 36]],
		'very wide'       => [2000, 200, ['width' => 220, 'height' => 22]],
		'very tall'       => [10, 2000, ['width' => 1, 'height' => 36]],
		'no size'         => [0, 0, ['width' => 0, 'height' => 36]],
	]);

	it('is asked for at twice the height it is shown at, as a PNG', function (): void {
		expect(EmailLayout::LOGO_IMAGE)->toBe(['h' => 72, 'fit' => 'max', 'fm' => 'png']);
	});

	it('can stand without the name, for a logo that spells it', function (): void {
		($this->seoImages)(['organizationLogo' => 'https://site.test/logo.png']);
		($this->set)(['layoutShowName' => false]);
		$html = ($this->layout)()->apply(SHELL_BODY);

		expect($html)->toContain('<img src="https://site.test/logo.png"')->not->toContain('class="mail-name"');
	});

	it('is left out when the SEO settings cannot be read, and the mail still goes', function (): void {
		($this->seoImages)([], new RuntimeException('the seo-site record is unreadable'));

		expect(($this->layout)()->apply(SHELL_BODY))->toContain('class="mail-sheet"', 'Larkspur &amp; Co')->not->toContain('<img');
	});

	it('is left out when its address is not one a mail client loads', function (string $address): void {
		($this->seoImages)(['organizationLogo' => $address]);

		expect(($this->layout)()->apply(SHELL_BODY))->not->toContain('<img');
	})->with(['javascript:alert(1)', 'data:image/png;base64,AAAA', '/imageworks/logo.png']);
});

describe('the footer', function (): void {
	it('is the site name on a site that has set nothing', function (): void {
		expect(($this->layout)()->apply(SHELL_BODY))->toMatch('~<td class="mail-footer"[^>]*>\s*Larkspur &amp; Co\s*</td>~');
	});

	it('is the business name and address when the store has them, and never the tax ID', function (): void {
		($this->set)([], ['businessName' => 'Larkspur Roastery LLC', 'businessAddress' => "12 Mill Lane\nPortland, OR 97201", 'businessTaxId' => 'VAT DE123456789']);
		$html = ($this->layout)()->apply(SHELL_BODY);

		expect($html)->toContain('Larkspur Roastery LLC · 12 Mill Lane · Portland, OR 97201')->not->toContain('DE123456789');
	});

	it('is the Organization Name and address of the Site SEO settings on a site without a store', function (): void {
		$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('seo-site');
		$this->c->get(ObjectSaver::class)->saveObject('seo-site', [
			'id'      => 'seo-site', 'organizationName' => 'Larkspur Roastery',
			'address' => ['line1' => '12 Mill Lane', 'city' => 'Portland', 'region' => 'OR', 'postalCode' => '97201', 'country' => 'US'],
		]);

		expect(($this->layout)()->apply(SHELL_BODY))->toContain('Larkspur Roastery · 12 Mill Lane · Portland, OR 97201 · United States');

		// What Settings → Commerce has comes first, each on its own.
		($this->set)([], ['businessName' => 'Larkspur Roastery LLC']);
		expect(($this->layout)()->apply(SHELL_BODY))->toContain('Larkspur Roastery LLC · 12 Mill Lane · Portland, OR 97201 · United States');

		($this->set)([], ['businessAddress' => 'PO Box 9']);
		expect(($this->layout)()->apply(SHELL_BODY))->toContain('Larkspur Roastery LLC · PO Box 9')->not->toContain('Mill Lane');
	});

	it('is the footer written in the settings, line for line', function (): void {
		($this->set)(['layoutFooter' => "Larkspur <Roastery>\n\n 12 Mill Lane "], ['businessName' => 'Ignored LLC']);
		$html = ($this->layout)()->apply(SHELL_BODY);

		expect($html)->toContain('Larkspur &lt;Roastery&gt;<br>12 Mill Lane')->not->toContain('Ignored LLC');
	});

	it('carries the unsubscribe link of a bulk send', function (): void {
		$html = ($this->layout)()->apply(SHELL_BODY, null, ['unsubscribeUrl' => 'https://shop.example/unsubscribe?t=a&u=b']);

		expect($html)->toContain('<a href="https://shop.example/unsubscribe?t=a&amp;u=b"')->toContain('Unsubscribe</a>');
	});

	it('leaves the link out when the body already has it', function (): void {
		$url  = 'https://shop.example/unsubscribe?t=a&u=b';
		$html = ($this->layout)()->apply(SHELL_BODY . '<p><a href="https://shop.example/unsubscribe?t=a&amp;u=b">Stop these emails</a></p>', null, ['unsubscribeUrl' => $url]);

		expect(substr_count($html, 'shop.example/unsubscribe'))->toBe(1);
	});
});

describe('the sender', function (): void {
	it('puts every mail it is handed in the layout', function (): void {
		$email = $this->c->get(EmailSender::class)->prepare(['to' => 'a@example.com', 'subject' => 'Hello', 'bodyHtml' => SHELL_BODY, 'bodyText' => 'Thank you']);

		expect($email['bodyHtml'])->toStartWith('<!doctype html>')->toContain('<title>Hello</title>')
			// The text part is the sender's own.
			->and($email['bodyText'])->toBe('Thank you');
	});

	it('takes a choice of layout as a mailer template stores it', function (): void {
		($this->emailTemplate)('sender-letter', '<html><body><div class="mine">{{ body }}</div></body></html>');
		$sender = $this->c->get(EmailSender::class);

		expect($sender->prepare(['bodyHtml' => SHELL_BODY, 'layout' => 'email/sender-letter'])['bodyHtml'])->toMatch('~<div class="mine">\s*<h1>Thank you</h1>~')
			->and($sender->prepare(['bodyHtml' => SHELL_BODY, 'layout' => 'none'])['bodyHtml'])->toBe(SHELL_BODY)
			->and($sender->prepare(['bodyHtml' => SHELL_BODY, 'layout' => 'default'])['bodyHtml'])->toContain('class="mail-sheet"');
	});

	it('does as the mail says about the layout', function (): void {
		$sender = $this->c->get(EmailSender::class);

		expect($sender->prepare(['bodyHtml' => SHELL_BODY, 'layout' => false])['bodyHtml'])->toBe(SHELL_BODY)
			->and($sender->prepare(['bodyHtml' => '<html><body>' . SHELL_BODY . '</body></html>', 'layout' => true])['bodyHtml'])->toContain('Larkspur &amp; Co')
			->and($sender->prepare(['bodyText' => 'Text only']))->toBe(['bodyText' => 'Text only']);
	});

	it('hands the unsubscribe link on to the footer', function (): void {
		$email = $this->c->get(EmailSender::class)->prepare(['bodyHtml' => SHELL_BODY, 'unsubscribeUrl' => 'https://shop.example/u/1']);

		expect($email['bodyHtml'])->toContain('href="https://shop.example/u/1"');
	});
});

describe('a mail sent from a template', function (): void {
	it('is put in the layout, once', function (): void {
		($this->template)('<h1>Hello {{ data.name|e }}</h1><p>Welcome.</p>');
		$email = ($this->sendTemplate)();

		expect($email['bodyHtml'])->toStartWith('<!doctype html>')
			->toContain('<title>News for Jane</title>', 'Hello Jane', 'Larkspur &amp; Co')
			->and(substr_count($email['bodyHtml'], '<body'))->toBe(1)
			->and(substr_count($email['bodyHtml'], 'class="mail-sheet"'))->toBe(1)
			->and(substr_count($email['bodyHtml'], '<h1'))->toBe(1);
	});

	// On a site with Inky 2: the sheet and the body in it go to Inky as one page.
	it('gets its Inky tags turned into tables by Inky 2, inside the sheet', function (): void {
		$this->c->set(Inky2::class, new class extends Inky2 {
			public function installed(): bool
			{
				return true;
			}

			public function whyUnavailable(): ?string
			{
				return null;
			}

			public function version(): string
			{
				return '2.0.0-test';
			}

			public function build(string $html, array $variables = [], bool $fragment = false): string
			{
				return str_replace(['<row>', '</row>'], ['<table class="row"><tr>', '</tr></table>'], $html);
			}
		});
		($this->template)('<row><columns><p>Hi {{ data.name|e }}</p></columns></row>');
		$html = ($this->sendTemplate)()['bodyHtml'];

		expect($html)->toContain('class="mail-sheet"', 'Hi Jane')->toMatch('~<table[^>]*class="row"~')
			->not->toContain('<row>')
			->and(substr_count($html, 'class="mail-sheet"'))->toBe(1);
	});

	it('keeps its Inky tags as written on a site without Inky 2', function (): void {
		($this->template)('<row><columns><p>Hi {{ data.name|e }}</p></columns></row>');
		$html = ($this->sendTemplate)()['bodyHtml'];

		expect($html)->toContain('class="mail-sheet"', 'Hi Jane', '<row>', '<columns>');
	});

	it('is sent as written when its template has Layout set to None', function (): void {
		($this->template)('<h1>Hello {{ data.name|e }}</h1>', ['layout' => 'none']);

		expect(($this->sendTemplate)()['bodyHtml'])->toContain('Hello Jane')->not->toContain('mail-sheet', 'Larkspur');
	});

	it('is sent as written when its body is a page already', function (): void {
		($this->template)('<html><head><style>h1{color:#123456}</style></head><body><h1>Hello {{ data.name|e }}</h1></body></html>');

		expect(($this->sendTemplate)()['bodyHtml'])->toContain('Hello Jane')->not->toContain('mail-sheet', 'Larkspur');
	});

	// Every mailer template of a site that updates was saved before the
	// field existed. None of its mails may change.
	it('is sent as written when its template was saved before it had a Layout', function (): void {
		($this->template)('<h1>Hello {{ data.name|e }}</h1>');
		$file   = cmsDataDir() . 'mailer/layout-notice.json';
		$stored = json_decode((string)file_get_contents($file), true);
		expect($stored['layout'])->toBe('default');
		unset($stored['layout']);
		file_put_contents($file, json_encode($stored));
		$this->setUpApp(bootstrap());
		$this->c                               = $this->app->getContainer();
		$this->c->get(Config::class)->siteName = 'Larkspur & Co';

		expect($this->c->get(MailerFetcher::class)->fetchMailer('layout-notice')->layout)->toBe('none')
			->and(($this->sendTemplate)()['bodyHtml'])->toContain('Hello Jane')->not->toContain('mail-sheet', 'Larkspur');
	});

	it('is sent as written when it was made without a Layout, as a script or an import makes one', function (): void {
		($this->template)('<h1>Hello {{ data.name|e }}</h1>', ['layout' => '']);

		expect($this->c->get(MailerFetcher::class)->fetchMailer('layout-notice')->layout)->toBe('none')
			->and(($this->sendTemplate)()['bodyHtml'])->not->toContain('mail-sheet');
	});

	// The schema has no default for the field (it would be read into every
	// template saved before the field existed), so the form is what starts a
	// new template on the site's layout.
	it('starts on Site Settings Default in the admin form, and shows what an old one has', function (): void {
		($this->emailTemplate)('form-letter', '{{ body }}');
		$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('mailer');
		$forms = $this->c->get(TotalFormFactory::class);
		$new   = $forms->mailer();

		expect($new)->toMatch('~<option value="default"[^>]*selected[^>]*>\s*Site Settings Default~')
			->toMatch('~<option value="none"[^>]*>\s*None~')
			// Listed by name: the id, written as words.
			->toMatch('~<option value="email/form-letter"[^>]*>\s*Form Letter\s*<~')
			->not->toMatch('~<option value="none"[^>]*selected~');

		($this->template)('<h1>Hello</h1>', ['layout' => 'email/form-letter']);
		expect($forms->mailer('layout-notice'))->toMatch('~<option value="email/form-letter"[^>]*selected~');

		$this->c->get(ObjectUpdater::class)->updateObject('mailer', 'layout-notice', ['layout' => 'none'] + $this->c->get(MailerFetcher::class)->fetchMailer('layout-notice')->toArray());
		expect($forms->mailer('layout-notice'))->toMatch('~<option value="none"[^>]*selected~')->not->toMatch('~<option value="default"[^>]*selected~');
	});

	it('is put in the email template of Site Builder its Layout names', function (): void {
		($this->emailTemplate)('named', '<html><body><div class="mine">{{ body }}</div><small>{{ subject|e }}</small></body></html>');
		($this->template)('<h1>Hello {{ data.name|e }}</h1>', ['layout' => 'email/named']);
		$html = ($this->sendTemplate)()['bodyHtml'];

		expect($html)->toMatch('~<div class="mine">\s*<h1>Hello Jane</h1>\s*</div>~')->toContain('<small>News for Jane</small>')->not->toContain('mail-sheet');
	});

	it('follows the site when its Layout is Site Settings Default', function (): void {
		($this->emailTemplate)('site-brand', '<html><body><section class="brand">{{ body }}</section></body></html>');
		($this->set)(['layout' => 'email/site-brand']);
		($this->template)('<h1>Hello</h1>', ['layout' => 'default']);

		expect(($this->sendTemplate)()['bodyHtml'])->toMatch('~<section class="brand">\s*<h1>Hello</h1>\s*</section>~')->not->toContain('mail-sheet');
	});

	it('has the unsubscribe link of a bulk send in its footer', function (): void {
		($this->template)('<h1>Hello</h1>');

		expect(($this->sendTemplate)(['unsubscribeUrl' => 'https://shop.example/u/jane'])['bodyHtml'])
			->toMatch('~<td class="mail-footer"[^>]*>.*<a href="https://shop\.example/u/jane"[^>]*>Unsubscribe</a>\s*</td>~s');
	});

	it('leaves the text body as the template wrote it', function (): void {
		($this->template)('<h1>Hello</h1>', ['bodyText' => "Hello {{ data.name }}\n\nWelcome."]);

		expect(($this->sendTemplate)()['bodyText'])->toBe("Hello Jane\n\nWelcome.");
	});

	it('looks in the Bulk Send preview as it will in the inbox', function (): void {
		($this->template)('<h1>Hello {{ data.name|e }}</h1><p><a class="button" href="https://example.com">Read it</a></p>');
		// Any object can stand in for a recipient: here, the template itself.
		$preview = $this->c->get(BulkMailerService::class)->previewEmail('layout-notice', 'layout-notice', 'mailer');

		expect($preview->success)->toBeTrue($preview->message)
			->and($preview->data['html'])->toStartWith('<!doctype html>')->toContain('Hello Notice', 'class="mail-sheet"')
			->and(($this->style)($preview->data['html'], 'a class="button"'))->toContain('background: ' . EmailLayout::DEFAULT_ACCENT);
	});
});

describe('a mail an extension renders for a bulk send', function (): void {
	it('is put in the layout too', function (): void {
		$sent   = [];
		$sender = $this->createStub(EmailSender::class);
		$sender->method('send')->willReturnCallback(function (array $email) use (&$sent): OperationResult {
			$sent[] = $email;

			return OperationResult::success('sent');
		});
		$this->c->set(EmailSender::class, $sender);
		$message = new RenderedBulkMessage('kit:campaign:c1', '{{ contact.email }}', '{{ contact.name }}', 'Spring news', '<h1>Hi {{ contact.name|e }}</h1>', 'Hi {{ contact.name }}');

		$result = $this->c->get(EmailService::class)->sendRendered($message, ['contact' => ['email' => 'ann@example.com', 'name' => 'Ann'], 'unsubscribeUrl' => 'https://kit.test/u/ann']);

		expect($result->success)->toBeTrue($result->message)
			->and($sent[0]['bodyHtml'])->toContain('<title>Spring news</title>', 'Hi Ann', 'class="mail-sheet"', 'href="https://kit.test/u/ann"')
			->and($sent[0]['bodyText'])->toBe('Hi Ann');
	});
});

describe('the account mails', function (): void {
	// $link is the address as the mail carries it, written as a pattern.
	it('are fragments the layout dresses', function (string $template, array $vars, string $title, string $link): void {
		$body = $this->c->get(TwigEngine::class)->render("email/{$template}.twig", ['name' => 'Sam <script>'] + $vars);
		$html = $this->c->get(EmailSender::class)->prepare(['subject' => 'Subject', 'bodyHtml' => $body])['bodyHtml'];

		expect(EmailLayout::isFullPage($body))->toBeFalse()
			->and($body)->toContain("<h1>{$title}</h1>", 'Sam &lt;script&gt;')->not->toContain('<script>', '<style')
			->and(substr_count($html, 'class="mail-sheet"'))->toBe(1)
			->and(($this->style)($html, 'a class="button" href="' . $link . '"'))->toContain('background: ' . EmailLayout::DEFAULT_ACCENT);
	})->with([
		'verify'  => ['verify-email', ['verifyUrl' => 'https://site.test/v?a=1&b=2', 'expiryMinutes' => 1440], 'Verify your email', 'https://site.test/v\?a=1&amp;b=2'],
		'reset'   => ['password-reset', ['resetUrl' => 'https://site.test/r/tok', 'expiryMinutes' => 30], 'Reset your password', 'https://site.test/r/tok'],
		'changed' => ['password-changed', ['forgotPasswordUrl' => 'https://site.test/forgot'], 'Your password was changed', 'https://site.test/forgot'],
		'confirm' => ['confirm-email-change', ['confirmUrl' => 'https://site.test/c/tok', 'expiryMinutes' => 60, 'newEmail' => 'new@site.test', 'currentEmail' => 'old@site.test'], 'Confirm your new email', 'https://site.test/c/tok'],
		'notice'  => ['email-change-notice', ['cancelUrl' => 'https://site.test/x/tok', 'expiryMinutes' => 60, 'newEmail' => 'new@site.test', 'currentEmail' => 'old@site.test'], 'Your email address is being changed', 'https://site.test/x/tok'],
	]);

	it('say how long the link works, in hours when they are whole', function (): void {
		$twig = $this->c->get(TwigEngine::class);

		expect($twig->render('email/verify-email.twig', ['name' => '', 'verifyUrl' => 'https://site.test/v', 'expiryMinutes' => 1440]))->toContain('This link works for 24 hours.', '<p>Hello,</p>')
			->and($twig->render('email/password-reset.twig', ['name' => '', 'resetUrl' => 'https://site.test/r', 'expiryMinutes' => 60]))->toContain('This link works for 1 hour.')
			->and($twig->render('email/password-reset.twig', ['name' => '', 'resetUrl' => 'https://site.test/r', 'expiryMinutes' => 45]))->toContain('This link works for 45 minutes.');
	});
});

/*
 * With Inky 2 the whole page goes to Inky: Twig puts the body in the
 * layout, and Inky makes its tags into tables, gives the components their
 * look and writes every style onto the tags. Inky 2 here is a stand-in that
 * marks what it was given: core does not require the package (the engine's
 * side is in InkyRendererTest).
 */
describe('a mail built by Inky 2', function (): void {
	beforeEach(function (): void {
		$this->inky2 = new class extends Inky2 {
			/** @var list<array{html: string, variables: array<string,string>, fragment: bool}> */
			public array $builds = [];

			public ?\Throwable $fails = null;

			public function __construct()
			{
			}

			public function installed(): bool
			{
				return true;
			}

			public function whyUnavailable(): ?string
			{
				return null;
			}

			public function version(): string
			{
				return '2.0.0-test';
			}

			/** @var list<string> */
			public array $transformed = [];

			public function transform(string $html): string
			{
				$this->transformed[] = $html;

				return '<!-- markup only -->' . $html;
			}

			public function build(string $html, array $variables = [], bool $fragment = false): string
			{
				$this->builds[] = ['html' => $html, 'variables' => $variables, 'fragment' => $fragment];

				return $this->fails !== null ? throw $this->fails : '<!-- built -->' . $html;
			}
		};
		$this->c->set(Inky2::class, $this->inky2);
	});

	it('is the layout and the body as one page, which Inky finishes', function (): void {
		$html = ($this->layout)()->compose('<p>Before</p><callout>Note</callout>', 'default', ['subject' => 'Hello']);

		expect($this->inky2->builds)->toHaveCount(1)
			->and($this->inky2->builds[0]['fragment'])->toBeFalse()
			->and($this->inky2->builds[0]['html'])->toStartWith('<!DOCTYPE html>')->toContain('class="mail-sheet"', '<title>Hello</title>', '<p>Before</p><callout>Note</callout>', '.mail-sheet p {')
			->and($html)->toBe('<!-- built -->' . $this->inky2->builds[0]['html'])
			->and($html)->not->toContain('markup only');
	});

	// Inky writes the styles onto the tags, the layout's with its own: the
	// page is not gone over a second time here.
	it('leaves the writing of styles onto the tags to Inky', function (): void {
		$html = ($this->layout)()->compose(SHELL_BODY, 'default');

		expect($html)->toContain('<h1>Thank you</h1>')->not->toContain('<h1 style=');
	});

	it('lets a layout use Inky\'s tags, since Inky sees the layout too', function (): void {
		($this->emailTemplate)('grid', '<html><head></head><body><container><row><columns>{{ body|raw }}</columns></row></container></body></html>');
		($this->layout)()->compose('<p>Hi</p>', 'email/grid');

		expect($this->inky2->builds[0]['html'])->toContain('<container><row><columns><p>Hi</p></columns></row></container>');
	});

	// A password reset, and mail an extension sends: no mailer template, the same page.
	it('builds a mail sent from PHP the same way', function (): void {
		$html = ($this->layout)()->apply(SHELL_BODY);

		expect($html)->toStartWith('<!-- built --><!DOCTYPE html>')
			->and($this->inky2->builds[0]['html'])->toContain('class="mail-sheet"', SHELL_BODY);
	});

	it('gives Inky the accent color, and the text color that reads on it', function (string $accent, string $text): void {
		($this->set)(['layoutAccent' => $accent]);
		($this->layout)()->compose('<button href="#">Go</button>', 'default');

		expect($this->inky2->builds[0]['variables'])->toBe(['primary-color' => $accent, 'button-color' => $text, 'dark-mode' => 'false']);
	})->with([
		'a dark accent'  => ['#14532d', '#ffffff'],
		'a light accent' => ['#fde047', '#1c1917'],
	]);

	// The Default layout stays light for a reader in dark mode. Inky's dark
	// callout would be a dark box on its white sheet.
	it('keeps Inky\'s dark mode for a layout with dark rules of its own', function (): void {
		($this->emailTemplate)('dusk', '<html><head><style>@media (prefers-color-scheme: dark){.page{background:#111}}</style></head><body class="page">{{ body|raw }}</body></html>');
		($this->layout)()->compose('<callout>Note</callout>', 'email/dusk');
		($this->layout)()->compose('<callout>Note</callout>', 'default');

		expect($this->inky2->builds[0]['variables'])->not->toHaveKey('dark-mode')
			->and($this->inky2->builds[1]['variables']['dark-mode'])->toBe('false');
	});

	// mailer.inkyVariables: any theme variable of Inky's, set in tcms.php.
	it('adds the site\'s own Inky variables, which win over core\'s', function (): void {
		($this->set)(['layoutAccent' => '#14532d', 'inkyVariables' => ['button-radius' => '8px', 'button-color' => ' #fefce8 ', 'dark-mode' => 'true', 'global-margin' => 12, 'empty' => ' ', 'list' => ['no'], 7 => 'no name']]);
		($this->layout)()->compose('<button href="#">Go</button>', 'default');

		expect($this->inky2->builds[0]['variables'])->toBe(['primary-color' => '#14532d', 'button-color' => '#fefce8', 'dark-mode' => 'true', 'button-radius' => '8px', 'global-margin' => '12']);
	});

	it('builds a fragment sent with no layout as a part of a mail, without dark mode', function (): void {
		$html = ($this->layout)()->compose('<callout>Note</callout>', 'none');

		expect($html)->toBe('<!-- built --><callout>Note</callout>')
			->and($this->inky2->builds[0]['fragment'])->toBeTrue()
			->and($this->inky2->builds[0]['variables']['dark-mode'])->toBe('false');
	});

	// A page is its author's design: Inky's tags become tables, and the look is theirs.
	it('leaves a body that is a page to its author: markup only', function (): void {
		$html = ($this->layout)()->compose('<html><body><callout>Note</callout></body></html>', 'default');

		expect($html)->toBe('<!-- markup only --><html><body><callout>Note</callout></body></html>')
			->and($this->inky2->builds)->toBe([]);
	});

	it('goes on to the Default layout when the chosen one cannot be rendered', function (): void {
		($this->emailTemplate)('broken', '<html><body>{{ body|raw }}{% endif %}</body></html>');
		$html = ($this->layout)()->compose(SHELL_BODY, 'email/broken');

		expect($html)->toStartWith('<!-- built -->')->toContain('class="mail-sheet"');
	});

	// Inky makes the tags of the page into tables and adds no styles, and
	// the styles are written onto the tags here.
	it('is still sent in its layout when Inky 2 cannot build it', function (): void {
		$this->inky2->fails = new \RuntimeException("The stylesheet has no variable 'nope'.");
		$html               = ($this->layout)()->compose('<p>Before</p><callout>Note</callout>', 'default');

		expect($html)->toContain('class="mail-sheet"', '<callout>Note</callout>')->not->toContain('<!-- built -->')
			->and(($this->style)($html, 'p'))->toContain('margin: 0 0 16px')
			->and($this->inky2->builds)->toHaveCount(1)
			->and($this->inky2->transformed)->toHaveCount(1)
			->and($this->inky2->transformed[0])->toContain('class="mail-sheet"', '<callout>Note</callout>');
	});

	it('sends a fragment with no layout as tables only when Inky 2 cannot build it', function (): void {
		$this->inky2->fails = new \RuntimeException('no');

		expect(($this->layout)()->compose('<callout>Note</callout>', 'none'))->toBe('<!-- markup only --><callout>Note</callout>');
	});

});

/*
 * Core has no Inky of its own. On a site without Inky 2 a body is HTML:
 * it goes in its layout as it is written, and the styles are written onto
 * the tags here. (The file's other tests run on such a site.)
 */
describe('a mail on a site without Inky 2', function (): void {
	it('is sent in its layout, with an Inky tag left as it is written', function (): void {
		$html = ($this->layout)()->compose('<p>Before</p><callout>Note</callout>', 'default');

		expect($html)->toContain('class="mail-sheet"', '<callout>Note</callout>')
			->and(($this->style)($html, 'p'))->toContain('margin: 0 0 16px');
	});

	it('sends a fragment with no layout exactly as written', function (): void {
		expect(($this->layout)()->compose('<p>Caf&eacute; &amp; bar</p>', 'none'))->toBe('<p>Caf&eacute; &amp; bar</p>');
	});

	it('sends a body that is a page exactly as written', function (): void {
		$page = '<!DOCTYPE html><html><head><style>.mine{color:#123456}</style></head><body><p class="mine">Hi</p></body></html>';

		expect(($this->layout)()->compose($page, 'default'))->toBe($page);
	});
});

/*
 * The Default layout and Inky's own styles are the rules of one page, so
 * each can undo the other. These run only where foundation/inky is
 * installed and can run: core does not require the package.
 */
describe('the Default layout, built by the real Inky 2', function (): void {
	beforeEach(function (): void {
		($this->set)(['layoutAccent' => '#14532d']);
		$this->c->set(Inky2::class, new Inky2());
		if (!$this->c->get(InkyRenderer::class)->runs()) {
			$this->markTestSkipped('Inky 2 does not run here.');
		}
		/** The style Inky wrote on the first tag matching the pattern, without its spaces. */
		$this->written = function (string $html, string $pattern): string {
			preg_match('~<' . $pattern . '[^>]*\sstyle="([^"]*)"~i', $html, $found);

			return str_replace(' ', '', $found[1] ?? '');
		};
	});

	it('keeps the look of the layout, and turns Inky\'s tags into tables', function (): void {
		$html = ($this->layout)()->compose('<h1>Thank you</h1><p>Hi</p><callout>Note</callout><divider></divider>', 'default', ['subject' => 'Hello']);

		expect($html)->toContain('<title>Hello</title>', 'class="mail-sheet"', '<!--[if mso]>')
			->not->toContain('<callout', '<divider', 'prefers-color-scheme')
			->and(($this->written)($html, 'h1'))->toContain('font-size:25px')
			->and(($this->written)($html, 'table[^>]*class="callout"'))->not->toBe('');
	});

	// Inky's styles for a bare td (no padding, left aligned) would take the
	// padding and the right-aligned amounts off a receipt.
	it('leaves a table the author wrote to the layout', function (): void {
		$html = ($this->layout)()->compose('<callout>Thanks</callout><table class="details"><tr><td>Edition</td><td>Pro</td></tr></table>', 'default');

		expect(($this->written)($html, 'td[^>]*>\s*Edition'))->toBe('')
			->and($html)->toMatch('~<td style="[^"]*padding:\s?10px 0[^"]*">\s*Edition~')
			->toMatch('~<td style="[^"]*text-align:\s?right[^"]*">\s*Pro~');
	});

	it('gives Inky\'s button the accent and the layout\'s shape, and leaves another color alone', function (): void {
		$html = ($this->layout)()->compose('<button href="https://example.com/a">Go</button><button class="secondary" href="https://example.com/b">Later</button>', 'default');
		preg_match_all('~<td style="([^"]*)">\s*<a href="https://example\.com/(a|b)" style="([^"]*)"~', $html, $found, PREG_SET_ORDER);
		$cell = fn (int $i): string => str_replace(' ', '', $found[$i][1] ?? '');
		$link = fn (int $i): string => str_replace(' ', '', $found[$i][3] ?? '');

		expect($found)->toHaveCount(2)
			->and($cell(0))->toContain('background:#14532d', 'border-radius:8px')
			->and($link(0))->toContain('color:#ffffff', 'padding:12px22px')
			->and($cell(1))->toContain('border-radius:8px')->not->toContain('#14532d')
			->and($link(1))->toContain('padding:12px22px');
	});

	it('styles a fragment sent with no layout, as a part of a mail', function (): void {
		$html = ($this->layout)()->compose('<p>Hi</p><callout>Note</callout>', 'none');

		expect($html)->not->toContain('<html', '<callout', 'prefers-color-scheme')
			->and(($this->written)($html, 'table[^>]*class="callout"'))->not->toBe('');
	});
});
