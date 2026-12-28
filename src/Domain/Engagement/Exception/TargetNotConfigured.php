<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Exception;

use TotalCMS\Domain\Engagement\Data\ResponseKind;

/**
 * The object is there, but none of its fields takes responses from the
 * collection named (or more than one does, or the field is missing a
 * setting it needs). The routes answer 403 with this message.
 */
final class TargetNotConfigured extends \DomainException implements Refusal
{
	public function __construct(ResponseKind $kind)
	{
		parent::__construct(match ($kind) {
			ResponseKind::Review  => 'This object does not take reviews here.',
			ResponseKind::Comment => 'This object does not take comments here.',
		});
	}

	#[\Override]
	public function status(): int
	{
		return 403;
	}
}
