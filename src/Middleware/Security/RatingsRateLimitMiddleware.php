<?php

declare(strict_types=1);

namespace TotalCMS\Middleware\Security;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TotalCMS\Domain\Security\RateLimit\PublicRateLimiter;

/**
 * The `ratings` public limit on saving and removing a review: 30 per IP per
 * ten minutes, tunable with `$settings['rateLimits']['ratings']`.
 *
 * A member has one review per object, so this is room to rate a page of
 * products and change one's mind, and little for a script.
 */
readonly class RatingsRateLimitMiddleware implements MiddlewareInterface
{
	public const NAME   = 'ratings';
	public const MAX    = 30;
	public const WINDOW = 600;

	public function __construct(private PublicRateLimiter $limiter)
	{
	}

	#[\Override]
	public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		return $this->limiter->middleware(self::NAME, self::MAX, self::WINDOW)->process($request, $handler);
	}
}
