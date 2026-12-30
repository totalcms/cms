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
 * A mail is never lost to it: what Inky 2 cannot do is sent as written.
 */
final class InkyRenderer
{
	/**
	 * A tag only Inky reads. `center`, `menu` and `blockquote` are HTML
	 * too, and a `button` is Inky's when it has an `href`.
	 */
	private const string INKY_TAG = '~<(?:(?:container|row|columns?|spacer|callout|wrapper|block-grid|h-line|divider|alert|card|preheader|inky)(?=[\s>/])|button\s[^>]*\bhref\s*=)~i';

	private LoggerInterface $logger;

	/** Whether Inky 2 was asked yet: once per process, so a host without its library pays for one failed load. */
	private bool $probed = false;

	/** Why Inky 2 cannot run here, once asked; null when it can. */
	private ?string $unusable = null;

	private string $version = '';

	/** @var array<string,true> the warnings already logged in this process */
	private array $warned = [];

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
	 * Inky's tags made into tables, and nothing more: no style is added or
	 * written onto a tag. For a body that is a page of its author's own
	 * design, and for a mail build() could not finish.
	 *
	 * Where Inky 2 does not run the HTML comes back as it is.
	 */
	public function render(string $html): string
	{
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
	 * the components (a callout's border, an alert's color, a divider's
	 * line), and every style of the page written onto the tags. Given the
	 * whole page, layout and all, so a layout can use Inky's tags too and its
	 * style rules meet Inky's in one cascade.
	 *
	 * Null when Inky 2 does not run here, or could not build this mail: the
	 * caller then takes render(), and writes the styles onto the tags itself.
	 *
	 * @param array<string,string> $variables Inky theme variables, such as `primary-color`
	 * @param bool                 $fragment  the HTML is a part of a mail, with no page around it
	 */
	public function build(string $html, array $variables = [], bool $fragment = false): ?string
	{
		if ($html === '' || !$this->runs()) {
			return null;
		}

		try {
			return $this->inky2->build($html, $variables, $fragment);
		} catch (\Throwable $e) {
			$this->warnOnce('build', 'Inky 2 could not build an email, so it is sent without Inky\'s styles', $this->reasonOf($e));
		}

		return null;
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
