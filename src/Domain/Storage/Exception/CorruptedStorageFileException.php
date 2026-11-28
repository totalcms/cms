<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Exception;

/**
 * A stored file exists but cannot be read: a JSON file that cannot be decoded,
 * or a collection's database that SQLite will not open.
 *
 * Raised in place of the serializer's own NotEncodableValueException, whose
 * message is a bare "Syntax error" with no indication of which file is at
 * fault. Being a type of ours also lets callers that must not fail — a boolean
 * "does this exist?" — recognise a corrupt file and answer, instead of
 * propagating a vendor exception out of a predicate.
 */
final class CorruptedStorageFileException extends \RuntimeException
{
	// NOT $file — that is Exception's own property for the source file the
	// exception was raised in, and shadowing it breaks getFile().
	public function __construct(public readonly string $path, string $reason, ?\Throwable $previous = null, string $what = 'valid JSON')
	{
		parent::__construct(sprintf('%s is not %s: %s', $path, $what, $reason), 0, $previous);
	}

	/**
	 * A collection's database that is damaged or is not a database at all.
	 */
	public static function database(string $path, \Throwable $previous): self
	{
		return new self($path, $previous->getMessage(), $previous, 'a readable SQLite database');
	}
}
