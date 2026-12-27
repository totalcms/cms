<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mailer\Service;

use Psr\Log\LoggerInterface;
use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;
use TotalCMS\Domain\Commerce\Service\CommerceSettings;
use TotalCMS\Domain\Seo\Service\SeoSettingsLoader;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

/**
 * The one look of every mail a site sends: the body of a mail is put in a
 * shared page (EmailLayoutMarkup), so a receipt, a password reset and an
 * extension's notice look like they come from the same place.
 *
 * A body is a fragment: a heading, paragraphs, and a few classes for a
 * button, detail rows, a code and a note. A body that is a page already
 * (it has a doctype, an html or a body tag) is the author's own design and
 * is sent as it is. So is a mail whose template has Layout set to None,
 * and every mail when Settings → Mailer → Email Layout is off.
 *
 * Not final, so a test can stand in for it.
 */
class EmailLayout
{
	/** The button color of a site that has chosen none. */
	public const string DEFAULT_ACCENT = '#2563eb';

	/** What a logo is asked for: twice the 36px it is shown at, as a PNG every mail client draws. */
	public const array LOGO_IMAGE = ['h' => 72, 'fit' => 'max', 'fm' => 'png'];

	private const string DARK_TEXT = '#1c1917';

	private const string LIGHT_TEXT = '#ffffff';

	/** How much of the accent is in the background of a code; the rest is white. */
	private const float TINT = 0.08;

	private readonly LoggerInterface $logger;

	public function __construct(
		private readonly Config $config,
		private readonly InkyRenderer $inky,
		private readonly SeoSettingsLoader $seo,
		private readonly CommerceSettings $commerce,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::Email);
	}

	/** Whether the site puts its mails in the layout at all (Settings → Mailer). */
	public function enabled(): bool
	{
		return ($this->config->mailer['layout'] ?? true) !== false;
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
	 * A body as its author wrote it, made into the mail that is sent: the
	 * Inky step, then the layout. Whether the body is a fragment is asked
	 * before the Inky step, because Pinky hands a fragment back as a page.
	 *
	 * @param bool                $allowed false when the mail's template has Layout set to None
	 * @param array<string,mixed> $context `subject` and `unsubscribeUrl`, both optional
	 */
	public function compose(string $html, bool $allowed = true, array $context = []): string
	{
		$wrap = $allowed && $this->enabled() && $html !== '' && !self::isFullPage($html);
		$html = $this->inky->render($html);

		return $wrap ? $this->apply($html, true, $context) : $html;
	}

	/**
	 * Put a body in the layout.
	 *
	 * @param bool|null           $layout  null: wrap a fragment, leave a page alone.
	 *                                     false: leave it alone. true: wrap it, and
	 *                                     when it is a page take its body out first
	 *                                     (the caller knows it was a fragment before
	 *                                     Pinky made a page of it).
	 * @param array<string,mixed> $context `subject` and `unsubscribeUrl`, both optional
	 */
	public function apply(string $html, ?bool $layout = null, array $context = []): string
	{
		if ($html === '' || $layout === false || !$this->enabled()) {
			return $html;
		}

		$isPage = self::isFullPage($html);
		if ($layout === null && $isPage) {
			return $html;
		}

		try {
			[$body, $styles] = $isPage ? $this->unwrap($html) : [$html, ''];
			$accent          = $this->accent();

			$page = EmailLayoutMarkup::page([
				'title'  => $this->text($context['subject'] ?? ''),
				'name'   => $this->showName() ? $this->config->displayName() : '',
				'logo'   => $this->logo(),
				'body'   => $body,
				'footer' => $this->footer($body, $this->text($context['unsubscribeUrl'] ?? '')),
				'styles' => $styles,
			]);

			return new CssToInlineStyles()->convert($page, EmailLayoutMarkup::styles($accent, self::textOn($accent), self::tint($accent)));
		} catch (\Throwable $e) {
			// A mail without the layout still says what it has to say.
			$this->logger->warning('The email layout failed, so the mail goes out without it', ['error' => $e->getMessage()]);

			return $html;
		}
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
	 */
	private function logo(): string
	{
		try {
			$logo = $this->seo->imageUrl('organizationLogo', self::LOGO_IMAGE) ?: $this->seo->imageUrl('icon', self::LOGO_IMAGE);
		} catch (\Throwable $e) {
			$this->logger->warning('The email layout could not read the site logo', ['error' => $e->getMessage()]);

			return '';
		}

		return preg_match('~^https?://[^\s"<>]+$~i', $logo) === 1 ? $logo : '';
	}

	/**
	 * The footer as markup: the lines written in the settings, else the
	 * business name and address of the store on one line (never its tax
	 * ID), which is the site's name when the store has set neither. A bulk
	 * send's unsubscribe link follows, unless the body has it already.
	 */
	private function footer(string $body, string $unsubscribeUrl): string
	{
		$e      = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
		$custom = self::lines($this->text($this->config->mailer['layoutFooter'] ?? ''));

		$footer = $custom !== []
			? implode('<br>', array_map($e, $custom))
			: $e(implode(' · ', [$this->commerce->businessName(), ...$this->commerce->businessAddress()]));

		if ($unsubscribeUrl !== '' && preg_match('~^https?://~i', $unsubscribeUrl) === 1 && !str_contains(html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $unsubscribeUrl)) {
			$footer .= '<br><a href="' . $e($unsubscribeUrl) . '">Unsubscribe</a>';
		}

		return $footer;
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
