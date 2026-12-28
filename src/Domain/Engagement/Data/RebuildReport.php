<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Data;

/**
 * What a rebuild of one response collection's aggregates did.
 */
final readonly class RebuildReport
{
	/**
	 * @param int $updated   objects whose stored aggregate was wrong and has been written
	 * @param int $unchanged objects whose stored aggregate was already right
	 * @param int $orphans   responses whose object no longer exists
	 * @param int $pruned    orphans that were deleted
	 */
	public function __construct(
		public int $updated = 0,
		public int $unchanged = 0,
		public int $orphans = 0,
		public int $pruned = 0,
	) {
	}
}
