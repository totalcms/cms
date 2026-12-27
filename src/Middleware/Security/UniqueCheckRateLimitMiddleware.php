<?php

declare(strict_types=1);

namespace TotalCMS\Middleware\Security;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TotalCMS\Domain\Security\RateLimit\PublicRateLimiter;

/**
 * The `unique-check` public limit on the "is this value taken" endpoint: 30
 * answers per IP per minute, tunable with `$settings['rateLimits']['unique-check']`.
 *
 * Enough for somebody choosing a username, and little for somebody walking a
 * list of email addresses. It counts the callers answered by a property's
 * `publicUniqueCheck` alone. Anyone the auth layer identified (a session
 * that may read the collection, an API key, OAuth) passes straight through.
 */
readonly class UniqueCheckRateLimitMiddleware implements MiddlewareInterface
{
	public const NAME   = 'unique-check';
	public const MAX    = 30;
	public const WINDOW = 60;

	public function __construct(private PublicRateLimiter $limiter)
	{
	}

	#[\Override]
	public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		// DualAuthMiddleware stamps `authMethod` for every identified caller.
		// No stamp means the property is open to the public (or auth is off).
		if ((string)$request->getAttribute('authMethod', '') !== '') {
			return $handler->handle($request);
		}

		return $this->limiter->middleware(self::NAME, self::MAX, self::WINDOW)->process($request, $handler);
	}
}
