<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Property\Exception;

/**
 * A password shorter than its property's `minLength`.
 *
 * The schema check cannot see this: by the time it runs, the password is a
 * hash, which is always long enough. The message is in the schema check's
 * own form, so the error handler names the field as it does for any other
 * property that fails.
 */
final class PasswordTooShortException extends \DomainException
{
	public function __construct(string $property, public readonly int $minimum, int $found)
	{
		parent::__construct("Schema Validation Failed. (/{$property}) Minimum string length is {$minimum}, found {$found}");
	}
}
