<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Exception;

/**
 * What the caller sent cannot be stored: a rating off the scale, text that
 * is too long. The routes answer 422 with this message.
 */
final class EngagementValidationException extends \DomainException implements Refusal
{
	#[\Override]
	public function status(): int
	{
		return 422;
	}
}
