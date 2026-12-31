<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mailer\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

/**
 * The Inky step of the mailer: layout tags (container, row, columns,
 * button, ...) become the tables mail clients need, with Inky's look.
 *
 * Inky 2 (foundation/inky) does it, on a site that has installed the
 * package and whose PHP lets it run. Core does not ship an Inky of its own:
 * everywhere else an email is HTML, sent as it is written, and an Inky tag
 * in it stays a tag. That is said once in the email log, and on the Server
 * Check page (see InkyStatus).
 *
 * A mail's theme is Sass: the email theme (see EmailLayout), and any
 * `<style type="text/scss">` block in the layout or the body, which sets
 * Inky's variables for that mail. Only Inky's build reads Sass, so a block
 * is taken out of every mail the build did not make, and a mail whose Sass
 * Inky refuses is built again with less of it.
 *
 * A mail is never lost to it: what Inky 2 cannot do is sent as written.
 */
final class InkyRenderer
{
	/**
	 * A tag only Inky reads. `center`, `menu` and `blockquote` are HTML
	 * too, and a `button` is Inky's when it has an `href`.
	 */
	private const string INKY_TAG = '~<(?:(?:container|row|columns?|spacer|callout|wrapper|block-grid|h-line|divider|alert|card|preheader|inky)(?=[\s>/])|button\s[^>]*\bhref\s*=)~i';

	/** A Sass block: the theme of a mail, which only Inky's build reads. */
	private const string SASS_BLOCK = '~<style\b[^>]*\btype\s*=\s*(["\']?)text/scss\1[^>]*>.*?</style>[ \t]*\n?~is';

	private const string SASS_REFUSED = 'Inky 2 could not build an email with its Sass blocks, so it is built without them';

	private const string THEME_REFUSED = 'Inky 2 could not build an email with the default email theme, so it is built without a theme';

	private const string BUILD_REFUSED = 'Inky 2 could not build an email, so it is sent without Inky\'s styles';

	/** How many notes are kept for a preview: a process that sends mail never takes them. */
	private const int NOTES_KEPT = 20;

	private LoggerInterface $logger;

	/** Whether Inky 2 was asked yet: once per process, so a host without its library pays for one failed load. */
	private bool $probed = false;

	/** Why Inky 2 cannot run here, once asked; null when it can. */
	private ?string $unusable = null;

	private string $version = '';

	/** @var array<string,true> the warnings already logged in this process */
	private array $warned = [];

	/** @var array<string,true> what the builds had to say since the notes were last taken */
	private array $notes = [];

	public function __construct(
		private readonly Inky2 $inky2,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::Email);
	}

	/** Whether the HTML has a tag that only Inky makes something of. */
	public static function hasInkyTags(string $html): bool
	{
		return preg_match(self::INKY_TAG, $html) === 1;
	}

	/**
	 * Sass as a block of a mail. A style tag in the Sass is taken out: it
	 * would end the block, and the rest would be text in the mail.
	 */
	public static function sassBlock(string $sass): string
	{
		$sass = trim(preg_replace('~</?style\b[^>]*>~i', '', $sass) ?? '');

		return $sass === '' ? '' : "<style type=\"text/scss\">\n" . $sass . "\n</style>\n";
	}

	/** The HTML without its Sass blocks: nothing but Inky's build can use one. */
	public static function withoutSass(string $html): string
	{
		return stripos($html, 'text/scss') === false ? $html : (preg_replace(self::SASS_BLOCK, '', $html) ?? $html);
	}

	/**
	 * Inky's tags made into tables, and nothing more: no style is added or
	 * written onto a tag. For a body that is a page of its author's own
	 * design, and for a mail build() could not finish. A Sass block is
	 * taken out: no mail client reads one.
	 *
	 * Where Inky 2 does not run the HTML comes back as it is, without its
	 * Sass blocks.
	 */
	public function render(string $html): string
	{
		$html = self::withoutSass($html);
		if ($html === '') {
			return '';
		}
		if ($this->runs()) {
			try {
				return $this->inky2->transform($html);
			} catch (\Throwable $e) {
				$this->warnOnce('body', 'Inky 2 failed on an email, so it is sent as written', $this->reasonOf($e));
			}

			return $html;
		}
		if (self::hasInkyTags($html)) {
			$this->warnOnce('tags', 'An email uses Inky tags and Inky 2 does not run here, so they are sent as written', (string)$this->unusableReason());
		}

		return $html;
	}

	/**
	 * A mail as Inky 2 builds it: its tags made into tables, Inky's look on
	 * the page, the text and the components (a part of a mail: on the
	 * components only), and every style of the page written onto the tags. Given the
	 * whole page, layout and all, so a layout can use Inky's tags too and its
	 * style rules meet Inky's in one cascade.
	 *
	 * A Sass block in the HTML sets Inky's variables for this mail, and its
	 * values win over `$variables`. `$theme` is the default email theme: it
	 * is written after the mail's own blocks, since its values are Sass
	 * defaults and its rules follow what the blocks set.
	 *
	 * Inky refuses the whole mail for one mistake in its Sass. A mail it
	 * refuses is built again with the default theme alone, and then with no
	 * theme: it goes out with Inky's look either way.
	 *
	 * Null when Inky 2 does not run here, or could not build this mail: the
	 * caller then takes render(), and writes the styles onto the tags itself.
	 * Why a build failed and what Inky warned of are logged, and kept for a
	 * preview to show (see takeNotes()).
	 *
	 * @param array<string,string> $variables Inky theme variables, such as `primary-color`
	 * @param bool                 $fragment  the HTML is a part of a mail, with no page around it
	 * @param string               $theme     the default email theme, as Sass
	 */
	public function build(string $html, array $variables = [], bool $fragment = false, string $theme = ''): ?string
	{
		if ($html === '' || !$this->runs()) {
			return null;
		}

		$plain = self::withoutSass($html);
		$theme = self::sassBlock($theme);

		$tries = [];
		if ($plain !== $html) {
			$tries[] = [self::withTheme($html, $theme), self::SASS_REFUSED];
		}
		if ($theme !== '') {
			$tries[] = [self::withTheme($plain, $theme), self::THEME_REFUSED];
		}
		$tries[] = [$plain, self::BUILD_REFUSED];

		foreach ($tries as [$mail, $refused]) {
			$built = $this->attempt($mail, $variables, $fragment, $refused);
			if ($built !== null) {
				return $built;
			}
		}

		return null;
	}

	/** The theme as the last Sass block of a mail: at the end of its body, or of a mail that has none. */
	private static function withTheme(string $html, string $theme): string
	{
		if ($theme === '') {
			return $html;
		}

		$at = strripos($html, '</body>');

		return $at === false ? $html . "\n" . $theme : substr($html, 0, $at) . $theme . substr($html, $at);
	}

	/**
	 * What the builds had to say since this was last asked: why one failed,
	 * with the line Inky names, and Inky's warnings. For a preview, which
	 * shows them to the author; asking empties the list.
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
	 * One build, or null with the reason logged and noted.
	 *
	 * @param array<string,string> $variables
	 * @param string               $refused   what happens to the mail when this build fails
	 */
	private function attempt(string $html, array $variables, bool $fragment, string $refused): ?string
	{
		try {
			$build = $this->inky2->build($html, $variables, $fragment);
		} catch (\Throwable $e) {
			$reason = $this->reasonOf($e);
			$this->note($refused . ":\n" . $reason);
			$this->warnOnce($refused . $reason, $refused, $reason);

			return null;
		}

		foreach ($build->warnings as $warning) {
			$this->note($warning);
			$this->warnOnce('warning' . $warning, 'Inky 2 built an email with a warning', $warning);
		}

		return $build->html;
	}

	private function note(string $note): void
	{
		if (count($this->notes) < self::NOTES_KEPT) {
			$this->notes[$note] = true;
		}
	}

	/** Whether Inky 2 lays out email in this process. */
	public function runs(): bool
	{
		return $this->unusableReason() === null;
	}

	/**
	 * Where Inky 2 stands in this process. `reason` is why it does not run
	 * although it is installed, and null otherwise.
	 *
	 * @return array{runs:bool,installed:bool,version:string,reason:?string}
	 */
	public function state(): array
	{
		$installed = $this->inky2->installed();
		$runs      = $this->runs();

		return ['runs' => $runs, 'installed' => $installed, 'version' => $runs ? $this->version : '', 'reason' => $installed ? $this->unusableReason() : null];
	}

	/** Why Inky 2 cannot render here, or null when it can. Asks the package once per process. */
	private function unusableReason(): ?string
	{
		if (!$this->inky2->installed()) {
			return 'foundation/inky is not installed.';
		}
		if (!$this->probed) {
			$this->probed   = true;
			$this->unusable = $this->probe();
			if ($this->unusable !== null) {
				$this->warnOnce('probe', 'Inky 2 is installed but cannot run here, so Inky tags in an email are sent as written', $this->unusable);
			}
		}

		return $this->unusable;
	}

	/** The cheap question first, then one real call: only that finds a missing native library. */
	private function probe(): ?string
	{
		try {
			$reason = $this->inky2->whyUnavailable();
			if ($reason !== null) {
				return $reason;
			}
			$this->version = $this->inky2->version();

			return null;
		} catch (\Throwable $e) {
			return $this->reasonOf($e);
		}
	}

	private function reasonOf(\Throwable $e): string
	{
		return $e->getMessage() !== '' ? $e->getMessage() : $e::class;
	}

	private function warnOnce(string $key, string $message, string $reason): void
	{
		if (isset($this->warned[$key])) {
			return;
		}
		$this->warned[$key] = true;
		$this->logger->warning($message, ['reason' => $reason]);
	}
}
