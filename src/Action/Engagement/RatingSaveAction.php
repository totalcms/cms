<?php

declare(strict_types=1);

namespace TotalCMS\Action\Engagement;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Service\ReviewWriter;

/**
 * Save the signed-in member's review of an object: their first, or a change
 * to the one they have.
 */
final readonly class RatingSaveAction
{
	public function __construct(
		private RatingRequest $rating,
		private ReviewWriter $writer,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		return $this->rating->handle(
			$request,
			$response,
			$args,
			write: true,
			do: fn (EngagementTarget $target, Actor $actor, array $body): array => $this->writer->save($target, $actor, $body),
		);
	}
}
