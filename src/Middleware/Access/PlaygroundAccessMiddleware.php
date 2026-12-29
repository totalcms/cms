<?php

declare(strict_types=1);

namespace TotalCMS\Middleware\Access;

use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Actor\Data\Actor;

/**
 * Playground Access Middleware.
 *
 * Enforces access group permissions for playground access.
 */
readonly class PlaygroundAccessMiddleware extends BaseAccessMiddleware
{
	protected const RESOURCE_NAME = 'playground';

	/**
	 * Check if the user has permission to access playground.
	 * Playground doesn't have operation-based permissions, just boolean access.
	 */
	#[\Override]
	protected function checkPermission(Actor $actor, string $operation, ServerRequestInterface $request): bool
	{
		return $actor->authority()->canPlayground();
	}
}
