<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Exception;

use TotalCMS\Domain\Engagement\Data\EngagementKind;

/**
 * The object is there, but none of its fields takes reviews or comments from the
 * collection named (or more than one does, or the field is missing a
 * setting it needs). The routes answer 403 with this message.
 */
final class TargetNotConfigured extends \DomainException implements Refusal
{
	public function __construct(EngagementKind $kind)
	{
		parent::__construct(match ($kind) {
			EngagementKind::Review  => 'This object does not take reviews here.',
			EngagementKind::Comment => 'This object does not take comments here.',
		});
	}

	#[\Override]
	public function status(): int
	{
		return 403;
	}
}
