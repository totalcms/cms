<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

/**
 * A query asked for text in the order PHP compares it, and the column holds
 * values PHP has no consistent order for: numbers together with words that
 * look like numbers (`9`, `10` and `5x`: 5x is before 9, 9 before 10, and 10
 * before 5x).
 *
 * Any two sorts of such values may differ, so pages worked out one at a time
 * would not add up to one list. The caller sorts the whole result once, in
 * PHP, as it did before queries ran in SQLite.
 */
final class InconsistentOrderException extends \RuntimeException
{
	public static function forColumn(string $column): self
	{
		return new self(sprintf('The values of "%s" have no consistent order as PHP compares them.', $column));
	}
}
