<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

/**
 * The answer to a RowQuery.
 */
final readonly class RowResult
{
	/**
	 * @param list<array<string,mixed>> $rows  the page of rows asked for
	 * @param int                       $total how many rows matched, whatever the limit
	 */
	public function __construct(public array $rows, public int $total)
	{
	}
}
