<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Data;

use TotalCMS\Domain\Engagement\Service\EngagementTargetResolver;

/**
 * The three fields kept from a reviews collection. They are one engine
 * under three names, as `price` is a number field with its settings made:
 * the name says what a member gives, so the author of a schema picks the
 * one they mean and the routes hold a member to it.
 */
enum RatingFieldType: string
{
	/** One tap: a value of 1 on a scale of 1. */
	case Like = 'like';

	/** A value on the field's scale, and nothing else. */
	case Rating = 'rating';

	/** A value with a title and words, which a moderator may hold. */
	case Reviews = 'reviews';

	/** Whether a member may send a title and words with the value. */
	public function takesWords(): bool
	{
		return $this === self::Reviews;
	}

	/**
	 * The top of the field's scale from its `max` setting, or null when the
	 * setting gives none. A like has no setting to read: its scale is 1.
	 */
	public function scale(mixed $max): ?int
	{
		return $this === self::Like ? 1 : EngagementTargetResolver::scale($max);
	}

	/** @return list<string> */
	public static function names(): array
	{
		return array_column(self::cases(), 'value');
	}
}
