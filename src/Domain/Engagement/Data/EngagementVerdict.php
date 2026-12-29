<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Data;

/**
 * What the listeners of a guard event (`ratings.before_write`,
 * `comments.before_write`) decide about a review or comment that is about
 * to be written. It starts as "go ahead"; a listener refuses by calling
 * {@see deny()}, and the first refusal is the one the visitor is told.
 */
final class EngagementVerdict
{
	private bool $denied = false;

	private string $message;

	/**
	 * @param string $default the message of a refusal that gives none
	 */
	public function __construct(private readonly string $default)
	{
		$this->message = $default;
	}

	public static function forReview(): self
	{
		return new self('Your review was not accepted.');
	}

	public static function forComment(): self
	{
		return new self('Your comment was not accepted.');
	}

	/**
	 * Refuse the write. $message is shown to the visitor; leave it empty for
	 * the default. A second call changes nothing.
	 */
	public function deny(string $message = ''): void
	{
		if ($this->denied) {
			return;
		}

		$this->denied  = true;
		$this->message = trim($message) === '' ? $this->default : $message;
	}

	public function denied(): bool
	{
		return $this->denied;
	}

	/** The refusal's message; the default until a listener gives one. */
	public function message(): string
	{
		return $this->message;
	}
}
