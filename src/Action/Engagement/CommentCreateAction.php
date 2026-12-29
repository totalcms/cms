<?php

declare(strict_types=1);

namespace TotalCMS\Action\Engagement;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Engagement\Exception\EngagementValidationException;
use TotalCMS\Domain\Engagement\Service\CommentGate;
use TotalCMS\Domain\Engagement\Service\CommentWriter;
use TotalCMS\Domain\Security\BotSubmissionGate;

/**
 * Add a comment to an object, from a signed-in member or a visitor.
 */
final readonly class CommentCreateAction
{
	public function __construct(
		private CommentRequest $comments,
		private CommentGate $gate,
		private CommentWriter $writer,
		private BotSubmissionGate $bots,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		return $this->comments->handle($request, $response, $args, function (Actor $actor, array $body) use ($request, $args): array {
			$target = $this->gate->open($args['engagement'] ?? '', $args['target'] ?? '', $args['targetId'] ?? '', $actor);

			// Only a visitor's form carries the bot fields; a member has signed in.
			if ($actor->userId === '') {
				[$body, $reason] = $this->bots->screen($request, $body, $target->engagement, 'comment');

				// A good signature that is too old came from this site, and a
				// person may be behind it: tell them.
				if (BotSubmissionGate::expired($reason)) {
					throw new EngagementValidationException(BotSubmissionGate::EXPIRED_MESSAGE);
				}
				if ($reason !== '') {
					return $this->writer->decoy($target, $actor, $body);
				}
			}

			return $this->writer->create($target, $actor, $body);
		});
	}
}
