<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Exception;

/**
 * The object a review or comment names is not there, or is a draft. The
 * routes answer 404 with this message.
 */
final class TargetNotFound extends \DomainException implements Refusal
{
	public function __construct(string $message = 'Not found.')
	{
		parent::__construct($message);
	}

	#[\Override]
	public function status(): int
	{
		return 404;
	}
}
