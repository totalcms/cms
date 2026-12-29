<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Twig\Adapter;

use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Exception\TargetNotConfigured;
use TotalCMS\Domain\Engagement\Service\CommentsWidget;
use TotalCMS\Domain\Engagement\Service\CommentWriter;
use TotalCMS\Domain\Engagement\Service\EngagementLabels;
use TotalCMS\Domain\Engagement\Service\EngagementQuery;
use TotalCMS\Domain\Engagement\Service\EngagementTargetResolver;

/**
 * `cms.comments`: an object's comments in a site's own templates, and the
 * form a visitor or a member comments with.
 *
 * `objectOrId` is the object a template already holds, or its id. The count
 * is read from the object when it carries it. `options.property` picks the
 * comments field of a schema that has more than one.
 *
 * Nothing here throws into a page: a target that takes no comments gives
 * the empty value and a warning in the Twig log. It keeps nothing between
 * calls.
 */
final readonly class CommentsTwigAdapter
{
	public function __construct(
		private EngagementTwigGuard $guard,
		private EngagementTargetResolver $targets,
		private CommentsWidget $widgets,
		private CommentWriter $comments,
		private EngagementQuery $query,
		private ActorContext $actors,
	) {
	}

	/**
	 * How many comments are shown.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `property`
	 */
	public function count(string $collection, array|string $objectOrId, array $options = []): int
	{
		return $this->guard->run('cms.comments.count', $collection, $objectOrId, 0, fn (): int => $this->total($collection, $objectOrId, $options));
	}

	/**
	 * The count at a glance, as HTML: the comment icon and the number. For a
	 * card in a list.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `property`
	 */
	public function summary(string $collection, array|string $objectOrId, array $options = []): string
	{
		return $this->guard->run('cms.comments.summary', $collection, $objectOrId, '', fn (): string => $this->widgets->summary($this->total($collection, $objectOrId, $options)));
	}

	/**
	 * The count the object holds, when the template passed one that carries
	 * it, else counted from the comments.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options
	 */
	private function total(string $collection, array|string $objectOrId, array $options): int
	{
		$property = $this->targets->property(EngagementKind::Comment, $collection, EngagementTwigGuard::property($options))
			?? throw new TargetNotConfigured(EngagementKind::Comment);

		$held = is_array($objectOrId) ? ($objectOrId[$property] ?? null) : null;
		if (is_array($held) && is_int($held['total'] ?? null)) {
			return max(0, $held['total']);
		}

		return $this->comments->aggregate($this->target($collection, $objectOrId, ['property' => $property]))['total'];
	}

	/**
	 * A page of the approved comments, the newest first unless `sort` says otherwise.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `limit`, `page`, `sort` (`created`, with `:asc` or `:desc`), `property`
	 *
	 * @return array{items: list<array<string,mixed>>, total: int, page: int, pages: int, hasMore: bool}
	 */
	public function list(string $collection, array|string $objectOrId, array $options = []): array
	{
		return $this->guard->run('cms.comments.list', $collection, $objectOrId, EngagementTwigGuard::EMPTY_PAGE, fn (): array => $this->query->page(
			$this->target($collection, $objectOrId, $options),
			$options,
			$this->actors->current(),
		));
	}

	/**
	 * The comment form: empty when the thread is closed, or when it asks
	 * for a sign-in and the visitor has none.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `property`; the labels, each the site's language when not set:
	 *                                        `nameLabel`, `emailLabel`, `websiteLabel`, `bodyLabel`, `submitLabel`
	 */
	public function form(string $collection, array|string $objectOrId, array $options = []): string
	{
		return $this->guard->run('cms.comments.form', $collection, $objectOrId, '', fn (): string => $this->widgets->form(
			$this->target($collection, $objectOrId, $options),
			$this->actors->current(),
			array_intersect_key($options, EngagementLabels::COMMENTS),
		));
	}

	/**
	 * The thread and the form in one wrapper, which an HTMX form swaps for
	 * the new one.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `limit` and `sort` of the comments shown, `property`; the labels of
	 *                                        {@see form()}; `buttonLabel` and `buttonClass` for the "More" button
	 */
	public function widget(string $collection, array|string $objectOrId, array $options = []): string
	{
		return $this->guard->run('cms.comments.widget', $collection, $objectOrId, '', fn (): string => $this->widgets->widget(
			$this->target($collection, $objectOrId, $options),
			$this->actors->current(),
			array_intersect_key($options, ['limit' => 1, 'sort' => 1, 'buttonClass' => 1] + EngagementLabels::COMMENTS),
		));
	}

	/**
	 * The address the comments are listed at, for `hx-get`: the list route,
	 * rendering each comment with `options.template`.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `template`, `limit`, `page`, `sort`, `buttonLabel`, `buttonClass`, `property`
	 */
	public function listUrl(string $collection, array|string $objectOrId, array $options = []): string
	{
		return $this->guard->run('cms.comments.listUrl', $collection, $objectOrId, '', fn (): string => $this->query->moreUrl(
			$this->target($collection, $objectOrId, $options),
			$options,
			EngagementTwigGuard::page($options),
		));
	}

	/**
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options
	 */
	private function target(string $collection, array|string $objectOrId, array $options): EngagementTarget
	{
		return $this->targets->forProperty(EngagementKind::Comment, $collection, EngagementTwigGuard::id($objectOrId), EngagementTwigGuard::property($options));
	}
}
