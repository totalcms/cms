<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mailer\Service;

use Psr\Log\LoggerInterface;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;
use TotalCMS\Domain\Commerce\Store\Service\BusinessDetails;
use TotalCMS\Domain\Mailer\Data\MailerData;
use TotalCMS\Domain\Seo\Service\SeoSettingsLoader;
use TotalCMS\Domain\Template\Repository\TemplateRepository;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

/**
 * Puts the body of a mail in an email layout: a Twig template that is the
 * page around it. Core ships one, the Default layout
 * (resources/templates/email/layouts/default.twig), and a site adds its own
 * as email templates in Site Builder (`builder/email/<id>.twig`). Which one
 * a mail gets is a choice of three kinds:
 *
 *   `none`         the body is sent as written
 *   `default`      the layout the site chose in Settings → Mailer
 *   `email/<id>`  that email template of Site Builder
 *
 * A mailer template stores its choice (MailerData::$layout); a mail sent
 * without one (a password reset, EmailSender::send()) follows the site.
 *
 * A body is a fragment: a heading, paragraphs, and a few classes for a
 * button, detail rows, a code and a note. A body that is a page already
 * (it has a doctype, an html or a body tag) is the author's own design and
 * is sent as it is, whatever was chosen.
 *
 * Not final, so a test can stand in for it.
 */
class EmailLayout
{
	/** The button color of a site that has chosen none. */
	public const string DEFAULT_ACCENT = '#2563eb';

	/** What a logo is asked for: twice the 36px it is shown at, as a PNG every mail client draws. */
	public const array LOGO_IMAGE = ['h' => 72, 'fit' => 'max', 'fm' => 'png'];

	/** How high a logo is shown, in pixels. */
	public const int LOGO_HEIGHT = 36;

	/** The widest a logo is shown; a wider one is shown less high. */
	public const int LOGO_MAX_WIDTH = 220;

	/** Settings → Mailer → Layout, when it names core's own layout. */
	public const string BUILT_IN = 'default';

	/** Core's Default layout, as the Twig loader names it. */
	public const string BUILT_IN_TEMPLATE = 'email/layouts/default.twig';

	/** The body Site Builder previews an email template around. */
	private const string SAMPLE_BODY = 'email/layouts/sample-body.twig';

	/** The Site Builder category of email templates: a choice of one starts with it. */
	public const string CATEGORY = 'email';

	private const string DARK_TEXT = '#1c1917';

	private const string LIGHT_TEXT = '#ffffff';

	/** How much of the accent is in the background of a code; the rest is white. */
	private const float TINT = 0.08;

	private readonly LoggerInterface $logger;

	public function __construct(
		private readonly Config $config,
		private readonly InkyRenderer $inky,
		private readonly SeoSettingsLoader $seo,
		private readonly BusinessDetails $business,
		private readonly TwigEngine $twig,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::Email);
	}

	/**
	 * Whether a body is a page of its own: it has a doctype, an html tag or
	 * a body tag. Such a body carries its author's design and is not wrapped.
	 */
	public static function isFullPage(string $html): bool
	{
		return preg_match('~<!doctype\b|<html[\s>]|<body[\s>]~i', $html) === 1;
	}

	/**
	 * Whether a stored choice names an email template of Site Builder:
	 * `email/`, then the template's id as Site Builder shows it, folders
	 * included (`email/shop/receipt`). Nothing that could leave the folder.
	 */
	public static function isTemplateChoice(string $choice): bool
	{
		return preg_match('~^' . self::CATEGORY . '(?:/[A-Za-z0-9_-][A-Za-z0-9._-]*)+$~', $choice) === 1;
	}

	/** The source of the Default layout, for the copy a site starts its own template from. */
	public static function builtInSource(): string
	{
		$source = file_get_contents(TemplateRepository::reservedTemplateDir() . self::BUILT_IN_TEMPLATE);

		return $source === false ? '' : $source;
	}

	/**
	 * The Twig template a choice names, or null for no layout. A named
	 * template that Site Builder no longer has gives the site's layout, and
	 * a site whose own choice is gone gets the Default: a mail still goes
	 * out looking like the rest.
	 */
	public function template(string $choice): ?string
	{
		if ($choice === MailerData::LAYOUT_NONE) {
			return null;
		}

		if ($choice !== MailerData::LAYOUT_SITE) {
			$named = $this->siteBuilderTemplate($choice);
			if ($named !== null) {
				return $named;
			}
			$this->logger->warning('The email template is not in Site Builder, so the mail gets the site\'s layout', ['template' => $choice]);
		}

		$site = $this->config->mailer['layout'] ?? self::BUILT_IN;
		if (is_string($site) && $site !== '' && $site !== self::BUILT_IN) {
			$named = $this->siteBuilderTemplate($site);
			if ($named !== null) {
				return $named;
			}
			$this->logger->warning('The email template chosen in Settings → Mailer is not in Site Builder, so the mail gets the Default layout', ['template' => $site]);
		}

		return self::BUILT_IN_TEMPLATE;
	}

	/**
	 * A body as its author wrote it, made into the mail that is sent: put in
	 * its layout, with the Inky step done on the way (see wrap()).
	 *
	 * A body that is a page is its author's design: Inky's tags become
	 * tables, and the look is theirs. A fragment sent with no layout has no
	 * page around it, so Inky gives its components their look as a part of
	 * a mail.
	 *
	 * Inky is Inky 2, where a site has it. Everywhere else a body is HTML
	 * and is sent as it is written.
	 *
	 * @param string              $choice  `none`, `default` (the site's layout) or `email/<id>`
	 * @param array<string,mixed> $context `subject` and `unsubscribeUrl`, both optional
	 */
	public function compose(string $html, string $choice = MailerData::LAYOUT_SITE, array $context = []): string
	{
		if ($html === '' || self::isFullPage($html)) {
			return $this->inky->render($html);
		}

		$template = $this->template($choice);
		if ($template === null) {
			return $this->inky->build($html, $this->inkyVariables(false), true) ?? $this->inky->render($html);
		}

		return $this->wrap($html, $template, $context);
	}

	/**
	 * Put a body in a layout.
	 *
	 * @param bool|string|null    $layout  null: the site's layout around a fragment, a page left alone.
	 *                                     A choice (`none`, `default`, `email/<id>`): the same, with
	 *                                     that layout. false: leave it alone. true: the site's layout,
	 *                                     and when the body is a page take its body out first, with
	 *                                     the style blocks of its head.
	 * @param array<string,mixed> $context `subject` and `unsubscribeUrl`, both optional
	 */
	public function apply(string $html, bool|string|null $layout = null, array $context = []): string
	{
		if ($html === '' || $layout === false) {
			return $html;
		}
		if ($layout !== true && self::isFullPage($html)) {
			return $html;
		}

		$template = $this->template(is_string($layout) ? $layout : MailerData::LAYOUT_SITE);

		return $template === null ? $html : $this->wrap($html, $template, $context);
	}

	/**
	 * The body in the template, as the mail that is sent: every style block
	 * written onto the tags it matches. A template that cannot be rendered
	 * gives way to the Default layout, and a mail the Default cannot hold
	 * goes out without one: it still says what it has to say.
	 *
	 * With Inky 2 the whole page goes to Inky, body and layout together:
	 * Twig makes the page, Inky makes its tags into tables, gives the
	 * components their look and writes every style onto the tags. So a
	 * layout can use Inky's tags, and its style rules meet Inky's as rules
	 * of one page do.
	 *
	 * Without Inky 2, and for a mail it cannot build, the styles are
	 * written onto the tags here.
	 *
	 * @param array<string,mixed> $context
	 */
	private function wrap(string $html, string $template, array $context): string
	{
		foreach (array_unique([$template, self::BUILT_IN_TEMPLATE]) as $name) {
			try {
				$page = $this->page($name, $html, $context);

				return $this->inky->build($page, $this->inkyVariables(stripos($page, 'prefers-color-scheme') !== false))
					?? new CssToInlineStyles()->convert($this->inky->render($page));
			} catch (\Throwable $e) {
				$this->logger->warning('An email layout could not be rendered', ['template' => $name, 'error' => $e->getMessage()]);
			}
		}

		return $this->inky->render($html);
	}

	/**
	 * A layout template rendered around a body: the page, before any style
	 * is written onto a tag.
	 *
	 * @param array<string,mixed> $context
	 *
	 * @throws \Throwable when the template cannot be rendered, or renders nothing
	 */
	private function page(string $template, string $html, array $context): string
	{
		[$body, $styles] = self::isFullPage($html) ? $this->unwrap($html) : [$html, ''];

		$page = trim($this->twig->renderOrFail($template, $this->variables($body, $context)));
		if ($page === '') {
			throw new \RuntimeException('The layout rendered nothing.');
		}
		// Without a doctype libxml writes the HTML 4 one, and some mail
		// clients then lay the page out in quirks mode.
		if (stripos($page, '<!doctype') === false) {
			$page = "<!doctype html>\n" . $page;
		}

		return self::withStyles($page, $styles);
	}

	/**
	 * What a layout template is given.
	 *
	 * @param array<string,mixed> $context
	 *
	 * @return array<string,mixed>
	 */
	private function variables(string $body, array $context): array
	{
		$accent = $this->accent();
		$logo   = $this->logo();

		return [
			'body'           => $body,
			'subject'        => $this->text($context['subject'] ?? ''),
			'siteName'       => $this->config->displayName(),
			'showName'       => $this->showName(),
			'logo'           => $logo['url'],
			'logoWidth'      => $logo['width'],
			'logoHeight'     => $logo['height'],
			'accent'         => $accent,
			'accentText'     => self::textOn($accent),
			'accentTint'     => self::tint($accent),
			'footer'         => $this->footer(),
			'unsubscribeUrl' => $this->unsubscribeUrl($body, $this->text($context['unsubscribeUrl'] ?? '')),
		];
	}

	/**
	 * What a layout is given for a mail that shows every kind of thing a
	 * body is written with: the preview of an email template in Site Builder.
	 *
	 * @return array<string,mixed>
	 */
	public function sampleVariables(): array
	{
		return $this->variables($this->twig->renderOrFail(self::SAMPLE_BODY), [
			'subject'        => 'A sample email',
			'unsubscribeUrl' => 'https://example.com/unsubscribe',
		]);
	}

	/** A choice as the template the loader has for it, or null when Site Builder has none. */
	private function siteBuilderTemplate(string $choice): ?string
	{
		if (!self::isTemplateChoice($choice)) {
			return null;
		}

		$name = $choice . TemplateRepository::FILE_EXT;

		// Core keeps its own mail templates in a folder of the same name, and
		// the loader reads core's first. A site file named as one of them
		// (email/password-reset) is never read, so it is not a layout.
		if (is_file(TemplateRepository::reservedTemplateDir() . $name)) {
			return null;
		}

		return $this->twig->templateExists($name) ? $name : null;
	}

	/**
	 * Style blocks that came with a body that was a page, in the head of
	 * the layout's page, so a layout author does not have to know about them.
	 */
	private static function withStyles(string $page, string $styles): string
	{
		if ($styles === '') {
			return $page;
		}

		$at = stripos($page, '</head>');

		return $at === false ? $styles . "\n" . $page : substr($page, 0, $at) . $styles . "\n" . substr($page, $at);
	}

	/**
	 * What Inky 2 is told about the site's look: the accent as Inky's
	 * primary color (a button, an alert) and the text color that reads on
	 * it. `mailer.inkyVariables` adds to these, or replaces them: any theme
	 * variable Inky's styles guide lists.
	 *
	 * Inky's components turn dark for a reader in dark mode. On a page that
	 * stays light they would be dark boxes on a white sheet, so only a page
	 * with dark rules of its own gets them.
	 *
	 * @param bool $dark the mail has a dark mode of its own
	 *
	 * @return array<string,string>
	 */
	private function inkyVariables(bool $dark): array
	{
		$accent    = $this->accent();
		$variables = ['primary-color' => $accent, 'button-color' => self::textOn($accent)];
		if (!$dark) {
			$variables['dark-mode'] = 'false';
		}

		$own = $this->config->mailer['inkyVariables'] ?? [];
		foreach (is_array($own) ? $own : [] as $name => $value) {
			if (is_string($name) && $name !== '' && (is_string($value) || is_int($value) || is_float($value)) && trim((string)$value) !== '') {
				$variables[$name] = trim((string)$value);
			}
		}

		return $variables;
	}

	/**
	 * The body of a page, and the style blocks of its head.
	 *
	 * @return array{string, string}
	 */
	private function unwrap(string $html): array
	{
		$body = preg_match('~<body[^>]*>(.*)</body>~is', $html, $found) === 1 ? $found[1] : (string)preg_replace('~<!doctype[^>]*>|</?html[^>]*>|<head[^>]*>.*?</head>~is', '', $html);
		$head = preg_match('~<head[^>]*>(.*?)</head>~is', $html, $found) === 1 ? $found[1] : '';
		preg_match_all('~<style[^>]*>.*?</style>~is', $head, $styles);

		return [trim($body), implode("\n", $styles[0])];
	}

	/** The accent as #rrggbb or #rgb in lower case; the default when the setting is not a color. */
	private function accent(): string
	{
		$value = $this->config->mailer['layoutAccent'] ?? '';
		// A color field saves the hex beside its OKLCH coordinates.
		$hex = strtolower(trim($this->text(is_array($value) ? ($value['hex'] ?? '') : $value)));

		return preg_match('~^#(?:[0-9a-f]{3}|[0-9a-f]{6})$~', $hex) === 1 ? $hex : self::DEFAULT_ACCENT;
	}

	/**
	 * The three channels of a hex color, 0 to 255.
	 *
	 * @return array{int, int, int}
	 */
	private static function channels(string $hex): array
	{
		$hex = ltrim($hex, '#');
		if (strlen($hex) === 3) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		return [(int)hexdec(substr($hex, 0, 2)), (int)hexdec(substr($hex, 2, 2)), (int)hexdec(substr($hex, 4, 2))];
	}

	/** Dark or white text, whichever has the higher WCAG contrast on the color. */
	private static function textOn(string $hex): string
	{
		$linear = static function (int $channel): float {
			$value = $channel / 255;

			return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
		};
		$luminance = static fn (string $color): float => array_sum(array_map(
			static fn (int $channel, float $weight): float => $linear($channel) * $weight,
			self::channels($color),
			[0.2126, 0.7152, 0.0722],
		));
		$on = $luminance($hex);

		$withDark  = ($on + 0.05) / ($luminance(self::DARK_TEXT) + 0.05);
		$withLight = (1.0 + 0.05) / ($on + 0.05);

		return $withDark >= $withLight ? self::DARK_TEXT : self::LIGHT_TEXT;
	}

	/** The color mixed into white: the quiet background of a code. */
	private static function tint(string $hex): string
	{
		$mixed = array_map(static fn (int $channel): int => (int)round(255 - (255 - $channel) * self::TINT), self::channels($hex));

		return sprintf('#%02x%02x%02x', ...$mixed);
	}

	private function showName(): bool
	{
		return ($this->config->mailer['layoutShowName'] ?? true) !== false;
	}

	/**
	 * The site's logo as a full address, or '' for none: the Organization
	 * Logo of the SEO settings, else the site's Icon. The SEO settings are
	 * the one place a site keeps its logo, so the layout has no logo
	 * setting of its own. Anything but http(s) is not an image a mail
	 * client will load.
	 *
	 * With it, the size to show it at. A mail client that is given only a
	 * height can draw the image at the width of the file, so the layout
	 * says both, worked out from the size the image was saved with. The
	 * width is 0 when that size is not known.
	 *
	 * @return array{url: string, width: int, height: int}
	 */
	private function logo(): array
	{
		$none = ['url' => '', 'width' => 0, 'height' => self::LOGO_HEIGHT];

		try {
			$url  = $this->seo->imageUrl('organizationLogo', self::LOGO_IMAGE);
			$from = $url !== '' ? 'organizationLogo' : 'icon';
			$url  = $url !== '' ? $url : $this->seo->imageUrl('icon', self::LOGO_IMAGE);
			$size = $url === '' ? null : $this->seo->imageSize($from);
		} catch (\Throwable $e) {
			$this->logger->warning('The email layout could not read the site logo', ['error' => $e->getMessage()]);

			return $none;
		}

		if (preg_match('~^https?://[^\s"<>]+$~i', $url) !== 1) {
			return $none;
		}

		return ['url' => $url] + ($size === null ? $none : self::logoBox($size['width'], $size['height']));
	}

	/**
	 * The size a logo of $width by $height pixels is shown at: 36 pixels
	 * high, or less high when that would make it wider than 220.
	 *
	 * @return array{width: int, height: int}
	 */
	public static function logoBox(int $width, int $height): array
	{
		if ($width <= 0 || $height <= 0) {
			return ['width' => 0, 'height' => self::LOGO_HEIGHT];
		}

		$shown = (int)round(self::LOGO_HEIGHT * $width / $height);
		if ($shown <= self::LOGO_MAX_WIDTH) {
			return ['width' => max(1, $shown), 'height' => self::LOGO_HEIGHT];
		}

		return ['width' => self::LOGO_MAX_WIDTH, 'height' => max(1, (int)round(self::LOGO_MAX_WIDTH * $height / $width))];
	}

	/**
	 * The footer's lines, as plain text: the lines written in the settings,
	 * else one line of the business name and address (never a tax ID),
	 * which is the site's name when no name or address is set anywhere.
	 *
	 * @return list<string>
	 */
	private function footer(): array
	{
		$custom = self::lines($this->text($this->config->mailer['layoutFooter'] ?? ''));

		return $custom !== [] ? $custom : [implode(' · ', [$this->business->name(), ...$this->business->address()])];
	}

	/**
	 * A bulk send's unsubscribe address for the layout to print, or '': it
	 * has to be an http(s) address, and a body that links it already needs
	 * no second link under it.
	 */
	private function unsubscribeUrl(string $body, string $url): string
	{
		if ($url === '' || preg_match('~^https?://~i', $url) !== 1) {
			return '';
		}

		return str_contains(html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $url) ? '' : $url;
	}

	/** @return list<string> */
	private static function lines(string $text): array
	{
		$lines = preg_split('/\R/u', $text);

		return array_values(array_filter(array_map(trim(...), $lines === false ? [] : $lines), static fn (string $line): bool => $line !== ''));
	}

	/** A setting or a context value as text; anything that is not text is ''. */
	private function text(mixed $value): string
	{
		return is_string($value) ? $value : '';
	}
}
