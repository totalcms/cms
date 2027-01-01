<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Engagement\Data\EngagementFlash;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Exception\EngagementRefused;
use TotalCMS\Domain\Engagement\Exception\Refusal;
use TotalCMS\Domain\Security\BotProtection;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Support\Config;

/**
 * Renders the comments widget: the first page of a thread and the form a
 * visitor or a member comments with, in one wrapper an HTMX form swaps. A
 * page's `cms.comments` helpers and the comment routes both render through
 * here.
 *
 * The templates are core's own, in `resources/templates/comments/` beside the
 * cart's: a site styles the widget, or writes its own markup against the
 * helpers and the routes, but cannot put a file in a template's place. So
 * no site keeps an old copy of a form after an update changes it, and the
 * templates are not listed, or exported, as the site's.
 */
final readonly class CommentsWidget
{
	public const string WIDGET = 'comments/widget.twig';

	/** One comment in a list. */
	public const string ITEM = 'comments/item.twig';

	public const string SUMMARY = 'comments/summary.twig';

	/** The form type a visitor's bot token is signed for. */
	public const string FORM_TYPE = 'comment';

	public function __construct(
		private TwigEngine $twig,
		private CommentGate $gate,
		private EngagementQuery $query,
		private BotProtection $bots,
		private CSRFTokenManager $csrf,
		private SessionInterface $session,
		private Config $config,
		private EngagementLabels $labels,
	) {
	}

	/**
	 * How many comments an object has, at a glance: the icon and the number.
	 */
	public function summary(int $total): string
	{
		return $this->twig->render(self::SUMMARY, ['total' => $total]);
	}

	/**
	 * The form on its own, in the wrapper it swaps: an empty string when
	 * $actor may not comment and there is nothing to tell them.
	 *
	 * @param array<string,mixed> $state the label options ({@see EngagementLabels::COMMENTS}); after a request also `error`, `notice`, `input` and `posted`
	 */
	public function form(EngagementTarget $target, Actor $actor, array $state = []): string
	{
		$context = $this->context($target, $actor, ['only' => 'form'] + $state);
		if ($context['mode'] !== 'form' && $context['error'] === '' && $context['notice'] === '') {
			return '';
		}

		return $this->twig->render(self::WIDGET, $context);
	}

	/**
	 * The thread's first page and the form in one wrapper.
	 *
	 * @param array<string,mixed> $state `limit` and `sort` of the page shown, `buttonClass` and the label options; after a request as for {@see form()}
	 *
	 * @throws EngagementRefused 400 for a sort that is not offered
	 */
	public function widget(EngagementTarget $target, Actor $actor, array $state = []): string
	{
		return $this->twig->render(self::WIDGET, $this->context($target, $actor, ['only' => ''] + $state));
	}

	/**
	 * What a comment route answers an HTMX form with: the widget, or the
	 * form alone when the form stood alone. An empty string when the object
	 * takes no comments from $engagement.
	 *
	 * @param array<string,mixed> $state `error` or `notice`, `input` (the request body) and `posted` (the new comment, when it is shown)
	 */
	public function forRoute(string $engagement, string $collection, string $id, Actor $actor, array $state): string
	{
		try {
			$target = $this->gate->find($engagement, $collection, $id);
			$input  = is_array($state['input'] ?? null) ? $state['input'] : [];
			// The options the form sent back with the comment: the page's
			// own. Anything that is not plain text is dropped: it is not an
			// option.
			$state += array_filter(array_intersect_key($input, ['limit' => 1, 'sort' => 1, 'buttonClass' => 1]), is_scalar(...))
				+ $this->labels->given($input, EngagementLabels::COMMENTS);

			return ($input['only'] ?? '') === 'form' ? $this->form($target, $actor, $state) : $this->widget($target, $actor, $state);
		} catch (Refusal) {
			return '';
		}
	}

	/**
	 * @param array<string,mixed> $state
	 *
	 * @return array<string,mixed>
	 */
	private function context(EngagementTarget $target, Actor $actor, array $state): array
	{
		$signedIn = $actor->userId !== '';
		$refusal  = $this->gate->refusal($target, $actor);
		$open     = !$refusal instanceof EngagementRefused;
		$only     = $state['only'] === 'form' ? 'form' : '';
		$listing  = array_intersect_key($state, ['limit' => 1, 'sort' => 1]);
		$given    = $this->labels->given($state, EngagementLabels::COMMENTS);
		$class    = is_scalar($state['buttonClass'] ?? null) ? trim((string)$state['buttonClass']) : '';
		// What the form carries, and the next page's address with it: the
		// widget a request gets back, and the "More" button after this one,
		// are built from these and not from the page's call.
		$options  = $listing + $given + ($class === '' ? [] : ['buttonClass' => $class]);
		$page     = $only === 'form' ? null : $this->query->page($target, $listing, $actor);
		$error    = $this->told($state, 'error', EngagementFlash::error(EngagementKind::Comment, $target->collection, $target->id));

		return [
			'target'    => ['collection' => $target->collection, 'id' => $target->id, 'property' => $target->property, 'engagement' => $target->engagement],
			'settings'  => $target->settings,
			'signedIn'  => $signedIn,
			'mode'      => $open ? 'form' : 'refused',
			// Said once: a refused request already carries it as its error.
			'note'      => $open || $refusal->getMessage() === $error ? '' : $refusal->getMessage(),
			'page'      => $page,
			// The form stands at the end of the thread a new comment joins:
			// above the newest first, below the oldest first.
			'formFirst' => $page !== null && EngagementQuery::newestFirst(EngagementKind::Comment, $listing),
			'options'   => $options,
			'moreUrl'   => $page !== null && $page['hasMore'] ? $this->query->moreUrl($target, $options, $page['page'] + 1) : '',
			'posted'    => self::posted($state, $page),
			'values'    => self::values($error !== '' && is_array($state['input'] ?? null) ? $state['input'] : []),
			'only'      => $only,
			'actionUrl' => sprintf(
				'%s/api/comments/%s/%s/%s',
				rtrim($this->config->api, '/'),
				rawurlencode($target->engagement),
				rawurlencode($target->collection),
				rawurlencode($target->id),
			),
			// A member's form carries the session's token; a visitor has no
			// session to take one from, and proves they are a person instead.
			'csrfToken' => $open && $signedIn ? $this->csrf->getToken() : '',
			'botFields' => $open && !$signedIn ? [
				'honeypot'   => BotProtection::HONEYPOT_FIELD,
				'tokenField' => BotProtection::TIMESTAMP_FIELD,
				'token'      => $this->bots->issue($target->engagement, self::FORM_TYPE),
			] : null,
			'error'  => $error,
			'notice' => $this->told($state, 'notice', EngagementFlash::notice(EngagementKind::Comment, $target->collection, $target->id)),
			// Every word on the form, and the "More" button's extra classes.
			'labels'      => $this->labels->resolve($given, EngagementLabels::COMMENTS),
			'buttonClass' => $class,
		];
	}

	/**
	 * The comment just posted, when it is shown to everyone but is not on
	 * the page of the thread the widget shows (a long thread's first page).
	 *
	 * @param array<string,mixed>                                  $state
	 * @param array{items: list<array<string,mixed>>, ...}|null $page
	 *
	 * @return array<string,mixed>|null
	 */
	private static function posted(array $state, ?array $page): ?array
	{
		$posted = $state['posted'] ?? null;
		if (!is_array($posted) || $page === null) {
			return null;
		}

		foreach ($page['items'] as $item) {
			if (($item['id'] ?? null) === ($posted['id'] ?? '')) {
				return null;
			}
		}

		return $posted;
	}

	/**
	 * What the form's fields hold: what was typed, when the request was
	 * refused.
	 *
	 * @param array<mixed> $input
	 *
	 * @return array{name: string, email: string, website: string, body: string}
	 */
	private static function values(array $input): array
	{
		$values = [];
		foreach (['name', 'email', 'website', 'body'] as $field) {
			$values[$field] = is_string($input[$field] ?? null) ? $input[$field] : '';
		}

		return $values;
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
