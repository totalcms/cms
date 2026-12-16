<?php

declare(strict_types=1);

namespace TotalCMS\Domain\OAuth\Exception;

/**
 * A client ID metadata document that could not be read or is not one this
 * server accepts. The message is shown to the person connecting the app.
 */
final class ClientMetadataException extends \RuntimeException
{
}
