<?php

declare(strict_types=1);

namespace TotalCMS\Infrastructure\Filesystem;

/**
 * DirectorySwap could not put the new directory in place. The caller words
 * the refusal for what it was installing.
 */
final class DirectorySwapException extends \RuntimeException
{
	/**
	 * @param bool        $movedAside whether the directory that was there got out of the way; false means nothing was changed
	 * @param string|null $keptBackup where the previous directory still is, when it could not be put back
	 */
	public function __construct(
		string $message,
		public readonly bool $movedAside,
		public readonly ?string $keptBackup = null,
		?\Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}
}
