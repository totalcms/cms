<?php

declare(strict_types=1);

namespace TotalCMS\Action\Engagement;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Service\ReviewWriter;

/**
 * Remove the signed-in member's review of an object.
 */
final readonly class RatingDeleteAction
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
			do: fn (EngagementTarget $target, Actor $actor): array => ['deleted' => true] + $this->writer->delete($target, $actor),
		);
	}
}
