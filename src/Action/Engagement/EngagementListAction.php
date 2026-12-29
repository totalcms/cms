<?php

declare(strict_types=1);

namespace TotalCMS\Action\Engagement;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Exception\EngagementRefused;
use TotalCMS\Domain\Engagement\Exception\Refusal;
use TotalCMS\Domain\Engagement\Service\CommentsWidget;
use TotalCMS\Domain\Engagement\Service\EngagementCollections;
use TotalCMS\Domain\Engagement\Service\EngagementQuery;
use TotalCMS\Domain\Engagement\Service\EngagementTargetResolver;
use TotalCMS\Domain\Engagement\Service\RatingWidget;
use TotalCMS\Domain\Rendering\Service\FragmentRenderer;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Renderer\JsonRenderer;

/**
 * A page of the approved reviews, or comments, of a published object. Open
 * to anyone: what it returns is what the page already shows.
 *
 * JSON by default. With `template`, or for an HTMX request, each item is
 * rendered through a template, followed by a "More" button while there is
 * another page. `template` names one of the site's own; an HTMX request
 * that names none gets the item template core ships.
 */
final readonly class EngagementListAction
{
	/** The item template when an HTMX request names none: core's own. */
	private const array DEFAULT_TEMPLATE = [
		'reviews'  => RatingWidget::ITEM,
		'comments' => CommentsWidget::ITEM,
	];

	public function __construct(
		private EngagementCollections $collections,
		private EngagementTargetResolver $targets,
		private EngagementQuery $query,
		private ActorContext $actors,
		private FragmentRenderer $fragments,
		private TwigEngine $twig,
		private EngagementResponder $responder,
		private JsonRenderer $json,
		private TranslationService $translator,
	) {
	}

	/** @param array<string,string> $args the route's `engagement`, `target`, `targetId`, and the `kind` it lists */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		$kind      = EngagementKind::tryFrom($args['kind'] ?? '') ?? EngagementKind::Review;
		$engagement = $args['engagement'] ?? '';
		$options   = $request->getQueryParams();

		try {
			if ($this->collections->kindOf($engagement) !== $kind) {
				throw new EngagementRefused($kind === EngagementKind::Review ? 'Reviews collection not found.' : 'Comments collection not found.', 404);
			}
			$target = $this->targets->resolve($kind, $engagement, $args['target'] ?? '', $args['targetId'] ?? '');
			$page   = $this->query->page($target, $options, $this->actors->current());
		} catch (Refusal $refusal) {
			return $this->responder->error($request, $response, $refusal);
		}

		$template = is_string($options['template'] ?? null) ? $options['template'] : '';
		if ($template === '' && !$this->responder->isHtmx($request)) {
			return $this->json->json($response, $page);
		}

		$response->getBody()->write($this->html($request, $target, $page, $options, $template));

		return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
	}

	/**
	 * @param array{items: list<array<string,mixed>>, total: int, page: int, pages: int, hasMore: bool} $page
	 * @param array<mixed>                                                                               $options
	 * @param string                                                                                     $template the site's template the request named, or '' for core's own
	 */
	private function html(ServerRequestInterface $request, EngagementTarget $target, array $page, array $options, string $template): string
	{
		$context = [
			'collection' => $target->engagement,
			'target'     => ['collection' => $target->collection, 'id' => $target->id],
			'max'        => $target->kind === EngagementKind::Review ? $target->max() : null,
		];

		$html = '';
		foreach ($page['items'] as $item) {
			$html .= $template === ''
				? $this->twig->render(self::DEFAULT_TEMPLATE[$target->kind->value], ['object' => $item] + $context)
				: $this->fragments->render($request, $template, ['object' => $item] + $context);
		}
		if (!$page['hasMore']) {
			return $html;
		}

		// The button replaces itself with the next page, which ends in the
		// button for the page after it.
		$label = is_string($options['buttonLabel'] ?? null) && $options['buttonLabel'] !== '' ? $options['buttonLabel'] : $this->translator->trans($target->kind === EngagementKind::Review ? 'rating.more' : 'comments.more');
		$class = is_string($options['buttonClass'] ?? null) ? $options['buttonClass'] : '';

		return $html . sprintf(
			'<button type="button" class="%s" hx-get="%s" hx-swap="outerHTML">%s</button>',
			self::escape(trim('cms-engagement-more ' . $class)),
			self::escape($this->query->moreUrl($target, $options, $page['page'] + 1)),
			self::escape($label),
		);
	}

	private static function escape(string $text): string
	{
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
}
