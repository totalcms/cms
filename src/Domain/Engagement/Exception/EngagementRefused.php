<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Exception;

/**
 * The caller may not do this: not signed in (401), not allowed (403), or
 * there is nothing there (404).
 */
final class EngagementRefused extends \DomainException implements Refusal
{
	public function __construct(string $message, private readonly int $status = 403)
	{
		parent::__construct($message);
	}

	#[\Override]
	public function status(): int
	{
		return $this->status;
	}
}
