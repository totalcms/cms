<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\TotalFormFactory;
use TotalCMS\Domain\Builder\Service\BuilderPreviewService;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Mailer\Data\InkyBuild;
use TotalCMS\Domain\Mailer\Data\RenderedBulkMessage;
use TotalCMS\Domain\Mailer\Service\BulkMailerService;
use TotalCMS\Domain\Mailer\Service\EmailLayout;
use TotalCMS\Domain\Mailer\Service\EmailSender;
use TotalCMS\Domain\Mailer\Service\EmailService;
use TotalCMS\Domain\Mailer\Service\EmailTheme;
use TotalCMS\Domain\Mailer\Service\Inky2;
use TotalCMS\Domain\Mailer\Service\InkyRenderer;
use TotalCMS\Domain\Mailer\Service\MailerFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Seo\Data\SeoSettings;
use TotalCMS\Domain\Seo\Service\SeoSettingsLoader;
use TotalCMS\Domain\Translation\TranslationService;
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
	/**
	 * Save the site's email theme. It has one name, and a test process
	 * compiles a template once, so the file is the same line in every test:
	 * it renders the Sass kept in a setting, as a template of its own.
	 */
	$this->siteTheme = function (string $sass): void {
		($this->emailTemplate)('theme', "{{ include(template_from_string(cms.config('mailer', 'themeInTest'))) }}");
		($this->set)(['themeInTest' => $sass]);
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
			->and(($this->layout)()->apply(SHELL_BODY))->toContain('class="card mail-sheet"');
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
			'{{ footer|join(" / ")|e }}', '{{ unsubscribeUrl|e }}', '{{ preheader|e }}', '{{ footerNote }}',
		]) . '</p><div id="body">{{ body }}</div></body></html>');
		($this->set)(['layoutAccent' => '#1e3a8a', 'layoutShowName' => false, 'layoutFooter' => "Line <one>\nLine two"]);

		$html = ($this->layout)()->apply('<p>Body</p>', 'email/vars', ['subject' => 'Hi <you>', 'preheader' => 'Fish & chips', 'footerNote' => 'Why <b>you</b> get this', 'unsubscribeUrl' => 'https://shop.example/u?a=1&b=2']);

		expect($html)->toContain('<p id="vars">Hi &lt;you&gt;|Larkspur &amp; Co|no name|[]|#1e3a8a|#ffffff|', '<div id="body"><p>Body</p></div>')
			->toMatch('~\|#[0-9a-f]{6}\|Line &lt;one&gt; / Line two\|https://shop\.example/u\?a=1&amp;b=2\|Fish &amp; chips\|Why <b>you</b> get this</p>~');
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

		expect($html)->toContain('class="card mail-sheet"');

		($this->set)(['layout' => 'email/plain']);
		$html = ($this->layout)()->apply('<html><head><style>.mine{color:#654321}</style></head><body><p class="mine">Hi</p></body></html>', true);

		expect(($this->style)($html, 'p class="mine"'))->toContain('color: #654321')
			->and(substr_count($html, '<body'))->toBe(1);
	});

	it('gives way to the Default layout when it cannot be rendered', function (string $broken): void {
		($this->emailTemplate)('broken', $broken);
		$html = ($this->layout)()->apply(SHELL_BODY, 'email/broken');

		expect($html)->toContain('class="card mail-sheet"', 'Your order is on its way.')->not->toContain('cms-twig-error', 'Error rendering');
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

		expect(($this->layout)()->apply(SHELL_BODY, 'email/empty'))->toContain('class="card mail-sheet"', 'Your order is on its way.');
	});

	it('can be a copy of the Default layout, which then renders the same', function (): void {
		($this->emailTemplate)('copy', EmailLayout::builtInSource());

		expect(EmailLayout::builtInSource())->toContain('<td class="card-body">', '{{ body }}')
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
			->and($sample)->toHaveKeys(['subject', 'preheader', 'footerNote', 'siteName', 'showName', 'logo', 'accent', 'accentText', 'accentTint', 'footer', 'unsubscribeUrl']);

		$preview = $this->c->get(BuilderPreviewService::class)->render('email/letter.twig', '<main>{{ siteName|e }}: {{ body }}</main>', '', '');

		expect($preview)->toContain('<main>Larkspur &amp; Co: ', 'Thanks for your order')->not->toContain('Preview error');
	});
});

describe('the look', function (): void {
	it('writes the styles onto the tags, where every mail client reads them', function (): void {
		$html = ($this->layout)()->apply(SHELL_BODY);

		expect(($this->style)($html, 'h1'))->toContain('font-size: 25px')
			->and(($this->style)($html, 'p'))->toContain('line-height: 1.6')
			// The page is grey, the sheet white with a hairline border.
			->and($html)->toContain('#f4f3f1')->toContain('border: 1px solid #e7e5e4');
	});

	// The page says what language it is in: the one Total CMS's own text is
	// written in for this send. That is the site's, or the one a queued mail
	// names for its reader, as Commerce does with the language of an order.
	it('names the language of the send on the page', function (): void {
		$translator = $this->c->get(TranslationService::class);
		$site       = str_replace('_', '-', $translator->getLocale());

		expect(($this->layout)()->apply(SHELL_BODY))->toContain('<html lang="' . $site . '">')
			->and($translator->inLocale('es', fn (): string => ($this->layout)()->apply(SHELL_BODY)))->toContain('<html lang="es">')
			->and(EmailLayout::builtInSource(true))->toContain('<html lang="{{ cms.locale.translatorLocale()')
			->and(EmailLayout::builtInSource())->toContain('<html lang="{{ cms.locale.translatorLocale()');
	});

	// As Inky builds it: the column is 600px wide, and a rule in the style
	// block makes it as wide as a narrow window.
	it('is 600px wide, and narrower on a phone', function (): void {
		$html = ($this->layout)()->apply(SHELL_BODY);

		expect(($this->style)($html, 'table role="presentation" class="container float-center"'))->toContain('width: 600px')
			->and($html)->toMatch('~@media only screen and \(max-width: 620px\) \{.*table\.body \.container \{\s*width: 95% !important;~s')
			->not->toContain('<!--[if mso]>');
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

	it('styles detail rows, with a rule under each and a bold total', function (): void {
		$html = ($this->layout)()->apply('<table class="details"><tr><td>Edition</td><td>Pro</td></tr><tr class="total"><td>Total</td><td>$225.00</td></tr></table>');

		expect(($this->style)($html, 'table class="details"'))->toContain('width: 100%')->toContain('border-collapse: collapse')
			->and($html)
			->toMatch('~<td style="[^"]*padding: 10px 0[^"]*border-bottom: 1px solid #e7e5e4[^"]*">Edition</td>~')
			->toMatch('~<td style="[^"]*text-align: right[^"]*">Pro</td>~')
			->toMatch('~<td style="[^"]*font-weight: bold[^"]*">Total</td>~');
	});

	// As Inky 2 does in the layout it builds. A cell grows to hold its longest
	// word, so a long link or key made the whole mail wider than the window.
	it('breaks a long word, keeps the words of detail rows whole and leaves an image its width', function (): void {
		$html = ($this->layout)()->apply('<table class="details"><tr><td>Edition</td><td>Pro</td></tr></table><img src="https://site.test/a.png" width="40" alt="">');

		expect(($this->style)($html, 'td class="container-inner"'))->toContain('word-break: break-word')
			->and(($this->style)($html, 'table class="details"'))->toContain('word-break: normal')
			->and(($this->style)($html, 'img src="https://site.test/a.png"'))->toContain('max-width: 100%')->not->toContain('width: auto');
	});

	// A mail Inky 2 cannot build is sent in this layout with Inky's tags made
	// into bare tables. The email theme, which only Inky 2 reads, is not
	// there, so its button and its data table get the look of a.button and
	// table.details: such a mail is not a bare link and a table without rules.
	it('styles the tables Inky leaves of a button and a data table', function (): void {
		$html = ($this->layout)()->apply('<table class="button"><tbody><tr><td><table><tbody><tr><td><a href="https://example.com/a">Go</a></td></tr></tbody></table></td></tr></tbody></table>'
			. '<table class="data-table"><tbody><tr><td>Edition</td><td class="text-right">Pro</td></tr><tr><th>Total</th><th class="text-right">$225.00</th></tr></tbody></table>');

		expect(($this->style)($html, 'a href="https://example.com/a"'))->toContain('display: inline-block', 'padding: 12px 22px', 'border-radius: 8px', 'background: #2563eb', 'color: #ffffff', 'text-decoration: none')
			->and(($this->style)($html, 'table class="button"'))->toContain('margin: 0 0 16px')
			->and(($this->style)($html, 'table class="data-table"'))->toContain('width: 100%', 'word-break: normal')
			->and($html)
			->toMatch('~<td style="[^"]*padding: 10px 0[^"]*border-bottom: 1px solid #e7e5e4[^"]*">Edition</td>~')
			->toMatch('~<td class="text-right" style="[^"]*text-align: right[^"]*">Pro</td>~')
			->toMatch('~<th style="[^"]*font-weight: bold[^"]*">Total</th>~');
	});

	it('puts a code on a tint of the accent', function (): void {
		($this->set)(['layoutAccent' => '#F97318']);
		$style = ($this->style)(($this->layout)()->apply('<p class="code">TCMS-7F2A-91C4</p>'), 'p class="code"');

		expect($style)->toContain('monospace', 'border-radius: 8px')->not->toContain('border-left')
			->toMatch('~background: #f[0-9a-f]{5}~');
	});

	it('makes a note small and muted', function (): void {
		expect(($this->style)(($this->layout)()->apply('<p class="note">This link works for a day.</p>'), 'p class="note"'))->toContain('color: #78716c');
	});

	// What Inky's own stylesheet gives every table: no space of the browser's
	// in a cell, the text at the top left, and the font, which Outlook does
	// not pass down into a table. No border and no background.
	it('gives a plain table the base Inky gives it, and no look', function (): void {
		$html = ($this->layout)()->apply('<table class="row"><tbody><tr><th class="columns">x</th></tr></tbody></table>');

		expect(($this->style)($html, 'th class="columns"'))->toContain('padding: 0', 'vertical-align: top', 'text-align: left', 'font-family:')->not->toContain('border:', 'border-bottom', 'background')
			->and(($this->style)($html, 'table class="row"'))->toContain('border-collapse: collapse')->not->toContain('width', 'border:', 'background');
	});

	// The theme is Sass, for Inky 2. A mail it did not build has none of it:
	// not core's, not the site's, not a block of its layout.
	it('is sent without any Sass', function (): void {
		($this->siteTheme)('$button-radius: 2px;');
		($this->emailTemplate)('sassy', '<html><head><style type="text/scss">$primary-color: #7c2d12;</style><style>.page{margin:0}</style></head><body class="page">{{ body|raw }}</body></html>');
		$layout = ($this->layout)();

		foreach ([$layout->apply(SHELL_BODY), $layout->apply(SHELL_BODY, 'email/sassy'), $layout->compose(SHELL_BODY, 'none')] as $html) {
			expect($html)->toContain('Your order is on its way.')->not->toContain('text/scss')->not->toContain('$primary-color')->not->toContain('$button-radius');
		}
		expect($layout->takeBuildNotes())->toBe([]);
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

		expect(($this->layout)()->apply(SHELL_BODY))->toMatch('~<img src="https://site\.test/logo\.png" class="mail-logo" width="108" height="36" style="[^"]*width: 108px; height: 36px;~');
	});

	it('takes the size of the Icon when the Icon is the logo', function (): void {
		($this->seoImages)(['icon' => 'https://site.test/icon.png'], null, ['organizationLogo' => ['width' => 600, 'height' => 200], 'icon' => ['width' => 512, 'height' => 512]]);

		expect(($this->layout)()->apply(SHELL_BODY))->toContain('<img src="https://site.test/icon.png" class="mail-logo" width="36" height="36"');
	});

	it('says only the height when the size is not known', function (): void {
		($this->seoImages)(['organizationLogo' => 'https://site.test/logo.png']);

		expect(($this->layout)()->apply(SHELL_BODY))->toMatch('~<img src="https://site\.test/logo\.png" class="mail-logo" height="36"~')->not->toMatch('~<img[^>]* width="~');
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

		expect(($this->layout)()->apply(SHELL_BODY))->toContain('class="card mail-sheet"', 'Larkspur &amp; Co')->not->toContain('<img');
	});

	it('is left out when its address is not one a mail client loads', function (string $address): void {
		($this->seoImages)(['organizationLogo' => $address]);

		expect(($this->layout)()->apply(SHELL_BODY))->not->toContain('<img');
	})->with(['javascript:alert(1)', 'data:image/png;base64,AAAA', '/imageworks/logo.png']);
});

describe('the footer', function (): void {
	it('is the site name on a site that has set nothing', function (): void {
		expect(($this->layout)()->apply(SHELL_BODY))->toMatch('~<p class="small"[^>]*>\s*Larkspur &amp; Co<br>\s*</p>~');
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

		expect($html)->toMatch('~Larkspur &lt;Roastery&gt;<br>\s*12 Mill Lane<br>~')->not->toContain('Ignored LLC');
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
			->and($sender->prepare(['bodyHtml' => SHELL_BODY, 'layout' => 'default'])['bodyHtml'])->toContain('class="card mail-sheet"');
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

	it('hands the preheader on to the layout', function (): void {
		$email = $this->c->get(EmailSender::class)->prepare(['bodyHtml' => SHELL_BODY, 'preheader' => 'One step left.']);

		expect($email['bodyHtml'])->toMatch('~<div class="preheader" style="[^"]*display: none[^"]*">One step left\.</div>~');
	});
});

/*
 * The footer note is one mail's own line for under the sheet, such as why
 * the reader gets the mail. A mail is handed one (a mailer template's
 * Footer Note field, or the sender's `footerNote`), and the layout prints
 * it above the site's footer lines. It is HTML, as the body is: the line
 * usually links to where the mail is turned off.
 */
describe('the footer note', function (): void {
	it('is under the sheet, above the site\'s footer lines, with its link kept', function (): void {
		$html = ($this->layout)()->apply(SHELL_BODY, null, ['subject' => 'Hello', 'footerNote' => 'Turn these off in <a href="https://shop.example/profile">your profile</a>.']);

		$note = strpos($html, 'Turn these off in');
		expect($html)->toMatch('~<p class="small"[^>]*>Turn these off in <a href="https://shop\.example/profile"[^>]*>your profile</a>\.</p>~')
			->and($note)->toBeGreaterThan(strpos($html, 'Body'))
			->and($note)->toBeLessThan(strpos($html, 'Larkspur &amp; Co', $note));
	});

	it('is not there for a mail that has none', function (): void {
		$with    = ($this->layout)()->apply(SHELL_BODY, null, ['subject' => 'Hello', 'footerNote' => 'A note.']);
		$without = ($this->layout)()->apply(SHELL_BODY, null, ['subject' => 'Hello']);

		expect(substr_count($with, 'class="small"'))->toBe(substr_count($without, 'class="small"') + 1);
	});

	it('is a mailer template\'s Footer Note, with its Twig rendered', function (): void {
		($this->template)('<h1>Hello</h1>', ['footerNote' => ' You get these because {{ data.name }} asked. ']);

		expect(($this->sendTemplate)()['bodyHtml'])->toMatch('~<p class="small"[^>]*>You get these because Jane asked\.</p>~');
	});

	it('is left out of a mail whose template has no layout', function (): void {
		($this->template)('<h1>Hello</h1>', ['footerNote' => 'A note.', 'layout' => 'none']);

		expect(($this->sendTemplate)()['bodyHtml'])->not->toContain('A note.');
	});

	it('is the sender\'s footerNote, for mail an extension sends', function (): void {
		$email = $this->c->get(EmailSender::class)->prepare(['bodyHtml' => SHELL_BODY, 'footerNote' => 'Sent by the bookings extension.']);

		expect($email['bodyHtml'])->toContain('Sent by the bookings extension.');
	});

	it('keeps the layout from printing a second unsubscribe link when the note has it', function (): void {
		$url  = 'https://shop.example/u/1';
		$html = ($this->layout)()->apply(SHELL_BODY, null, ['subject' => 'Hello', 'unsubscribeUrl' => $url, 'footerNote' => '<a href="' . $url . '">Stop these emails</a>']);

		expect(substr_count($html, $url))->toBe(1);
	});
});

/*
 * The preheader is the line an inbox shows after the subject. A mail is
 * handed one (a mailer template's Preheader field, or the sender's
 * `preheader`), and the layout prints it: hidden, and first in the body.
 */
describe('the preheader', function (): void {
	it('is first in the body and hidden, with a block after it that fills the rest of the line', function (): void {
		$html = ($this->layout)()->apply(SHELL_BODY, null, ['subject' => 'Hello', 'preheader' => 'Fish & chips <today>']);

		expect($html)->toMatch('~<body[^>]*>\s*<div class="preheader" style="([^"]*)">Fish &amp; chips &lt;today&gt;</div>\s*<div class="preheader" style="[^"]*">[^<]+</div>\s*<table role="presentation" class="body"~')
			->and(($this->style)($html, 'div class="preheader"'))->toContain('display: none', 'max-height: 0', 'overflow: hidden', 'opacity: 0', 'mso-hide: all');
	});

	it('is not there for a mail that has none', function (): void {
		expect(($this->layout)()->apply(SHELL_BODY, null, ['subject' => 'Hello']))->not->toContain('class="preheader"');
	});

	it('is a mailer template\'s Preheader, with its Twig rendered', function (): void {
		($this->template)('<h1>Hello {{ data.name|e }}</h1>', ['preheader' => ' A note for {{ data.name }}. ']);

		expect(($this->sendTemplate)()['bodyHtml'])->toMatch('~<div class="preheader" style="[^"]*">A note for Jane\.</div>~');
	});

	it('is left out of a mail whose template has none, or has no layout', function (?string $preheader, string $layout): void {
		($this->template)('<h1>Hello</h1>', ['preheader' => $preheader, 'layout' => $layout]);

		expect(($this->sendTemplate)()['bodyHtml'])->not->toContain('preheader', 'A note');
	})->with([
		'no preheader' => [null, 'default'],
		'no layout'    => ['A note.', 'none'],
	]);
});

describe('a mail sent from a template', function (): void {
	it('is put in the layout, once', function (): void {
		($this->template)('<h1>Hello {{ data.name|e }}</h1><p>Welcome.</p>');
		$email = ($this->sendTemplate)();

		expect($email['bodyHtml'])->toStartWith('<!doctype html>')
			->toContain('<title>News for Jane</title>', 'Hello Jane', 'Larkspur &amp; Co')
			->and(substr_count($email['bodyHtml'], '<body'))->toBe(1)
			->and(substr_count($email['bodyHtml'], 'class="card mail-sheet"'))->toBe(1)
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

			public function build(string $html, array $variables = [], bool $fragment = false): InkyBuild
			{
				return new InkyBuild(str_replace(['<row>', '</row>'], ['<table class="row"><tr>', '</tr></table>'], $html));
			}
		});
		($this->template)('<row><columns><p>Hi {{ data.name|e }}</p></columns></row>');
		$html = ($this->sendTemplate)()['bodyHtml'];

		expect($html)->toContain('<card class="mail-sheet">', 'Hi Jane')->toMatch('~<table[^>]*class="row"~')
			->not->toContain('<row>')
			->and(substr_count($html, '<card class="mail-sheet">'))->toBe(1);
	});

	it('keeps its Inky tags as written on a site without Inky 2', function (): void {
		($this->template)('<row><columns><p>Hi {{ data.name|e }}</p></columns></row>');
		$html = ($this->sendTemplate)()['bodyHtml'];

		expect($html)->toContain('class="card mail-sheet"', 'Hi Jane', '<row>', '<columns>');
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
			->toMatch('~<p class="small"[^>]*>.*<a href="https://shop\.example/u/jane"[^>]*>Unsubscribe</a>\s*</p>~s');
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
			->and($preview->data['html'])->toStartWith('<!doctype html>')->toContain('Hello Notice', 'class="card mail-sheet"')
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
			->and($sent[0]['bodyHtml'])->toContain('<title>Spring news</title>', 'Hi Ann', 'class="card mail-sheet"', 'href="https://kit.test/u/ann"')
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
			->and(substr_count($html, 'class="card mail-sheet"'))->toBe(1)
			->and(($this->style)($html, 'a class="button" href="' . $link . '"'))->toContain('background: ' . EmailLayout::DEFAULT_ACCENT);
	})->with([
		'verify'  => ['verify-email', ['verifyUrl' => 'https://site.test/v?a=1&b=2', 'expiryMinutes' => 1440], 'Verify your email', 'https://site.test/v\?a=1&amp;b=2'],
		'reset'   => ['password-reset', ['resetUrl' => 'https://site.test/r/tok', 'expiryMinutes' => 30], 'Reset your password', 'https://site.test/r/tok'],
		'changed' => ['password-changed', ['forgotPasswordUrl' => 'https://site.test/forgot'], 'Your password was changed', 'https://site.test/forgot'],
		'confirm' => ['confirm-email-change', ['confirmUrl' => 'https://site.test/c/tok', 'expiryMinutes' => 60, 'newEmail' => 'new@site.test', 'currentEmail' => 'old@site.test'], 'Confirm your new email', 'https://site.test/c/tok'],
		'notice'  => ['email-change-notice', ['cancelUrl' => 'https://site.test/x/tok', 'expiryMinutes' => 60, 'newEmail' => 'new@site.test', 'currentEmail' => 'old@site.test'], 'Your email address is being changed', 'https://site.test/x/tok'],
	]);

	// A body is rendered with `inky`: whether Inky 2 builds the mail. Where it
	// does, the button is Inky's, whose look is the email theme; where it
	// does not, it is a link with the class button. The notes are p.small,
	// which both Default layouts style.
	it('write Inky\'s button where Inky 2 builds the mail, and a link with the class button elsewhere', function (string $template, array $vars): void {
		$twig = $this->c->get(TwigEngine::class);
		$with = $twig->render("email/{$template}.twig", ['name' => 'Sam', 'inky' => true] + $vars);
		$html = $twig->render("email/{$template}.twig", ['name' => 'Sam', 'inky' => false] + $vars);

		expect($with)->toMatch('~<button href="https[^"]+">[^<]+</button>~')->not->toContain('class="button"')
			->and($html)->toMatch('~<p><a class="button" href="https[^"]+">[^<]+</a></p>~')->not->toContain('<button')
			->and($twig->render("email/{$template}.twig", ['name' => 'Sam'] + $vars))->toBe($html)
			->and($with)->toContain('<p class="small">')->not->toContain('class="note"');
	})->with([
		'verify'  => ['verify-email', ['verifyUrl' => 'https://site.test/v', 'expiryMinutes' => 1440]],
		'reset'   => ['password-reset', ['resetUrl' => 'https://site.test/r/tok', 'expiryMinutes' => 30]],
		'changed' => ['password-changed', ['forgotPasswordUrl' => 'https://site.test/forgot']],
		'confirm' => ['confirm-email-change', ['confirmUrl' => 'https://site.test/c/tok', 'expiryMinutes' => 60, 'newEmail' => 'new@site.test', 'currentEmail' => 'old@site.test']],
		'notice'  => ['email-change-notice', ['cancelUrl' => 'https://site.test/x/tok', 'expiryMinutes' => 60, 'newEmail' => 'new@site.test', 'currentEmail' => 'old@site.test']],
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

			/** A build fails only for a page that has this in it: where the mistake is. */
			public ?string $failsOn = null;

			/** @var list<string> what Inky warns of in a build that works */
			public array $warns = [];

			public function build(string $html, array $variables = [], bool $fragment = false): InkyBuild
			{
				$this->builds[] = ['html' => $html, 'variables' => $variables, 'fragment' => $fragment];
				if ($this->fails !== null && ($this->failsOn === null || str_contains($html, $this->failsOn))) {
					throw $this->fails;
				}

				return new InkyBuild('<!-- built -->' . $html, $this->warns);
			}
		};
		$this->c->set(Inky2::class, $this->inky2);
	});

	it('is the layout and the body as one page, which Inky finishes', function (): void {
		$html = ($this->layout)()->compose('<p>Before</p><callout>Note</callout>', 'default', ['subject' => 'Hello']);

		expect($this->inky2->builds)->toHaveCount(1)
			->and($this->inky2->builds[0]['fragment'])->toBeFalse()
			->and($this->inky2->builds[0]['html'])->toStartWith('<!DOCTYPE html>')->toContain('<title>Hello</title>', '<p>Before</p><callout>Note</callout>', '<card class="mail-sheet">')
			->and($html)->toBe('<!-- built -->' . $this->inky2->builds[0]['html'])
			->and($html)->not->toContain('markup only');
	});

	// The preheader is Inky's own tag here: Inky hides it and puts it first in the body.
	it('prints the footer note it is handed under the sheet, as HTML', function (): void {
		($this->layout)()->compose(SHELL_BODY, 'default', ['subject' => 'Hello', 'footerNote' => 'Turn these off in <a href="https://shop.example/profile">your profile</a>.']);
		($this->layout)()->compose(SHELL_BODY, 'default', ['subject' => 'Hello']);

		expect($this->inky2->builds[0]['html'])->toMatch('~</card>.*<p class="small">Turn these off in <a href="https://shop\.example/profile">your profile</a>\.</p>\s*<p class="small">~s')
			->and(substr_count($this->inky2->builds[1]['html'], '<p class="small">'))->toBe(1);
	});

	it('writes the preheader it is handed as Inky\'s tag', function (): void {
		($this->layout)()->compose(SHELL_BODY, 'default', ['subject' => 'Hello', 'preheader' => 'Fish & chips']);
		($this->layout)()->compose(SHELL_BODY, 'default', ['subject' => 'Hello']);

		expect($this->inky2->builds[0]['html'])->toContain('<preheader>Fish &amp; chips</preheader>')
			->and($this->inky2->builds[1]['html'])->not->toContain('<preheader');
	});

	// Inky writes the styles onto the tags, the layout's with its own: the
	// page is not gone over a second time here.
	// The Default layout is two files with one look. Where Inky 2 runs it
	// is the one written in Inky's tags, whose look is in the email theme.
	it('gets the Default layout that is written in Inky\'s tags', function (): void {
		$layout = ($this->layout)();
		$layout->compose('<p>Hi</p>', 'default');
		$page = $this->inky2->builds[0]['html'];

		expect($layout->template('default'))->toBe(EmailLayout::BUILT_IN_INKY_TEMPLATE)
			->and($page)->toContain('<page>', '<container>', '<card class="mail-sheet">', '<spacer height="32">')
			// Every table is one Inky writes.
			->not->toContain('<table')
			// The page, the column and the text are the theme's.
			->not->toContain('font-family: -apple-system', 'table.container {', 'td.card-body {', '<td class="card-body">', 'h1 {');
	});

	it('starts a new email layout from the Default layout the site\'s mail gets', function (): void {
		expect($this->c->get(TotalFormFactory::class)->template(['start' => 'email']))->toContain('for a site where Inky 2 builds the mail')->not->toContain('table.container')
			->and(EmailLayout::builtInSource(true))->toContain('<card class="mail-sheet">', '{{ body }}')
			->and(EmailLayout::builtInSource())->toContain('<table role="presentation" class="card mail-sheet"', '{{ body }}');
	});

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
			->and($this->inky2->builds[0]['html'])->toContain('<card class="mail-sheet">', SHELL_BODY);
	});

	it('gives Inky the accent color, and the text color that reads on it', function (string $accent, string $text): void {
		($this->set)(['layoutAccent' => $accent]);
		($this->layout)()->compose('<button href="#">Go</button>', 'default');

		expect($this->inky2->builds[0]['variables'])->toBe(['primary-color' => $accent, 'button-color' => $text]);
	})->with([
		'a dark accent'  => ['#14532d', '#ffffff'],
		'a light accent' => ['#fde047', '#1c1917'],
	]);

	// A layout that stays light for a reader in dark mode gets no dark rules
	// from Inky: its dark callout would be a dark box on a white sheet. A
	// layout says that it turns dark with a color-scheme meta tag, as the
	// Default layout does, or with dark rules of its own.
	it('keeps Inky\'s dark mode for a layout that is made for it', function (): void {
		($this->emailTemplate)('dusk', '<html><head><style>@media (prefers-color-scheme: dark){.page{background:#111}}</style></head><body class="page">{{ body|raw }}</body></html>');
		($this->emailTemplate)('both', '<html><head><meta name="color-scheme" content="light dark"></head><body class="page">{{ body|raw }}</body></html>');
		($this->emailTemplate)('day', '<html><head><meta name="color-scheme" content="light only"><style>.page{background:#fff}</style></head><body class="page">{{ body|raw }}</body></html>');
		foreach (['email/dusk', 'email/both', 'email/day', 'default'] as $name) {
			($this->layout)()->compose('<callout>Note</callout>', $name);
		}

		expect($this->inky2->builds[0]['variables'])->not->toHaveKey('dark-mode')
			->and($this->inky2->builds[1]['variables'])->not->toHaveKey('dark-mode')
			->and($this->inky2->builds[2]['variables']['dark-mode'])->toBe('false')
			->and($this->inky2->builds[3]['variables'])->not->toHaveKey('dark-mode')
			// The Default layout's own dark rules are for the four classes of a plain HTML body: the theme's dark colors are the rest.
			->and($this->inky2->builds[3]['html'])->toContain('<meta name="color-scheme" content="light dark">')
			->and(EmailLayout::builtInSource(true))->not->toContain('dark-bg', 'table.card {', 'body {');
	});

	// The email theme is core's own Sass file, with the site's accent. It is
	// the last Sass block of the page: its values are Sass defaults, which
	// a block before it has the first say on. It holds no rules: Inky gives
	// a button its round corners itself.
	it('gives Inky the email theme as the last Sass block of the page', function (): void {
		($this->set)(['layoutAccent' => '#14532d']);
		($this->layout)()->compose('<button href="#">Go</button>', 'default');
		$page = $this->inky2->builds[0]['html'];

		preg_match('~<style type="text/scss">\n(.*)\n</style>\n</body>~s', $page, $block);
		// What the theme sets: the lines that are switched on, which are the
		// look of the Default layout. The rest of the list is switched off.
		preg_match_all('~^\$[a-z0-9-]+: .+$~m', $block[1] ?? '', $set);

		expect(substr_count($page, 'text/scss'))->toBe(1)
			->and($set[0])->toBe([
				'$primary-color: #14532d !default;',
				'$global-width: 600px !default;',
				'$global-gutter-outer: 0 !default;',
				'$body-background: #f4f3f1 !default;',
				'$container-background: transparent !default;',
				'$global-radius: 8px !default;',
				'$global-font-color: #292524 !default;',
				'$header-color: #1c1917 !default;',
				'$global-line-height: 1.3 !default;',
				'$body-line-height: 1.6 !default;',
				'$header-font-weight: 700 !default;',
				'$h1-font-size: 25px !default;',
				'$h2-font-size: 18px !default;',
				'$h3-font-size: 16px !default;',
				'$header-margin-bottom: 12px !default;',
				'$paragraph-margin-bottom: 16px !default;',
				'$small-font-color: #78716c !default;',
				'$anchor-text-decoration: underline !default;',
				'$anchor-color: #1c1917 !default;',
				'$button-padding: (tiny: 6px 12px, small: 8px 16px, default: 12px 22px, large: 14px 28px) !default;',
				'$button-color: #ffffff !default;',
				'$button-font-weight: 600 !default;',
				'$button-radius: 8px !default;',
				'$card-background: #ffffff !default;',
				'$card-border: 1px solid #e7e5e4 !default;',
				'$card-radius: 12px !default;',
				'$card-padding: 38px 40px 34px !default;',
				'$card-margin-bottom: 0 !default;',
				'$data-table-padding: 10px 0 !default;',
				'$data-table-border: 1px solid #e7e5e4 !default;',
				'$data-table-header-background: transparent !default;',
				'$divider-border: 1px solid #e7e5e4 !default;',
				'$dark-body-background: #0c0a09 !default;',
				'$dark-container-background: #1c1917 !default;',
				'$dark-font-color: #e7e5e4 !default;',
				'$dark-muted-color: #a8a29e !default;',
				'$dark-border-color: #44403c !default;',
				'$dark-link-color: #f5f5f4 !default;',
			])
			->and($block[1] ?? '')->not->toContain('table.button', '{', '}')
			->and($page)->not->toContain('{#');
	});

	// The theme is the look of Inky's components in every mail Inky builds
	// with its look, whatever the layout. The accent is passed beside it too,
	// for a mail that has to be built without its theme.
	it('gives the theme to a layout of the site\'s own, and to a mail with no layout', function (): void {
		($this->set)(['layoutAccent' => '#14532d']);
		($this->emailTemplate)('plain-page', '<html><head><style>.page{margin:0}</style></head><body class="page">{{ body|raw }}</body></html>');
		($this->layout)()->compose('<button href="#">Go</button>', 'email/plain-page');
		($this->layout)()->compose('<button href="#">Go</button>', 'none');

		expect($this->inky2->builds[0]['html'])->toMatch('~\$primary-color: #14532d !default;.*</style>\n</body></html>$~s')
			->and($this->inky2->builds[0]['variables'])->toBe(['primary-color' => '#14532d', 'button-color' => '#ffffff', 'dark-mode' => 'false'])
			->and($this->inky2->builds[1]['html'])->toStartWith("<button href=\"#\">Go</button>\n<style type=\"text/scss\">")->toContain('$primary-color: #14532d !default;');
	});

	// A site changes the theme with an email template named `theme`: Sass
	// that Twig runs over first. It is the first Sass block, so it holds only
	// what the site changes, and a block of the layout or the body wins over it.
	it('reads the site\'s own theme first, then the layout\'s block, the body\'s, and core\'s', function (): void {
		($this->set)(['layoutAccent' => '#14532d']);
		($this->siteTheme)("{# ours #}\n\$callout-border: 2px solid {{ accent }}; // {{ siteName }}, {{ accentText }}, {{ accentTint }}\n");
		($this->emailTemplate)('ordered', '<html><head><meta charset="utf-8"><style type="text/scss">$button-radius: 20px;</style></head><body>{{ body|raw }}</body></html>');
		($this->layout)()->compose('<style type="text/scss">$button-radius: 30px;</style><button href="#">Go</button>', 'email/ordered');
		$page = $this->inky2->builds[0]['html'];
		$at   = fn (string $text): int => (int)strpos($page, $text);

		expect(substr_count($page, 'text/scss'))->toBe(4)
			->and($page)->toContain("<head><style type=\"text/scss\">\n\$callout-border: 2px solid #14532d; // Larkspur & Co, #ffffff, #")
			->and($page)->not->toContain('ours')
			->and($at('$callout-border'))->toBeLessThan($at('$button-radius: 20px;'))
			->and($at('$button-radius: 20px;'))->toBeLessThan($at('$button-radius: 30px;'))
			->and($at('$button-radius: 30px;'))->toBeLessThan($at('$button-radius: 8px !default;'));
	});

	// Twig runs over the theme first, with `cms`: a value can come from
	// anywhere in the CMS. This is the example the docs give.
	it('lets the site\'s theme take a value from the CMS, such as the Theme Color of the SEO settings', function (string $themeColor, bool $set): void {
		$seo = $this->createStub(SeoSettingsLoader::class);
		$seo->method('load')->willReturn(SeoSettings::fromArray(['themeColor' => $themeColor], 'site.test'));
		$this->c->set(SeoSettingsLoader::class, $seo);
		$doc = (string)file_get_contents(dirname(__DIR__, 2) . '/resources/docs/notifications/mailer.md');
		expect(preg_match('~```scss\n(\{% set brand = cms\.seo.*?)\n```~s', $doc, $found))->toBe(1);
		($this->siteTheme)($found[1]);
		($this->layout)()->compose('<button href="#">Go</button>', 'default');
		$page = $this->inky2->builds[0]['html'];

		if ($set) {
			// Twig takes the line break after a tag, which Sass does not mind.
			expect($page)->toContain("<head><style type=\"text/scss\">\n\$primary-color: #f17724;\$button-radius: 4px;\n</style>");
		} else {
			expect($page)->toContain("<head><style type=\"text/scss\">\n\$button-radius: 4px;\n</style>")->not->toContain('$primary-color: ;');
		}
	})->with([
		'a site with a Theme Color' => ['#F17724', true],
		'a site without one'        => ['', false],
	]);

	// The other example of the docs: a number and a color kept in the CMS,
	// and a shade of the color made by the color filters.
	it('lets the site\'s theme use a number and a color that are stored in the CMS', function (bool $stored, array $expected): void {
		if ($stored) {
			$saver = $this->c->get(ObjectSaver::class);
			$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('number');
			$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('color');
			$saver->saveObject('number', ['id' => 'email-button-radius', 'number' => 12]);
			$saver->saveObject('color', ['id' => 'brand', 'color' => ['hex' => '#1d9a6c', 'oklch' => ['l' => 62.8, 'c' => 0.108, 'h' => 159.2]]]);
		}
		$doc = (string)file_get_contents(dirname(__DIR__, 2) . '/resources/docs/notifications/mailer.md');
		expect(preg_match('~```scss\n(\{% set brand = cms\.data\.color.*?)\n```~s', $doc, $found))->toBe(1);
		($this->siteTheme)($found[1]);
		$layout = ($this->layout)();
		$layout->compose('<button href="#">Go</button>', 'default');
		preg_match('~<head><style type="text/scss">\n(.*?)\n</style>~s', $this->inky2->builds[0]['html'], $block);
		preg_match_all('~^\$[a-z-]+: .+;$~m', $block[1] ?? '', $set);

		expect($set[0])->toBe($expected)
			->and($layout->takeBuildNotes())->toBe([]);
	})->with([
		'a site that has stored them' => [true, ['$primary-color: #1d9a6c;', '$button-background-hover: #217e54;', '$button-radius: 12px;']],
		'a site that has not'         => [false, ['$button-radius: 8px;']],
	]);

	it('gives the site\'s theme to a mail with no layout too', function (): void {
		($this->siteTheme)('$button-radius: 2px;');
		($this->layout)()->compose('<button href="#">Go</button>', 'none');

		expect($this->inky2->builds[0]['html'])->toStartWith("<style type=\"text/scss\">\n\$button-radius: 2px;\n</style>\n<button href=\"#\">Go</button>")
			->and($this->inky2->builds[0]['fragment'])->toBeTrue();
	});

	// A style tag in the theme would end its block, and the rest of the
	// Sass would be text in the mail.
	it('reads a site theme that was written with a style tag around it', function (): void {
		($this->siteTheme)('<style type="text/scss">$button-radius: 2px;</style>');
		($this->layout)()->compose('<p>Hi</p>', 'default');

		expect($this->inky2->builds[0]['html'])->toContain("<style type=\"text/scss\">\n\$button-radius: 2px;\n</style>\n")
			->and(substr_count($this->inky2->builds[0]['html'], '</style>'))->toBe(3);
	});

	// The theme is in the folder of the email layouts, and is Sass: no mail
	// is put in it, and no Layout field offers it.
	it('never takes the site\'s theme for a layout', function (): void {
		($this->siteTheme)('$button-radius: 2px;');
		($this->emailTemplate)('letter', '<main>{{ body|raw }}</main>');
		$layout = ($this->layout)();

		expect($layout->template('email/theme'))->toBe(EmailLayout::BUILT_IN_INKY_TEMPLATE)
			->and($layout->compose(SHELL_BODY, 'email/theme'))->toContain('<card class="mail-sheet">')
			->and($this->c->get(TotalFormFactory::class)->settings('mailer'))->toContain('value="email/letter"')->not->toContain('value="email/theme"');
	});

	// A mail is not lost to a mistake in the site's theme: it is built with
	// core's theme alone, and a preview says why.
	it('builds with the default theme alone when Twig cannot render the site\'s', function (): void {
		($this->siteTheme)('$button-radius: {% if %};');
		$layout = ($this->layout)();
		$html   = $layout->compose('<p>Hi</p>', 'default');
		$notes  = $layout->takeBuildNotes();
		$layout->compose('<p>Again</p>', 'default');

		expect($html)->toStartWith('<!-- built -->')->toContain('$button-radius: 8px !default;')
			->and(substr_count($html, 'text/scss'))->toBe(1)
			->and($this->inky2->builds)->toHaveCount(2)
			->and($notes)->toHaveCount(1)
			->and($notes[0])->toStartWith("The email theme of this site could not be rendered, so email is built with the default theme only:\n")
			->and($layout->takeBuildNotes())->toHaveCount(1);
	});

	// One theme for several layouts: a partial that holds the Sass block.
	it('takes a theme that layouts share from an included partial', function (): void {
		($this->set)(['layoutAccent' => '#14532d']);
		$partial = cmsDataDir() . 'builder/partials/mail-theme.twig';
		is_dir(dirname($partial)) || mkdir(dirname($partial), 0755, true);
		file_put_contents($partial, '<style type="text/scss">$primary-color: {{ accent }}; $button-radius: 0;</style>');
		($this->emailTemplate)('shared-theme', "<html><head>{% include 'partials/mail-theme.twig' %}</head><body>{{ body|raw }}</body></html>");
		($this->layout)()->compose('<button href="#">Go</button>', 'email/shared-theme');

		expect($this->inky2->builds[0]['html'])->toContain('<head><style type="text/scss">$primary-color: #14532d; $button-radius: 0;</style></head>');
	});

	// Inky refuses the whole mail for one mistake in its Sass. The mail is
	// built again with core's theme alone: it goes out with Inky's look, and
	// a preview can say why.
	it('builds a mail again with the default theme alone when Inky refuses its Sass', function (string $where): void {
		$mistake = '$primary-color: ;';
		$body    = '<p>Before</p><callout>Note</callout>';
		$choice  = 'default';
		if ($where === 'the site\'s theme') {
			($this->siteTheme)($mistake);
		} elseif ($where === 'the layout') {
			($this->emailTemplate)('mistaken', '<html><head><style type="text/scss">' . $mistake . '</style></head><body class="mail-sheet">{{ body|raw }}</body></html>');
			$choice = 'email/mistaken';
		} else {
			$body = '<style type="text/scss">' . $mistake . '</style>' . $body;
		}
		$this->inky2->fails   = new \RuntimeException("SCSS compilation failed: Error: Expected expression.\n10 │ \$primary-color: ;");
		$this->inky2->failsOn = $mistake;
		$layout               = ($this->layout)();
		$html                 = $layout->compose($body, $choice);
		$notes                = $layout->takeBuildNotes();

		expect($html)->toStartWith('<!-- built -->')->toContain('mail-sheet', '$button-radius: 8px !default;')->not->toContain($mistake)
			->and(substr_count($html, 'text/scss'))->toBe(1)
			->and($this->inky2->builds)->toHaveCount(2)
			->and($this->inky2->builds[0]['html'])->toContain($mistake, '$button-radius: 8px !default;')
			->and($this->inky2->builds[1]['variables']['primary-color'])->toBe(EmailLayout::DEFAULT_ACCENT)
			->and($this->inky2->transformed)->toBe([])
			->and($notes)->toHaveCount(1)
			->and($notes[0])->toContain('built without them', 'Expected expression', '10 │ $primary-color: ;')
			->and($layout->takeBuildNotes())->toBe([]);
	})->with(['the site\'s theme', 'the layout', 'the body']);

	// Should core's own theme be what Inky refuses, the mail still goes out
	// with Inky's look, and the accent that is passed beside the theme.
	it('builds a mail with no theme when Inky refuses the default theme too', function (): void {
		($this->set)(['layoutAccent' => '#14532d']);
		$this->inky2->fails   = new \RuntimeException('SCSS compilation failed.');
		$this->inky2->failsOn = 'text/scss';
		$layout               = ($this->layout)();
		$html                 = $layout->compose('<style type="text/scss">$button-radius: 0;</style><p>Hi</p>', 'default');
		$notes                = $layout->takeBuildNotes();

		expect($html)->toStartWith('<!-- built -->')->toContain('<card class="mail-sheet">')->not->toContain('text/scss')
			->and($this->inky2->builds)->toHaveCount(3)
			->and($this->inky2->builds[2]['variables'])->toBe(['primary-color' => '#14532d', 'button-color' => '#ffffff'])
			->and($notes)->toHaveCount(2)
			->and($notes[0])->toContain('built without them')
			->and($notes[1])->toContain('with the default email theme, so it is built without a theme');
	});

	it('keeps what Inky warns of in a build that works, for a preview', function (): void {
		$this->inky2->warns = ["The stylesheet has no variable 'primry-color'. Did you mean 'primary-color'?"];
		$layout             = ($this->layout)();
		$html               = $layout->compose('<p>Hi</p>', 'default');

		expect($html)->toStartWith('<!-- built -->')
			->and($layout->takeBuildNotes())->toBe($this->inky2->warns);
	});

	it('takes a Sass block out of a body that is a page: only a build reads one', function (): void {
		$html = ($this->layout)()->compose('<html><head><style type="text/scss">$primary-color: #7c2d12;</style><style>p{margin:0}</style></head><body><callout>Note</callout></body></html>', 'default');

		expect($html)->toBe('<!-- markup only --><html><head><style>p{margin:0}</style></head><body><callout>Note</callout></body></html>');
	});

	it('shows in the Bulk Send preview what Inky had to say', function (): void {
		$this->inky2->fails   = new \RuntimeException('SCSS compilation failed: Error: Expected expression.');
		$this->inky2->failsOn = '$primary-color: ;';
		($this->template)('<style type="text/scss">$primary-color: ;</style><h1>Hello {{ data.name|e }}</h1>');
		$preview = $this->c->get(BulkMailerService::class)->previewEmail('layout-notice', 'layout-notice', 'mailer');

		expect($preview->success)->toBeTrue($preview->message)
			->and($preview->data['html'])->toStartWith('<!-- built -->')->toContain('Hello Notice')->not->toContain('$primary-color: ;')
			->and($preview->data['notes'])->toHaveCount(1)
			->and($preview->data['notes'][0])->toContain('built without them', 'Expected expression');
	});

	// Site Builder shows an email layout as the mail that is sent, so the
	// theme shows there, and so does a mistake in it.
	it('shows an email layout in Site Builder as Inky builds it, with what Inky had to say', function (): void {
		$preview = $this->c->get(BuilderPreviewService::class)->render('email/letter.twig', '<html><head><style type="text/scss">$primary-color: #7c2d12;</style></head><body class="page"><main>{{ body }}</main></body></html>', '', '');

		// The sample mail has Inky's components where Inky 2 runs: that is where a theme shows.
		expect($preview)->toStartWith('<!-- built -->')->toContain('$primary-color: #7c2d12;', 'Thanks for your order', '<button href="https://example.com">View your order</button>', '<callout>', '<code-box size="sm" align="left">', '<data-table>', '<columns small="12" large="6">')->not->toContain('class="details"', 'class="note"')->not->toContain('cms-twig-error')
			->and($this->inky2->builds[0]['variables']['primary-color'])->toBe(EmailLayout::DEFAULT_ACCENT);

		$this->inky2->fails   = new \RuntimeException('SCSS compilation failed: <Expected> expression.');
		$this->inky2->failsOn = '$primary-color: ;';
		$broken               = $this->c->get(BuilderPreviewService::class)->render('email/letter.twig', '<html><head><style type="text/scss">$primary-color: ;</style></head><body class="page"><main>{{ body }}</main></body></html>', '', '');

		expect($broken)->toStartWith('<!-- built --><html>')->not->toContain('$primary-color: ;')
			->and($broken)->toMatch('~<body class="page"><pre class="cms-twig-error"[^>]*>Inky 2 could not build an email with its Sass blocks, so it is built without them:\nSCSS compilation failed: &lt;Expected&gt; expression\.</pre><main>~');
	});

	// The theme has no page of its own. Site Builder shows it on the sample
	// mail in the site's layout, built with the Sass as it stands in the
	// editor, saved or not.
	it('shows the site\'s theme in Site Builder on the sample mail, as it is in the editor', function (): void {
		($this->set)(['layoutAccent' => '#14532d']);
		($this->siteTheme)('$button-radius: 99px;');
		$preview = $this->c->get(BuilderPreviewService::class)->render('email/theme.twig', '$button-radius: 2px; $callout-background: {{ accentTint }};', '', '');

		expect($preview)->toStartWith('<!-- built --><!DOCTYPE html>')->toContain('<card class="mail-sheet">', 'Thanks for your order', '<button href="https://example.com">View your order</button>')->not->toContain('cms-twig-error', '99px')
			->and($preview)->toMatch('~<head><style type="text/scss">\n\$button-radius: 2px; \$callout-background: #[0-9a-f]{6};\n</style>~')
			->and($this->inky2->builds)->toHaveCount(1);
	});

	it('shows the theme on the layout the site chose', function (): void {
		($this->emailTemplate)('house', '<html><head></head><body class="house">{{ body|raw }}</body></html>');
		($this->set)(['layout' => 'email/house']);
		$preview = $this->c->get(BuilderPreviewService::class)->render('email/theme.twig', '$button-radius: 2px;', '', '');

		expect($preview)->toContain('<body class="house">', 'Thanks for your order', '$button-radius: 2px;')->not->toContain('mail-sheet');
	});

	it('shows above the theme\'s preview what is wrong with it', function (): void {
		$this->inky2->fails   = new \RuntimeException('SCSS compilation failed: Expected expression.');
		$this->inky2->failsOn = '$button-radius: ;';
		$inky                 = $this->c->get(BuilderPreviewService::class)->render('email/theme.twig', '$button-radius: ;', '', '');
		$twig                 = $this->c->get(BuilderPreviewService::class)->render('email/theme.twig', '$button-radius: {% if %};', '', '');

		expect($inky)->toMatch('~<body><pre class="cms-twig-error"[^>]*>Inky 2 could not build an email with its Sass blocks, so it is built without them:\nSCSS compilation failed: Expected expression\.</pre>~')
			->and($inky)->toContain('Thanks for your order')->not->toContain('$button-radius: ;')
			->and($twig)->toContain('Preview error')->not->toContain('Thanks for your order');
	});

	it('builds a fragment sent with no layout as a part of a mail, without dark mode', function (): void {
		$html = ($this->layout)()->compose('<callout>Note</callout>', 'none');

		expect($html)->toStartWith("<!-- built --><callout>Note</callout>\n<style type=\"text/scss\">")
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

		expect($html)->toStartWith('<!-- built -->')->toContain('<card class="mail-sheet">');
	});

	// The Default layout in Inky's tags is nothing without Inky's build, so
	// the mail gets the HTML one: Inky makes the tags of the body into tables
	// and adds no styles, and the styles are written onto the tags here.
	it('is sent in the HTML Default layout when Inky 2 cannot build it', function (): void {
		$this->inky2->fails = new \RuntimeException("The stylesheet has no variable 'nope'.");
		$html               = ($this->layout)()->compose('<p>Before</p><callout>Note</callout>', 'default');

		// Twice: with the email theme, then without it.
		expect($html)->toContain('class="card mail-sheet"', 'class="container float-center"', '<callout>Note</callout>')->not->toContain('<!-- built -->', 'text/scss', '<container', '<spacer')
			->and(($this->style)($html, 'p'))->toContain('margin-bottom: 16px')
			->and($this->inky2->builds)->toHaveCount(2)
			->and($this->inky2->transformed)->toHaveCount(1)
			->and($this->inky2->transformed[0])->toContain('class="card mail-sheet"', '<callout>Note</callout>')->not->toContain('text/scss');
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

		expect($html)->toContain('class="card mail-sheet"', '<callout>Note</callout>')
			->and(($this->style)($html, 'p'))->toContain('margin-bottom: 16px');
	});

	it('sends a fragment with no layout exactly as written', function (): void {
		expect(($this->layout)()->compose('<p>Caf&eacute; &amp; bar</p>', 'none'))->toBe('<p>Caf&eacute; &amp; bar</p>');
	});

	it('sends a body that is a page exactly as written', function (): void {
		$page = '<!DOCTYPE html><html><head><style>.mine{color:#123456}</style></head><body><p class="mine">Hi</p></body></html>';

		expect(($this->layout)()->compose($page, 'default'))->toBe($page);
	});

	// Only Inky 2 reads the theme. Its preview is still the sample mail, and
	// says that no email uses the theme here.
	it('says in the preview of the site\'s theme that nothing uses it', function (): void {
		$preview = $this->c->get(BuilderPreviewService::class)->render('email/theme.twig', '$button-radius: 2px;', '', '');

		expect($preview)->toContain('class="card mail-sheet"', 'Thanks for your order')->toContain('class="button"', 'class="details"')->not->toContain('text/scss', '$button-radius', '<button href', '<code-box')
			->and($preview)->toMatch('~<body[^>]*><pre class="cms-twig-error"[^>]*>Inky 2 does not run on this site, so no email uses this theme</pre>~');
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

	it('puts the preheader first in the body, hidden', function (): void {
		$html = ($this->layout)()->compose(SHELL_BODY, 'default', ['subject' => 'Hello', 'preheader' => 'Fish & chips']);

		expect($html)->toMatch('~<body[^>]*>\s*<div class="preheader" style="[^"]*display: ?none[^"]*">Fish &amp; chips</div>~')
			->not->toContain('<preheader');
	});

	// The page, the sheet and the text get their look from the email theme,
	// and the layout's own rules (the border and the padding of the sheet)
	// are written beside it.
	it('gives the page and the text the look of the theme, and turns Inky\'s tags into tables', function (): void {
		$html = ($this->layout)()->compose('<h1>Thank you</h1><p>Hi <a href="https://example.com/a">there</a></p><callout>Note</callout><divider></divider>', 'default', ['subject' => 'Hello']);

		expect($html)->toContain('<title>Hello</title>')
			->not->toContain('<callout', '<divider', '<container', '<spacer', 'prefers-color-scheme', 'text/scss')
			->and(($this->written)($html, 'table class="body"'))->toContain('background:#f4f3f1')
			// A container is only a width; the sheet is a card.
			->and(($this->written)($html, 'table[^>]*class="container'))->toContain('width:600px')->not->toContain('background:#fff')
			->and(($this->written)($html, 'table class="card mail-sheet'))->toContain('background:#fff', 'border-radius:12px', 'border:1pxsolid#e7e5e4')
			->and(($this->written)($html, 'td class="card-body"'))->toContain('padding:38px40px34px')
			->and(($this->written)($html, 'h1'))->toContain('font-size:25px', 'font-weight:700', 'color:#1c1917', 'margin-bottom:12px', 'line-height:1.3')
			->and(($this->written)($html, 'p'))->toContain('color:#292524', 'font-size:16px', 'line-height:1.6', 'margin-bottom:16px', 'font-family:-apple-system')
			->and(($this->written)($html, 'a href="https://example.com/a"'))->toContain('color:#1c1917', 'text-decoration:underline')
			->and(($this->written)($html, 'table[^>]*class="callout"'))->not->toBe('');
	});

	// The theme is the look of the whole mail, so a site changes the page,
	// the sheet and the text in its theme, without a layout of its own.
	it('lets the site\'s theme change the page, the sheet and the text', function (): void {
		($this->siteTheme)('$body-background: #1c1917; $card-background: #fdf6e3; $global-width: 520px; $global-font-color: #3b2f2f; $h1-font-size: 32px; $anchor-color: #9a3412; $paragraph-margin-bottom: 20px;');
		$layout = ($this->layout)();
		// Inky takes the space off the last paragraph of a card, so the one read here is not the last.
		$html   = $layout->compose('<h1>Thank you</h1><p>Hi <a href="https://example.com/a">there</a></p><p>Bye</p>', 'default');

		expect(($this->written)($html, 'table class="body"'))->toContain('background:#1c1917')
			->and(($this->written)($html, 'table[^>]*class="container'))->toContain('width:520px')
			->and(($this->written)($html, 'table class="card mail-sheet'))->toContain('background:#fdf6e3', 'border-radius:12px')
			->and(($this->written)($html, 'h1'))->toContain('font-size:32px', 'font-weight:700')
			->and(($this->written)($html, 'p'))->toContain('color:#3b2f2f', 'margin-bottom:20px')
			->and(($this->written)($html, 'a href="https://example.com/a"'))->toContain('color:#9a3412')
			->and($layout->takeBuildNotes())->toBe([]);
	});

	// No layout was chosen, so the text of the mail is sent as it is written:
	// Inky styles its components and leaves a paragraph alone.
	it('leaves the text of a mail with no layout as it is written', function (): void {
		$html = ($this->layout)()->compose('<p>Hi</p><callout>Note</callout>', 'none');

		expect($html)->toContain('<p>Hi</p>')
			->and(($this->written)($html, 'table[^>]*class="callout"'))->not->toBe('');
	});

	// A body written with Inky's components gets its look from the theme:
	// the layout has no rule for them.
	it('leaves the look of Inky\'s components to the theme', function (): void {
		$html = ($this->layout)()->compose('<button href="https://example.com/a">Go</button><code-box size="small">KEY-1</code-box><divider></divider><p class="small">Fine print</p>', 'default');

		expect(str_replace(' ', '', $html))->toMatch('~<tdstyle="[^"]*border-radius:8px[^"]*"><ahref="https://example\.com/a"~')
			->and(($this->written)($html, 'td class="code-box-inner small"'))->toContain('border-radius:8px', 'font-family:ui-monospace')
			->and($html)->toContain('1px solid #e7e5e4')
			->and(($this->written)($html, 'p class="small"'))->toContain('color:#78716c')
			->and(EmailLayout::builtInSource(true))->not->toContain('table.button', 'code-box', 'table.divider');
	});

	// On a site with Inky 2 core's own mails take the Inky branch, so their
	// button is the theme's: a site's theme reshapes it.
	it('builds the button of an account mail from the email theme', function (): void {
		($this->siteTheme)('$button-radius: 999px;');
		$body = $this->c->get(TwigEngine::class)->render('email/password-reset.twig', ['name' => 'Sam', 'inky' => $this->c->get(InkyRenderer::class)->runs(), 'resetUrl' => 'https://site.test/r/tok', 'expiryMinutes' => 30]);
		$html = ($this->layout)()->compose($body, 'default');

		expect($body)->toMatch('~<button href="[^"]+">Reset password</button>~')
			->and(str_replace(' ', '', $html))->toMatch('~<tdstyle="[^"]*border-radius:999px[^"]*"><ahref="https://site\.test/r/tok"~')
			->and(($this->written)($html, 'p class="small"'))->toContain('color:#78716c');
	});

	// Core's own mails, a store's mailers and a body a site wrote before it
	// had Inky are plain HTML with these four classes, so the layout in
	// Inky's tags styles them as the HTML one does.
	it('styles the four classes of a plain HTML body', function (): void {
		$html = ($this->layout)()->compose('<p><a class="button" href="https://example.com/a">Go</a></p><table class="details"><tr><td>Edition</td><td>Pro</td></tr><tr class="total"><td>Total</td><td>$225.00</td></tr></table><p class="code">KEY-1</p><p class="note">Fine print</p><p>End</p>', 'default');
		$cell = fn (string $text): string => str_replace(' ', '', preg_match('~<td style="([^"]*)">\s*' . preg_quote($text, '~') . '~', $html, $found) === 1 ? $found[1] : '');

		expect(($this->written)($html, 'a class="button"'))->toContain('display:inline-block', 'padding:12px22px', 'border-radius:8px', 'background:#14532d', 'color:#ffffff', 'text-decoration:none')
			->and(($this->written)($html, 'table class="details"'))->toContain('width:100%', 'word-break:normal')
			->and($cell('Edition'))->toContain('padding:10px0', 'border-bottom:1pxsolid#e7e5e4')
			->and($cell('Pro'))->toContain('text-align:right')
			->and($cell('Total'))->toContain('font-weight:bold')
			->and(($this->written)($html, 'p class="code"'))->toContain('font-family:ui-monospace', 'border-radius:8px', 'padding:16px')
			->and(($this->written)($html, 'p class="note"'))->toContain('font-size:80%', 'color:#78716c')
			->and(EmailLayout::builtInSource(true))->toContain('a.button {', 'table.details {', 'p.code,', 'p.note,');
	});

	it('gives Inky\'s button the accent and the theme\'s shape, and leaves another color alone', function (): void {
		$html = ($this->layout)()->compose('<button href="https://example.com/a">Go</button><button class="secondary" href="https://example.com/b">Later</button>', 'default');
		preg_match_all('~<td style="([^"]*)">\s*<a href="https://example\.com/(a|b)" style="([^"]*)"~', $html, $found, PREG_SET_ORDER);
		$cell = fn (int $i): string => str_replace(' ', '', $found[$i][1] ?? '');
		$link = fn (int $i): string => str_replace(' ', '', $found[$i][3] ?? '');

		expect($found)->toHaveCount(2)
			->and($cell(0))->toContain('background:#14532d', 'border-radius:8px')
			->and($link(0))->toContain('color:#fff', 'font-weight:600', 'padding:12px22px')
			->and($cell(1))->toContain('border-radius:8px')->not->toContain('#14532d')
			->and($link(1))->toContain('padding:12px22px');
	});

	// The site's theme holds only what the site changes: core's values are
	// Sass defaults, and its rule for the button's cell follows the site's radius.
	it('takes what the site\'s theme sets, and the rest from core\'s', function (): void {
		($this->siteTheme)('$button-radius: 2px; $primary-color: {{ accentText == "#ffffff" ? "#7c2d12" : "#000000" }};');
		$layout = ($this->layout)();
		$html   = $layout->compose('<button href="https://example.com/a">Go</button>', 'default');
		preg_match('~<td style="([^"]*)">\s*<a href="https://example\.com/a" style="([^"]*)"~', $html, $found);

		expect($html)->not->toContain('text/scss')->not->toContain('!default')
			->and(str_replace(' ', '', $found[1] ?? ''))->toContain('background:#7c2d12', 'border-radius:2px')
			->and(str_replace(' ', '', $found[2] ?? ''))->toContain('font-weight:600', 'padding:12px22px')
			->and($layout->takeBuildNotes())->toBe([]);
	});

	it('gives a mail with no layout the theme too', function (): void {
		$html = ($this->layout)()->compose('<button href="https://example.com/a">Go</button>', 'none');
		preg_match('~<td style="([^"]*)">\s*<a href="https://example\.com/a" style="([^"]*)"~', $html, $found);

		expect($html)->not->toContain('<html', 'text/scss', '!default')
			->and(str_replace(' ', '', $found[1] ?? ''))->toContain('background:#14532d', 'border-radius:8px')
			->and(str_replace(' ', '', $found[2] ?? ''))->toContain('font-weight:600', 'padding:12px22px');
	});

	// A Sass block sets Inky's variables for one layout or one mail. Inky
	// takes it out of the mail, and it wins over the theme.
	it('lets a Sass block of the body win over the theme', function (): void {
		$layout = ($this->layout)();
		$html   = $layout->compose('<style type="text/scss">$primary-color: #7c2d12;</style><button href="https://example.com/a">Go</button>', 'default');

		expect($html)->not->toContain('text/scss')->not->toContain('$primary-color')
			->and(str_replace(' ', '', $html))->toMatch('~<tdstyle="[^"]*background:#7c2d12[^"]*"><ahref="https://example\.com/a"~')
			->and($layout->takeBuildNotes())->toBe([]);
	});

	it('builds a mail without a Sass block Inky refuses, and says why', function (): void {
		$layout = ($this->layout)();
		$html   = $layout->compose('<style type="text/scss">$primary-color: ;</style><button href="https://example.com/a">Go</button>', 'default');
		$notes  = $layout->takeBuildNotes();

		// The default theme alone: the accent, and the button's round cell.
		expect($html)->toContain('class="card mail-sheet')->not->toContain('text/scss', '$primary-color', '<button')
			->and(str_replace(' ', '', $html))->toMatch('~<tdstyle="[^"]*background:#14532d[^"]*"><ahref="https://example\.com/a"~')
			->and(str_replace(' ', '', $html))->toMatch('~<tdstyle="[^"]*border-radius:8px[^"]*"><ahref="https://example\.com/a"~')
			->and($notes)->toHaveCount(1)
			->and($notes[0])->toContain('built without them', 'SCSS compilation failed', '$primary-color: ;');
	});

	it('styles a fragment sent with no layout, as a part of a mail', function (): void {
		$html = ($this->layout)()->compose('<p>Hi</p><callout>Note</callout>', 'none');

		expect($html)->not->toContain('<html', '<callout', 'prefers-color-scheme')
			->and(($this->written)($html, 'table[^>]*class="callout"'))->not->toBe('');
	});
	// The list of variables in core's theme is what a site's theme starts
	// from. It is written out by hand from Inky's own list, so these two hold
	// it to the Inky that is installed.
	it('lists every variable Inky has in the email theme, and no other', function (): void {
		$inky = array_column(\Inky\Inky::variables(), 'name');
		if (in_array('button-rounded', $inky, true)) {
			$this->markTestSkipped('The list is written for the Inky release after 2.0.0-beta.13.');
		}
		preg_match_all('~^// \$([a-z0-9-]+): ~m', EmailTheme::starterSource(), $listed);
		$names = $listed[1];
		sort($inky);
		sort($names);

		expect($names)->toBe($inky);
	});

	// A line shows the value an email has now, written so that it works when
	// it is switched on alone: switching it on changes nothing. A value that
	// names a variable Sass cannot read in a mail would fail here.
	it('shows for each variable the value an email has now', function (): void {
		$twig      = $this->c->get(TwigEngine::class);
		$variables = $this->c->get(EmailTheme::class)->variables();
		$core      = $twig->renderOrFail(EmailTheme::TEMPLATE, $variables);
		preg_match_all('~^// (\$[a-z0-9-]+: .+;)$~m', $twig->renderString(EmailTheme::starterSource(), $variables), $lines);

		// Inky's whole stylesheet, as Total CMS asks for it.
		$stylesheet = static fn (string $line): string => \Inky\Inky::build(
			'<html><head>' . InkyRenderer::sassBlock($line) . InkyRenderer::sassBlock($core) . '</head><body></body></html>',
			null,
			['framework_css' => true, 'inline_css' => false, 'trim_css' => false, 'variables' => ['primary-color' => $variables['accent'], 'button-color' => $variables['accentText'], 'dark-mode' => 'true']],
		)->html;

		$now     = $stylesheet('');
		$changed = [];
		foreach ($lines[1] as $line) {
			try {
				if ($stylesheet($line) !== $now) {
					$changed[] = $line;
				}
			} catch (\Throwable $e) {
				$changed[] = $line . ' ' . strtok($e->getMessage(), "\n");
			}
		}

		expect(count($lines[1]))->toBeGreaterThan(100)
			->and($changed)->toBe([]);
	});
});
