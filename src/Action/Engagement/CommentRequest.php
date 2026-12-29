<?php

declare(strict_types=1);

namespace TotalCMS\Action\Engagement;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Exception\Refusal;
use TotalCMS\Domain\Engagement\Service\CommentsWidget;
use TotalCMS\Domain\Translation\TranslationService;

/**
 * What the three comment routes have in common: who is asking, and the
 * answer in the caller's terms.
 */
final readonly class CommentRequest
{
	public function __construct(
		private ActorContext $actors,
		private EngagementResponder $responder,
		private CommentsWidget $widgets,
		private TranslationService $translator,
	) {
	}

	/**
	 * Run $do and answer with what it returns.
	 *
	 * @param array<string,string>                               $args the route's `engagement`, `target` and `targetId`
	 * @param \Closure(Actor, array<mixed>): array<string,mixed> $do   given the request body; throws a Refusal to turn the caller down
	 */
	public function handle(ServerRequestInterface $request, ResponseInterface $response, array $args, \Closure $do): ResponseInterface
	{
		$engagement  = $args['engagement'] ?? '';
		$collection = $args['target'] ?? '';
		$id         = $args['targetId'] ?? '';
		$actor      = $this->actors->current();
		$body       = $this->responder->body($request);

		$widget = new WidgetReply(
			EngagementKind::Comment,
			$collection,
			$id,
			fn (array $state): string => $this->widgets->forRoute($engagement, $collection, $id, $actor, $state + ['input' => $body]),
		);

		try {
			$json = $do($actor, $body);
		} catch (Refusal $refusal) {
			return $this->responder->refuse($request, $response, $refusal, $widget);
		}

		$visible = ($json['visible'] ?? true) !== false;

		return $this->responder->respond(
			$request,
			$response,
			$json,
			$widget,
			// What the author is told when their comment is stored but not yet shown.
			$visible ? '' : $this->translator->trans('comments.pending'),
			// Shown in the widget even when the thread's first page does not reach it.
			['posted' => $visible && is_array($json['comment'] ?? null) ? $json['comment'] : null],
		);
	}
}
