<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Index\Exception;

/**
 * An object of a sqlite collection could not be saved or deleted: its row
 * could not be written to the collection's database, and there the row is
 * the object.
 *
 * Never thrown for a collection of files. There the table is a copy: a row
 * that cannot be written is logged, the copy is thrown away to be rebuilt
 * from the files, and the save goes on. A save that failed after its file
 * was written would be half a save: no event, no count, and a sign-in that
 * stamps the user's last login would fail for everyone whenever the auth
 * collection's database could not be written.
 */
final class IndexWriteException extends \RuntimeException
{
	public function __construct(?\Throwable $previous = null)
	{
		parent::__construct(
			'The object could not be saved: its row could not be written to the collection\'s database. Nothing was changed.',
			0,
			$previous,
		);
	}
}
