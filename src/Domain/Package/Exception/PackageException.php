<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Exception;

/**
 * Anything the package downloader, reader or installer refuses to do, with a
 * short code the command line and the admin pass through unchanged.
 */
final class PackageException extends \RuntimeException
{
	public const string SHA256_REQUIRED    = 'sha256_required';
	public const string REFUSED_URL        = 'refused_url';
	public const string HOST_NOT_ALLOWED   = 'host_not_allowed';
	public const string DOWNLOAD_FAILED    = 'download_failed';
	public const string HASH_MISMATCH      = 'hash_mismatch';
	public const string INVALID_PACKAGE    = 'invalid_package';
	public const string UNSUPPORTED_FORMAT = 'unsupported_format';
	public const string WRONG_KIND         = 'wrong_kind';
	public const string REQUIREMENT        = 'requirement';
	public const string CONTAINS_CODE      = 'contains_code';
	public const string EXPIRED            = 'expired';

	private function __construct(
		public readonly string $codeName,
		string $message,
		?\Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}

	public static function of(string $codeName, string $message, ?\Throwable $previous = null): self
	{
		return new self($codeName, $message, $previous);
	}
}
