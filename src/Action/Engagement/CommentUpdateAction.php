<?php

declare(strict_types=1);

namespace TotalCMS\Action\Engagement;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Engagement\Service\CommentGate;
use TotalCMS\Domain\Engagement\Service\CommentWriter;

/**
 * Change the words of the signed-in member's own comment.
 */
final readonly class CommentUpdateAction
{
	public function __construct(
		private CommentRequest $comments,
		private CommentGate $gate,
		private CommentWriter $writer,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		return $this->comments->handle($request, $response, $args, fn (Actor $actor, array $body): array => $this->writer->update(
			$this->gate->find($args['engagement'] ?? '', $args['target'] ?? '', $args['targetId'] ?? ''),
			$actor,
			$args['commentId'] ?? '',
			$body,
		));
	}
}
