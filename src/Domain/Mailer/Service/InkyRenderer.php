<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mailer\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

use function Pinky\transformString;

/**
 * The Inky step of the mailer: layout tags (container, row, columns,
 * button, ...) become the tables mail clients need. Plain HTML passes through.
 *
 * Two engines can do it. Pinky (Inky 1, in PHP) ships with core and always
 * works. Inky 2 (foundation/inky) is used when a site has installed it and
 * it runs in this PHP process. A mail is never lost to the choice: whatever
 * Inky 2 cannot do, Pinky does, and if Pinky fails the HTML is sent as it is.
 *
 * `mailer.inkyEngine` is `auto` (Inky 2 when it runs), `pinky` (never ask
 * Inky 2) or `inky2` (the same choice as auto, and a warning when it cannot
 * be honored).
 */
final class InkyRenderer
{
	public const string AUTO  = 'auto';
	public const string PINKY = 'pinky';
	public const string INKY2 = 'inky2';

	private LoggerInterface $logger;

	/** Whether Inky 2 was asked yet: once per process, so a host without its library pays for one failed load. */
	private bool $probed = false;

	/** Why Inky 2 cannot run here, once asked; null when it can. */
	private ?string $unusable = null;

	private string $version = '';

	/** @var array<string,true> the warnings already logged in this process */
	private array $warned = [];

	public function __construct(
		private readonly Config $config,
		private readonly Inky2 $inky2,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::Email);
	}

	public function render(string $html): string
	{
		if ($html === '') {
			return '';
		}
		if ($this->engine() === self::INKY2) {
			try {
				return $this->inky2->transform($html);
			} catch (\Throwable $e) {
				$this->warnOnce('body', 'Inky 2 failed on an email, so Pinky rendered it', $this->reasonOf($e));
			}
		}

		return $this->pinky($html);
	}

	/** The engine that renders mail in this process: `inky2` or `pinky`. */
	public function engine(): string
	{
		return $this->setting() !== self::PINKY && $this->unusableReason() === null ? self::INKY2 : self::PINKY;
	}

	/** `mailer.inkyEngine`, read when it is needed: `auto`, `pinky` or `inky2`. */
	public function setting(): string
	{
		$setting = $this->config->mailer['inkyEngine'] ?? self::AUTO;

		return in_array($setting, [self::PINKY, self::INKY2], true) ? $setting : self::AUTO;
	}

	/**
	 * What the Server Check page and `tcms check` are told. `badge`, `level`
	 * and `note` are for the page: the engine's name, the color of its badge
	 * (`success` for Inky 2 at work, `muted` for Pinky by choice or default,
	 * `warning` for Pinky standing in for an Inky 2 the site asked for) and
	 * the sentence beside it.
	 *
	 * @return array{engine:string,setting:string,installed:bool,version:string,reason:?string,badge:string,level:string,note:string}
	 */
	public function status(): array
	{
		$setting   = $this->setting();
		$engine    = $this->engine();
		$installed = $this->inky2->installed();
		// Pinned to Pinky, Inky 2 is never asked, so there is no reason to give.
		$reason    = $setting === self::PINKY || !$installed ? null : $this->unusableReason();
		$status    = ['engine' => $engine, 'setting' => $setting, 'installed' => $installed, 'version' => '', 'reason' => $reason];

		if ($engine === self::INKY2) {
			return ['version' => $this->version, 'badge' => 'Inky 2', 'level' => 'success', 'note' => $this->version] + $status;
		}
		$wanted = $reason !== null || $setting === self::INKY2;

		return $status + ['badge' => 'Pinky', 'level' => $wanted ? 'warning' : 'muted', 'note' => match (true) {
			$setting === self::PINKY => 'Chosen in Settings → Mailer.',
			$reason !== null         => "Inky 2 is installed but cannot run here: {$reason}",
			$setting === self::INKY2 => 'Inky 2 is chosen in Settings → Mailer but is not installed.',
			default                  => 'Inky 2 is not installed.',
		}];
	}

	/** The status in one line. */
	public function summary(): string
	{
		$status = $this->status();
		if ($status['engine'] === self::INKY2) {
			return $status['version'] === '' ? 'Inky 2' : "Inky 2 ({$status['version']})";
		}

		return 'Pinky (Inky 1)' . ($status['setting'] === self::PINKY ? ', ' . lcfirst($status['note']) : '. ' . $status['note']);
	}

	/** Why Inky 2 cannot render here, or null when it can. Asks the package once per process. */
	private function unusableReason(): ?string
	{
		if (!$this->inky2->installed()) {
			if ($this->setting() === self::INKY2) {
				$this->warnOnce('missing', 'Inky 2 is chosen for email but is not installed, so Pinky renders it', 'composer require foundation/inky');
			}

			return 'foundation/inky is not installed.';
		}
		if (!$this->probed) {
			$this->probed   = true;
			$this->unusable = $this->probe();
			if ($this->unusable !== null) {
				$this->warnOnce('probe', 'Inky 2 is installed but cannot run here, so Pinky renders email', $this->unusable);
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

	private function pinky(string $html): string
	{
		try {
			return (string)transformString($html)->saveHTML();
		} catch (\Throwable $e) {
			$this->logger->warning('Inky processing failed, returning original HTML', [
				'error' => $e->getMessage(),
			]);

			return $html;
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
