<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mailer\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Template\Repository\TemplateRepository;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Utils\Color\Colors\HexRgb;

/**
 * The email theme: the look of every mail that Inky 2 builds with its look.
 * The page, the text (headings, paragraphs, links) and Inky's components
 * (a button, a callout, the grid) take their look from Inky's variables,
 * and the theme is Sass that sets them. Twig runs over it first.
 *
 * There are two. Core's own holds the look of the Default layout. The
 * site's own is the email template named `theme` in Site Builder. A
 * mail gets both: the site's is its first Sass block, so a block of the
 * layout or of the body is read after it and wins, and core's is written
 * last with every value a Sass default. So the site's file holds only what
 * the site changes, and core's rules follow what was set.
 *
 * A mistake in a theme never loses a mail: the site's is left out when
 * Twig cannot render it, and the build is tried again without the Sass it
 * refused (InkyRenderer).
 */
final class EmailTheme
{
	/** The accent of a site that has chosen none. */
	public const string DEFAULT_ACCENT = '#2563eb';

	/** Core's email theme, as the Twig loader names it. */
	public const string TEMPLATE = 'email/layouts/theme.twig';

	/** The site's own email theme: the email template of Site Builder with this name. It is no layout. */
	public const string SITE_THEME = 'email/theme';

	/** What a site's own email theme starts with: the words above the list of variables. */
	private const string STARTER = 'email/layouts/theme-starter.twig';

	private const string SITE_THEME_REFUSED = 'The email theme of this site could not be rendered, so email is built with the default theme only';

	private const string UNUSED = 'Inky 2 does not run on this site, so no email uses this theme';

	private const string DARK_TEXT = '#1c1917';

	private const string LIGHT_TEXT = '#ffffff';

	/** How much of the accent is in the background of a code; the rest is white. */
	private const float TINT = 0.08;

	private readonly LoggerInterface $logger;

	/** @var array<string,true> what there is to say about the site's theme since the notes were last taken */
	private array $notes = [];

	public function __construct(
		private readonly Config $config,
		private readonly InkyRenderer $inky,
		private readonly TwigEngine $twig,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::Email);
	}

	/**
	 * What the email theme of a site starts as, for the template made in
	 * Site Builder: every variable of core's theme, each switched off. The
	 * site switches on what it changes, and the rest stay core's.
	 */
	public static function starterSource(): string
	{
		$folder = TemplateRepository::reservedTemplateDir();
		$theme  = (string)file_get_contents($folder . self::TEMPLATE);
		// The list of variables, without the words above it.
		$list = preg_match('~\{# variables #\}\n(.*)$~s', $theme, $found) === 1 ? $found[1] : '';
		$off  = (string)preg_replace('~^(\$[a-z0-9-]+: .+) !default;$~m', '// $1;', $list);

		return (string)file_get_contents($folder . self::STARTER) . trim($off) . "\n";
	}

	/**
	 * What a theme is given, core's and the site's: a part of what a layout
	 * gets.
	 *
	 * @return array{siteName:string,accent:string,accentText:string,accentTint:string}
	 */
	public function variables(): array
	{
		$accent = $this->accent();

		return [
			'siteName'   => $this->config->displayName(),
			'accent'     => $accent,
			'accentText' => HexRgb::of($accent)->readable(HexRgb::of(self::DARK_TEXT), HexRgb::of(self::LIGHT_TEXT))->hex(),
			'accentTint' => HexRgb::of($accent)->mixedInto(HexRgb::of('#ffffff'), self::TINT)->hex(),
		];
	}

	/**
	 * Inky 2's build of a mail, with the theme. Null where Inky 2 does not
	 * run, or cannot build this mail.
	 *
	 * @param string|null $siteSass Sass to build with in place of the site's own theme: one that is not saved yet
	 */
	public function build(string $html, bool $fragment, ?string $siteSass = null): ?string
	{
		if (!$this->inky->runs()) {
			return null;
		}

		$variables = $this->variables();

		return $this->inky->build(
			self::withSiteTheme($html, $siteSass ?? $this->siteTheme($variables)),
			$this->inkyVariables($variables, !$fragment && self::turnsDark($html)),
			$fragment,
			$this->coreTheme($variables),
		);
	}

	/**
	 * The source of a site's theme that is not saved yet, as Sass: what
	 * Site Builder previews while the theme is edited.
	 *
	 * @throws \Throwable when Twig cannot render it
	 */
	public function unsaved(string $source): string
	{
		if (!$this->inky->runs()) {
			$this->notes[self::UNUSED] = true;
		}

		return $this->twig->renderWithOverride(self::SITE_THEME . TemplateRepository::FILE_EXT, $source, $this->variables());
	}

	/**
	 * What there is to say about the site's theme since this was last
	 * asked: that it could not be rendered, or that no email uses it.
	 *
	 * @return list<string>
	 */
	public function takeNotes(): array
	{
		$notes       = array_keys($this->notes);
		$this->notes = [];

		return $notes;
	}

	/**
	 * Core's theme, as Sass.
	 *
	 * @param array<string,string> $variables
	 */
	private function coreTheme(array $variables): string
	{
		try {
			return $this->twig->renderOrFail(self::TEMPLATE, $variables);
		} catch (\Throwable $e) {
			$this->logger->warning('The default email theme could not be rendered', ['error' => $e->getMessage()]);

			return '';
		}
	}

	/**
	 * The site's own theme, as Sass: '' when it has none, or when Twig
	 * cannot render it.
	 *
	 * @param array<string,string> $variables
	 */
	private function siteTheme(array $variables): string
	{
		$name = self::SITE_THEME . TemplateRepository::FILE_EXT;
		if (!$this->twig->templateExists($name)) {
			return '';
		}

		try {
			return $this->twig->renderOrFail($name, $variables);
		} catch (\Throwable $e) {
			$note = self::SITE_THEME_REFUSED . ":\n" . $e->getMessage();
			// Once for each mistake: a bulk send builds thousands of mails with the same theme.
			if (!isset($this->notes[$note])) {
				$this->logger->warning(self::SITE_THEME_REFUSED, ['error' => $e->getMessage()]);
			}
			$this->notes[$note] = true;

			return '';
		}
	}

	/** The site's theme as the first Sass block of a mail: in its head, or before a mail that has none. */
	private static function withSiteTheme(string $html, string $sass): string
	{
		$block = InkyRenderer::sassBlock($sass);
		if ($block === '') {
			return $html;
		}
		if (preg_match('~<head\b[^>]*>~i', $html, $head, PREG_OFFSET_CAPTURE) !== 1) {
			return $block . $html;
		}

		$at = $head[0][1] + strlen($head[0][0]);

		return substr($html, 0, $at) . $block . substr($html, $at);
	}

	/**
	 * Whether a page is made for a reader in dark mode: it says so in a
	 * color-scheme meta tag, or has dark rules of its own. Inky's components
	 * turn dark for such a reader, and on a page that stays light they would
	 * be dark boxes on a white sheet, so only a page like this gets them.
	 */
	private static function turnsDark(string $html): bool
	{
		return stripos($html, 'prefers-color-scheme') !== false
			|| preg_match('~<meta\s[^>]*name\s*=\s*["\']?(?:supported-)?color-schemes?["\'\s][^>]*\bdark\b~i', $html) === 1;
	}

	/**
	 * What Inky 2 is told beside the theme, before any Sass block is read:
	 * the accent as its primary color and the text color that reads on it.
	 * So they reach a mail that had to be built without its theme, and a
	 * theme can use and change them.
	 *
	 * @param array<string,string> $variables
	 * @param bool                 $dark      the mail has a dark mode of its own
	 *
	 * @return array<string,string>
	 */
	private function inkyVariables(array $variables, bool $dark): array
	{
		$inky = ['primary-color' => $variables['accent'], 'button-color' => $variables['accentText']];
		if (!$dark) {
			$inky['dark-mode'] = 'false';
		}

		return $inky;
	}

	/** The accent as #rrggbb or #rgb in lower case; the default when the setting is not a color. */
	private function accent(): string
	{
		$value = $this->config->mailer['layoutAccent'] ?? '';
		// A color field saves the hex beside its OKLCH coordinates.
		$value = is_array($value) ? ($value['hex'] ?? '') : $value;
		$hex   = strtolower(trim(is_string($value) ? $value : ''));

		return preg_match('~^#(?:[0-9a-f]{3}|[0-9a-f]{6})$~', $hex) === 1 ? $hex : self::DEFAULT_ACCENT;
	}
}
