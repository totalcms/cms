<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Twig\Adapter;

use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Data\RatingAggregate;
use TotalCMS\Domain\Engagement\Exception\TargetNotConfigured;
use TotalCMS\Domain\Engagement\Service\EngagementLabels;
use TotalCMS\Domain\Engagement\Service\EngagementQuery;
use TotalCMS\Domain\Engagement\Service\EngagementTargetResolver;
use TotalCMS\Domain\Engagement\Service\RatingWidget;
use TotalCMS\Domain\Engagement\Service\ReviewWriter;

/**
 * `cms.rating`: an object's rating in a site's own templates, the reviews
 * behind it, and the form a signed-in member rates it with.
 *
 * `objectOrId` is the object a template already holds, or its id. The
 * numbers are read from the object when it carries them, so a list of
 * objects costs no read per row. `options.property` picks the rating field
 * of a schema that has more than one.
 *
 * Nothing here throws into a page: a target that takes no reviews gives the
 * empty value and a warning in the Twig log. It keeps nothing between calls.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") each public method is a
 *                                                function a template calls
 *                                                as `cms.rating.…`
 */
final readonly class RatingTwigAdapter
{
	public function __construct(
		private EngagementTwigGuard $guard,
		private EngagementTargetResolver $targets,
		private RatingWidget $widgets,
		private ReviewWriter $reviews,
		private EngagementQuery $query,
		private ActorContext $actors,
	) {
	}

	/**
	 * The stars, the average and the count: "★★★★☆ 4.4 (128)".
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `property`, `noneLabel` (the words for an object nobody rated)
	 */
	public function summary(string $collection, array|string $objectOrId, array $options = []): string
	{
		return $this->guard->run('cms.rating.summary', $collection, $objectOrId, '', function () use ($collection, $objectOrId, $options): string {
			[$aggregate, $property] = $this->numbers($collection, $objectOrId, $options);

			return $this->widgets->summary($aggregate->toArray(), ['collection' => $collection, 'id' => EngagementTwigGuard::id($objectOrId), 'property' => $property], $options);
		});
	}

	/**
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `property`
	 */
	public function average(string $collection, array|string $objectOrId, array $options = []): float
	{
		return $this->guard->run('cms.rating.average', $collection, $objectOrId, 0.0, fn (): float => $this->numbers($collection, $objectOrId, $options)[0]->average);
	}

	/**
	 * How many reviews count toward the rating.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `property`
	 */
	public function count(string $collection, array|string $objectOrId, array $options = []): int
	{
		return $this->guard->run('cms.rating.count', $collection, $objectOrId, 0, fn (): int => $this->numbers($collection, $objectOrId, $options)[0]->total);
	}

	/**
	 * How many reviews gave each value, from 1 up: `[2, 5, 14, 23, 84]`.
	 * Empty on a scale longer than ten.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `property`
	 *
	 * @return list<int>
	 */
	public function histogram(string $collection, array|string $objectOrId, array $options = []): array
	{
		return $this->guard->run('cms.rating.histogram', $collection, $objectOrId, [], fn (): array => $this->numbers($collection, $objectOrId, $options)[0]->counts ?? []);
	}

	/**
	 * The reviews per rating, as HTML: a row for each value with a bar and
	 * the count. With `options.target`, the CSS selector of the element the
	 * page lists its reviews in, choosing a row narrows that list to it.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `property`; `target`, and with it the options of the page's list
	 *                                        (`template`, `limit`, `sort`, `buttonLabel`, `buttonClass`); `allLabel`
	 */
	public function breakdown(string $collection, array|string $objectOrId, array $options = []): string
	{
		return $this->guard->run('cms.rating.breakdown', $collection, $objectOrId, '', function () use ($collection, $objectOrId, $options): string {
			[$aggregate, $property] = $this->numbers($collection, $objectOrId, $options);

			return $this->widgets->breakdown($aggregate, $this->target($collection, $objectOrId, ['property' => $property]), $options);
		});
	}

	/**
	 * The signed-in member's own review as the public sees it, or null.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `property`
	 *
	 * @return array<string,mixed>|null
	 */
	public function mine(string $collection, array|string $objectOrId, array $options = []): ?array
	{
		return $this->guard->run('cms.rating.mine', $collection, $objectOrId, null, function () use ($collection, $objectOrId, $options): ?array {
			$target = $this->target($collection, $objectOrId, $options);
			$actor  = $this->actors->current();

			return $actor->userId === '' ? null : $this->reviews->mine($target, $actor);
		});
	}

	/**
	 * The form a member rates with: empty when nobody is signed in or the
	 * member may not review.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `property`; `valueOnly` leaves out the title and the words; the labels,
	 *                                        each the site's language when not set: `ratingLabel`, `titleLabel`,
	 *                                        `bodyLabel`, `submitLabel`, `updateLabel`, `removeLabel`, `likeLabel`,
	 *                                        `likedLabel`, `noneLabel`
	 */
	public function form(string $collection, array|string $objectOrId, array $options = []): string
	{
		return $this->guard->run('cms.rating.form', $collection, $objectOrId, '', fn (): string => $this->widgets->form(
			$this->target($collection, $objectOrId, $options),
			$this->actors->current(),
			['valueOnly' => (bool)($options['valueOnly'] ?? false)] + array_intersect_key($options, EngagementLabels::RATING),
		));
	}

	/**
	 * The summary and the form in one wrapper, which an HTMX form swaps for
	 * the new one.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    as for {@see form()}
	 */
	public function widget(string $collection, array|string $objectOrId, array $options = []): string
	{
		return $this->guard->run('cms.rating.widget', $collection, $objectOrId, '', fn (): string => $this->widgets->widget(
			$this->target($collection, $objectOrId, $options),
			$this->actors->current(),
			['valueOnly' => (bool)($options['valueOnly'] ?? false)] + array_intersect_key($options, EngagementLabels::RATING),
		));
	}

	/**
	 * A page of the approved reviews.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `limit`, `page`, `sort` (`created` or `value`, with `:asc` or `:desc`),
	 *                                        `value` (only the reviews that gave this rating), `property`
	 *
	 * @return array{items: list<array<string,mixed>>, total: int, page: int, pages: int, hasMore: bool}
	 */
	public function reviews(string $collection, array|string $objectOrId, array $options = []): array
	{
		return $this->guard->run('cms.rating.reviews', $collection, $objectOrId, EngagementTwigGuard::EMPTY_PAGE, fn (): array => $this->query->page(
			$this->target($collection, $objectOrId, $options),
			$options,
			$this->actors->current(),
		));
	}

	/**
	 * The address the reviews are listed at, for `hx-get`: the list route,
	 * rendering each review with `options.template`.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options    `template`, `limit`, `page`, `sort`, `value`, `buttonLabel`, `buttonClass`, `property`
	 */
	public function reviewsUrl(string $collection, array|string $objectOrId, array $options = []): string
	{
		return $this->guard->run('cms.rating.reviewsUrl', $collection, $objectOrId, '', fn (): string => $this->query->moreUrl(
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
		return $this->targets->forProperty(EngagementKind::Review, $collection, EngagementTwigGuard::id($objectOrId), EngagementTwigGuard::property($options));
	}

	/**
	 * The object's aggregate and the property it is kept in: from the
	 * object when the template holds it, otherwise read from the store.
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param array<mixed>        $options
	 *
	 * @return array{RatingAggregate, string}
	 */
	private function numbers(string $collection, array|string $objectOrId, array $options): array
	{
		$property = $this->targets->property(EngagementKind::Review, $collection, EngagementTwigGuard::property($options))
			?? throw new TargetNotConfigured(EngagementKind::Review);

		$held = is_array($objectOrId) ? ($objectOrId[$property] ?? null) : null;
		if (is_array($held) && is_int($held['max'] ?? null) && $held['max'] >= 1) {
			return [RatingAggregate::fromArray($held, $held['max']), $property];
		}

		$target = $this->target($collection, $objectOrId, ['property' => $property]);

		return [RatingAggregate::fromArray($this->reviews->aggregate($target), $target->max()), $property];
	}
}
