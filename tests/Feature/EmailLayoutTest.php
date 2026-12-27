<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Mailer\Data\RenderedBulkMessage;
use TotalCMS\Domain\Mailer\Service\BulkMailerService;
use TotalCMS\Domain\Mailer\Service\EmailLayout;
use TotalCMS\Domain\Mailer\Service\EmailSender;
use TotalCMS\Domain\Mailer\Service\EmailService;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Seo\Service\SeoSettingsLoader;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;

/*
 * The shell every mail a site sends is put in: a logo and the site's name
 * above a white sheet, the mail's own body in the sheet, a footer under it.
 * A body is a fragment; a few classes give it a button, detail rows, a code
 * and a note. Styles are written onto the tags, since Gmail and Outlook
 * drop a style block.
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
	/** Save a mailer template with this body. */
	$this->template = function (string $bodyHtml, array $more = []): void {
		$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('mailer');
		$this->c->get(ObjectSaver::class)->saveObject('mailer', $more + [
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

	it('leaves every body alone when the layout is switched off', function (): void {
		($this->set)(['layout' => false]);

		expect(($this->layout)()->apply(SHELL_BODY))->toBe(SHELL_BODY)
			->and(($this->layout)()->apply(SHELL_BODY, true))->toBe(SHELL_BODY);
	});

	// Pinky hands a fragment back inside <html><body>. The sender knows it
	// was a fragment, and says so: the wrapper comes off, any style block stays.
	it('takes a body out of the page Pinky put it in when told it was a fragment', function (): void {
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

	it('gives the button Inky makes the same look', function (): void {
		$html = ($this->layout)()->apply('<table class="button"><tr><td><table><tr><td><a href="#">Go</a></td></tr></table></td></tr></table>');

		expect(($this->style)($html, 'a href="#"'))->toContain('background: ' . EmailLayout::DEFAULT_ACCENT);
	});
});

describe('the logo', function (): void {
	// The SEO settings are the one place a site keeps its logo. A stand-in
	// for them says what the site uploaded, by property.
	beforeEach(function (): void {
		$this->seoImages = function (array $images, ?\Throwable $fails = null): void {
			$seo = $this->createStub(SeoSettingsLoader::class);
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

	it('still gets its Inky tags turned into tables, inside the sheet', function (): void {
		($this->template)('<row><columns><p>Hi {{ data.name|e }}</p></columns></row>');
		$html = ($this->sendTemplate)()['bodyHtml'];

		expect($html)->toContain('class="mail-sheet"', 'Hi Jane')->toMatch('~<table[^>]*class="row"~')
			->not->toContain('<row>', '<columns>');
	});

	it('is sent as written when its template has Layout set to None', function (): void {
		($this->template)('<h1>Hello {{ data.name|e }}</h1>', ['layout' => 'none']);

		expect(($this->sendTemplate)()['bodyHtml'])->toContain('Hello Jane')->not->toContain('mail-sheet', 'Larkspur');
	});

	it('is sent as written when its body is a page already', function (): void {
		($this->template)('<html><head><style>h1{color:#123456}</style></head><body><h1>Hello {{ data.name|e }}</h1></body></html>');

		expect(($this->sendTemplate)()['bodyHtml'])->toContain('Hello Jane')->not->toContain('mail-sheet', 'Larkspur');
	});

	it('is sent as written when the site has switched the layout off', function (): void {
		($this->set)(['layout' => false]);
		($this->template)('<h1>Hello {{ data.name|e }}</h1>');

		expect(($this->sendTemplate)()['bodyHtml'])->toContain('Hello Jane')->not->toContain('mail-sheet', 'Larkspur');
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
