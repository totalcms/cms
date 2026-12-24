<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service\Export;

/**
 * The images and files of an export are more, or larger, than an import in
 * the admin accepts.
 */
final class FileLimitException extends \RuntimeException
{
}
