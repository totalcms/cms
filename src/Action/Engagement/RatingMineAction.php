<?php

declare(strict_types=1);

namespace TotalCMS\Action\Engagement;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Exception\EngagementRefused;
use TotalCMS\Domain\Engagement\Service\ReviewWriter;

/**
 * The signed-in member's own review of an object, pending or approved.
 */
final readonly class RatingMineAction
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
			write: false,
			do: fn (EngagementTarget $target, Actor $actor): array => [
				'review' => $this->writer->mine($target, $actor) ?? throw new EngagementRefused('No review.', 404),
			],
		);
	}
}
