<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

/**
 * The id of a member's review of an object. A member has one review per
 * object, so the id is worked out from who and what: a second save finds
 * the first, and two saves at once cannot make two reviews.
 */
final class ReviewId
{
	/**
	 * `r` and 16 hex digits. The four parts are joined with a byte none of
	 * them can hold, so `a/b` + `c` and `a` + `b/c` do not meet.
	 */
	public static function derive(string $targetCollection, string $targetId, string $userCollection, string $userId): string
	{
		return 'r' . substr(hash('sha1', implode("\0", [$targetCollection, $targetId, $userCollection, $userId])), 0, 16);
	}
}
