<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Engagement\Data\EngagementFlash;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Data\RatingAggregate;
use TotalCMS\Domain\Engagement\Exception\Refusal;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Support\Config;

/**
 * Renders the rating widget: the summary, the form a member rates with, and
 * the two in one wrapper an HTMX form swaps. A page's `cms.rating` helpers
 * and the rating routes both render through here, so what a form gets back
 * is what the page first showed.
 *
 * The templates are core's own, in `resources/templates/rating/` beside the
 * cart's: a site styles the widget, or writes its own markup against the
 * helpers and the routes, but cannot put a file in a template's place. So
 * no site keeps an old copy of a form after an update changes it, and the
 * templates are not listed, or exported, as the site's.
 */
final readonly class RatingWidget
{
	public const string SUMMARY = 'rating/summary.twig';
	public const string WIDGET  = 'rating/widget.twig';

	/** One review in a list. */
	public const string ITEM = 'rating/item.twig';

	public const string BREAKDOWN = 'rating/breakdown.twig';

	/** The options of a page's own review list that the filter sends with each request. */
	private const array LIST_OPTIONS = ['template', 'limit', 'sort', 'buttonLabel', 'buttonClass'];

	public function __construct(
		private TwigEngine $twig,
		private EngagementTargetResolver $targets,
		private ReviewWriter $reviews,
		private AccessGuard $guard,
		private CSRFTokenManager $csrf,
		private SessionInterface $session,
		private Config $config,
		private EngagementLabels $labels,
		private TranslationService $translator,
		private EngagementQuery $query,
	) {
	}

	/**
	 * The stars, the average and the count.
	 *
	 * @param array<string,mixed>   $aggregate the stored aggregate: `max`, `total`, `sum`, `average` and `counts`
	 * @param array<string,string>  $target    `collection`, `id` and `property` of the object it belongs to
	 * @param array<mixed>          $options   `noneLabel`
	 */
	public function summary(array $aggregate, array $target, array $options = []): string
	{
		return $this->twig->render(self::SUMMARY, [
			'aggregate' => $aggregate,
			'max'       => $aggregate['max'] ?? 5,
			'target'    => $target,
			'labels'    => $this->labels->resolve($this->labels->given($options, EngagementLabels::RATING), EngagementLabels::RATING),
		]);
	}

	/**
	 * How many reviews gave each rating, the highest first: a row per value
	 * with a bar and the count. An empty string when there is nothing to
	 * break down: nobody rated, a like, or a scale too long to keep counts.
	 *
	 * With `options.target`, the CSS selector of the element a page lists
	 * its reviews in, the rows are also a filter: choosing one fetches the
	 * list narrowed to that rating into that element.
	 *
	 * @param array<mixed> $options `target`; the options of the page's own list, sent with the filter:
	 *                              `template`, `limit`, `sort`, `buttonLabel`, `buttonClass`; `allLabel`
	 */
	public function breakdown(RatingAggregate $aggregate, EngagementTarget $target, array $options = []): string
	{
		if ($aggregate->counts === null || $aggregate->max < 2 || $aggregate->total < 1) {
			return '';
		}

		$rows = [];
		for ($value = $aggregate->max; $value >= 1; --$value) {
			$count  = $aggregate->counts[$value - 1] ?? 0;
			$rows[] = ['value' => $value, 'count' => $count, 'share' => round($count / $aggregate->total * 100, 1)];
		}

		$selector = is_string($options['target'] ?? null) ? trim($options['target']) : '';
		$sent     = [];
		foreach (self::LIST_OPTIONS as $option) {
			if (is_scalar($options[$option] ?? null) && (string)$options[$option] !== '') {
				$sent[$option] = (string)$options[$option];
			}
		}

		return $this->twig->render(self::BREAKDOWN, [
			'rows'        => $rows,
			'max'         => $aggregate->max,
			'total'       => $aggregate->total,
			'listTarget'  => $selector,
			'listUrl'     => $selector === '' ? '' : $this->query->listUrl($target),
			'listOptions' => $selector === '' ? [] : $sent,
			'labels'      => $this->labels->resolve($this->labels->given($options, EngagementLabels::RATING), EngagementLabels::RATING),
		]);
	}

	/**
	 * The form on its own, in the wrapper it swaps: an empty string when
	 * $actor has no form and there is nothing to tell them.
	 *
	 * @param array<string,mixed> $state `valueOnly` and the label options ({@see EngagementLabels::RATING}); after a request also `error`, `notice` and `input`
	 */
	public function form(EngagementTarget $target, Actor $actor, array $state = []): string
	{
		$context = $this->context($target, $actor, ['only' => 'form'] + $state);
		if ($context['mode'] === 'none' && $context['error'] === '' && $context['notice'] === '') {
			return '';
		}

		return $this->twig->render(self::WIDGET, $context);
	}

	/**
	 * The summary and the form in one wrapper.
	 *
	 * @param array<string,mixed> $state as for {@see form()}
	 */
	public function widget(EngagementTarget $target, Actor $actor, array $state = []): string
	{
		return $this->twig->render(self::WIDGET, $this->context($target, $actor, ['only' => ''] + $state));
	}

	/**
	 * What a rating route answers an HTMX form with: the widget, or the form
	 * alone when the form stood alone. An empty string when the object takes
	 * no reviews from $engagement.
	 *
	 * @param array<string,mixed> $state `error` or `notice`, and `input`: the request body
	 */
	public function forRoute(string $engagement, string $collection, string $id, Actor $actor, array $state): string
	{
		try {
			$target = $this->targets->resolve(EngagementKind::Review, $engagement, $collection, $id);
		} catch (Refusal) {
			return '';
		}

		$input = is_array($state['input'] ?? null) ? $state['input'] : [];
		// What the page's own call passed, which its form sent back.
		$state = ['valueOnly' => ($input['valueOnly'] ?? '') !== ''] + $this->labels->given($input, EngagementLabels::RATING) + $state;

		return ($input['only'] ?? '') === 'form' ? $this->form($target, $actor, $state) : $this->widget($target, $actor, $state);
	}

	/**
	 * @param array<string,mixed> $state
	 *
	 * @return array<string,mixed>
	 */
	private function context(EngagementTarget $target, Actor $actor, array $state): array
	{
		$signedIn = $actor->userId !== '';
		$mine     = $signedIn ? $this->reviews->mine($target, $actor) : null;
		$change   = $target->flag('allowChange', true);
		$max      = $target->max();

		$mode = match (true) {
			!$signedIn || !$this->guard->groupAllows($actor, $target->engagement, 'create') => 'none',
			$mine !== null && !$change                                                     => 'rated',
			default                                                                        => 'form',
		};

		$notice = $this->told($state, 'notice', EngagementFlash::notice(EngagementKind::Review, $target->collection, $target->id));
		// A member is told their review waits beside the rating they gave.
		// Where no rating of theirs is shown (no form, or a like), it is a
		// notice like any other.
		$pending = ($mine['status'] ?? '') === 'pending';
		$beside  = $pending && $mode !== 'none' && $max > 1;
		if ($notice === '' && $pending && !$beside) {
			$notice = $this->translator->trans('rating.pending');
		}
		$given = $this->labels->given($state, EngagementLabels::RATING);

		return [
			'target'    => ['collection' => $target->collection, 'id' => $target->id, 'property' => $target->property, 'engagement' => $target->engagement],
			'settings'  => $target->settings,
			'max'       => $max,
			'aggregate' => $this->reviews->aggregate($target),
			'mine'      => $mine,
			'signedIn'  => $signedIn,
			'mode'      => $mode,
			'pending'   => $beside,
			'canRemove' => $mine !== null && $change,
			'values'    => $this->values(is_array($state['input'] ?? null) ? $state['input'] : [], $mine ?? [], $state),
			// Only a `reviews` field has a title and words to leave out.
			'valueOnly' => (bool)($state['valueOnly'] ?? false) || !$target->takesWords(),
			'only'      => $state['only'] === 'form' ? 'form' : '',
			'actionUrl' => sprintf(
				'%s/api/ratings/%s/%s/%s',
				rtrim($this->config->api, '/'),
				rawurlencode($target->engagement),
				rawurlencode($target->collection),
				rawurlencode($target->id),
			),
			'csrfToken' => $mode === 'none' ? '' : $this->csrf->getToken(),
			'error'     => $this->told($state, 'error', EngagementFlash::error(EngagementKind::Review, $target->collection, $target->id)),
			'notice'    => $notice,
			// Every word on the form, and those the page set: its form carries them.
			'labels'       => $this->labels->resolve($given, EngagementLabels::RATING),
			'labelOptions' => $given,
		];
	}

	/**
	 * What the form's fields hold: what was typed when the request was
	 * refused, otherwise the member's own review.
	 *
	 * @param array<mixed>        $input
	 * @param array<string,mixed> $mine
	 * @param array<string,mixed> $state
	 *
	 * @return array{value: int, title: string, body: string}
	 */
	private function values(array $input, array $mine, array $state): array
	{
		$from = ($state['error'] ?? '') !== '' ? $input + $mine : $mine;

		return [
			'value' => is_numeric($from['value'] ?? null) ? (int)$from['value'] : 0,
			'title' => is_string($from['title'] ?? null) ? $from['title'] : '',
			'body'  => is_string($from['body'] ?? null) ? $from['body'] : '',
		];
	}

	/**
	 * What the request said, or else what a plain form left in the session
	 * for this object. Reading the session's copy removes it.
	 *
	 * @param array<string,mixed> $state
	 */
	private function told(array $state, string $key, string $flash): string
	{
		if (is_string($state[$key] ?? null) && $state[$key] !== '') {
			return $state[$key];
		}

		return implode(' ', $this->session->getFlash()->get($flash));
	}
}
