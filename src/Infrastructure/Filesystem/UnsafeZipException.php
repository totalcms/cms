<?php

declare(strict_types=1);

namespace TotalCMS\Infrastructure\Filesystem;

/**
 * UntrustedZip refused a zip, or could not read or unpack one of its entries.
 * The message is written for the person who supplied the zip; each caller
 * passes it on inside its own exception.
 */
final class UnsafeZipException extends \RuntimeException
{
	/**
	 * @param bool $writeFailed the zip was fine and the disk was not: a folder
	 *                          could not be made or a file could not be written
	 */
	private function __construct(string $message, public readonly bool $writeFailed = false)
	{
		parent::__construct($message);
	}

	public static function refused(string $message): self
	{
		return new self($message);
	}

	public static function notWritten(string $message): self
	{
		return new self($message, true);
	}
}
