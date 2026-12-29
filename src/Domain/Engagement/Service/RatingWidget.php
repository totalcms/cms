<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use Odan\Session\SessionInterface;
use TotalCMS\Domain\Auth\Data\Actor;
use TotalCMS\Domain\Auth\Service\AccessGuard;
use TotalCMS\Domain\Engagement\Data\ResponseFlash;
use TotalCMS\Domain\Engagement\Data\ResponseKind;
use TotalCMS\Domain\Engagement\Data\ResponseTarget;
use TotalCMS\Domain\Engagement\Exception\Refusal;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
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

	public function __construct(
		private TwigEngine $twig,
		private ResponseTargetResolver $targets,
		private ReviewWriter $reviews,
		private AccessGuard $guard,
		private CSRFTokenManager $csrf,
		private SessionInterface $session,
		private Config $config,
		private ResponseLabels $labels,
		private TranslationService $translator,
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
			'labels'    => $this->labels->resolve($this->labels->given($options, ResponseLabels::RATING), ResponseLabels::RATING),
		]);
	}

	/**
	 * The form on its own, in the wrapper it swaps: an empty string when
	 * $actor has no form and there is nothing to tell them.
	 *
	 * @param array<string,mixed> $state `valueOnly` and the label options ({@see ResponseLabels::RATING}); after a request also `error`, `notice` and `input`
	 */
	public function form(ResponseTarget $target, Actor $actor, array $state = []): string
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
	public function widget(ResponseTarget $target, Actor $actor, array $state = []): string
	{
		return $this->twig->render(self::WIDGET, $this->context($target, $actor, ['only' => ''] + $state));
	}

	/**
	 * What a rating route answers an HTMX form with: the widget, or the form
	 * alone when the form stood alone. An empty string when the object takes
	 * no reviews from $responses.
	 *
	 * @param array<string,mixed> $state `error` or `notice`, and `input`: the request body
	 */
	public function forRoute(string $responses, string $collection, string $id, Actor $actor, array $state): string
	{
		try {
			$target = $this->targets->resolve(ResponseKind::Review, $responses, $collection, $id);
		} catch (Refusal) {
			return '';
		}

		$input = is_array($state['input'] ?? null) ? $state['input'] : [];
		// What the page's own call passed, which its form sent back.
		$state = ['valueOnly' => ($input['valueOnly'] ?? '') !== ''] + $this->labels->given($input, ResponseLabels::RATING) + $state;

		return ($input['only'] ?? '') === 'form' ? $this->form($target, $actor, $state) : $this->widget($target, $actor, $state);
	}

	/**
	 * @param array<string,mixed> $state
	 *
	 * @return array<string,mixed>
	 */
	private function context(ResponseTarget $target, Actor $actor, array $state): array
	{
		$signedIn = $actor->userId !== '';
		$mine     = $signedIn ? $this->reviews->mine($target, $actor) : null;
		$change   = $target->flag('allowChange', true);
		$max      = $target->max();

		$mode = match (true) {
			!$signedIn || !$this->guard->groupAllows($actor, $target->responses, 'create') => 'none',
			$mine !== null && !$change                                                     => 'rated',
			default                                                                        => 'form',
		};

		$notice = $this->told($state, 'notice', ResponseFlash::notice(ResponseKind::Review, $target->collection, $target->id));
		if ($notice === '' && ($mine['status'] ?? '') === 'pending') {
			$notice = $this->translator->trans('rating.pending');
		}
		$given = $this->labels->given($state, ResponseLabels::RATING);

		return [
			'target'    => ['collection' => $target->collection, 'id' => $target->id, 'property' => $target->property, 'responses' => $target->responses],
			'settings'  => $target->settings,
			'max'       => $max,
			'aggregate' => $this->reviews->aggregate($target),
			'mine'      => $mine,
			'signedIn'  => $signedIn,
			'mode'      => $mode,
			'canRemove' => $mine !== null && $change,
			'values'    => $this->values(is_array($state['input'] ?? null) ? $state['input'] : [], $mine ?? [], $state),
			// Only a `reviews` field has a title and words to leave out.
			'valueOnly' => (bool)($state['valueOnly'] ?? false) || !$target->takesWords(),
			'only'      => $state['only'] === 'form' ? 'form' : '',
			'actionUrl' => sprintf(
				'%s/api/ratings/%s/%s/%s',
				rtrim($this->config->api, '/'),
				rawurlencode($target->responses),
				rawurlencode($target->collection),
				rawurlencode($target->id),
			),
			'csrfToken' => $mode === 'none' ? '' : $this->csrf->getToken(),
			'error'     => $this->told($state, 'error', ResponseFlash::error(ResponseKind::Review, $target->collection, $target->id)),
			'notice'    => $notice,
			// Every word on the form, and those the page set: its form carries them.
			'labels'       => $this->labels->resolve($given, ResponseLabels::RATING),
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
