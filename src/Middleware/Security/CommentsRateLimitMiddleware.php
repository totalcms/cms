<?php

declare(strict_types=1);

namespace TotalCMS\Middleware\Security;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TotalCMS\Domain\Security\RateLimit\PublicRateLimiter;

/**
 * The `comments` public limit on posting, changing and removing a comment:
 * 5 per IP per ten minutes, tunable with `$settings['rateLimits']['comments']`.
 *
 * Tighter than reviews, because a visitor may comment without signing in.
 */
readonly class CommentsRateLimitMiddleware implements MiddlewareInterface
{
	public const NAME   = 'comments';
	public const MAX    = 5;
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
