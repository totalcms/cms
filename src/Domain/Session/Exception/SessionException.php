<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Session\Exception;

use RuntimeException;

/**
 * The session could not start, change its id or end.
 */
final class SessionException extends RuntimeException
{
}
