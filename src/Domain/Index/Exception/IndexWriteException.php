<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Index\Exception;

/**
 * An object file was written but its row in the collection's table was not.
 *
 * The object is saved: reading it by id returns the new data. Listings do
 * not show the change until the row is written, which saving again or
 * `tcms repair:index` does. Reported and not swallowed, because a save that
 * quietly left a stale listing would hide the fault that caused it (a full
 * disk, a database locked past its timeout).
 */
final class IndexWriteException extends \RuntimeException
{
	public function __construct(?\Throwable $previous = null)
	{
		parent::__construct(
			'The object was saved, but its index row could not be written. Save it again, or run tcms repair:index.',
			0,
			$previous,
		);
	}
}
