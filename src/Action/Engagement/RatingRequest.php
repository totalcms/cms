<?php

declare(strict_types=1);

namespace TotalCMS\Action\Engagement;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Exception\Refusal;
use TotalCMS\Domain\Engagement\Service\RatingWidget;
use TotalCMS\Domain\Engagement\Service\ReviewGate;

/**
 * What the three rating routes have in common: who is asking, which field
 * of which object the route names, and the answer in the caller's terms.
 */
final readonly class RatingRequest
{
	public function __construct(
		private ReviewGate $gate,
		private ActorContext $actors,
		private EngagementResponder $responder,
		private RatingWidget $widgets,
	) {
	}

	/**
	 * Let the caller in, run $do, and answer with what it returns.
	 *
	 * @param array<string,string>                                      $args  the route's `engagement`, `target` and `targetId`
	 * @param bool                                                      $write the request saves or removes a review
	 * @param \Closure(EngagementTarget, Actor, array<mixed>): array<string,mixed> $do    given the request body; throws a Refusal to turn the caller down
	 */
	public function handle(ServerRequestInterface $request, ResponseInterface $response, array $args, bool $write, \Closure $do): ResponseInterface
	{
		$engagement  = $args['engagement'] ?? '';
		$collection = $args['target'] ?? '';
		$id         = $args['targetId'] ?? '';
		$actor      = $this->actors->current();
		$body       = $this->responder->body($request);

		$widget = new WidgetReply(
			EngagementKind::Review,
			$collection,
			$id,
			fn (array $state): string => $this->widgets->forRoute($engagement, $collection, $id, $actor, $state + ['input' => $body]),
		);

		try {
			$json = $do($this->gate->open($engagement, $collection, $id, $actor, $write), $actor, $body);
		} catch (Refusal $refusal) {
			return $this->responder->refuse($request, $response, $refusal, $widget);
		}

		return $this->responder->respond($request, $response, $json, $widget);
	}
}
