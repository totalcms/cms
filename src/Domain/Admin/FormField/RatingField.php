<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\FormField;

use TotalCMS\Domain\Engagement\Data\RatingAggregate;
use TotalCMS\Domain\Engagement\Service\EngagementTargetResolver;
use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;

/**
 * An object's rating in the admin: the stars for the average, "4.42 from 128
 * reviews", a bar per value of the scale, and a link to its reviews.
 *
 * A scale of one counts likes; a scale above ten has no stars and no bars.
 * {@see LikeField} and {@see ReviewsField} are the same card under the two
 * other names a schema can give the field.
 */
class RatingField extends EngagementField
{
	protected string $defaultFieldType = 'rating';

	#[\Override]
	protected function card(): string
	{
		$max     = $this->scale();
		$reviews = $this->settings['reviews'] ?? '';
		if ($max === null || !is_string($reviews) || $reviews === '') {
			return $this->note($this->wording('unset'));
		}

		$aggregate = RatingAggregate::fromArray($this->stored, $max);
		$link      = $this->engagementLink($reviews, $this->wording('view'));

		if ($aggregate->total === 0) {
			return $this->note($this->wording('none')) . $link;
		}

		return $this->stars($aggregate) . $this->summary($this->sentence($aggregate)) . $this->histogram($aggregate) . $link;
	}

	/** A phrase of the card: `unset`, `view` or `none`. */
	protected function wording(string $phrase): string
	{
		return match ($phrase) {
			'unset' => $this->t('rating.unset', 'Ratings are not set up for this collection'),
			'view'  => $this->t('rating.view', 'View reviews'),
			default => $this->t('rating.none', 'No reviews yet'),
		};
	}

	/** The top of the scale, from the `max` setting; null when it gives none. */
	protected function scale(): ?int
	{
		return EngagementTargetResolver::scale($this->settings['max'] ?? null);
	}

	private function sentence(RatingAggregate $aggregate): string
	{
		$one    = $aggregate->total === 1;
		$values = ['{average}' => self::number($aggregate->average), '{max}' => (string)$aggregate->max, '{count}' => (string)$aggregate->total];

		if ($aggregate->max === 1) {
			return $one
				? $this->phrase('rating.likes_one', '{count} like', $values)
				: $this->phrase('rating.likes', '{count} likes', $values);
		}

		if ($aggregate->max > RatingAggregate::HISTOGRAM_MAX) {
			return $one
				? $this->phrase('rating.summary_scale_one', '{average} of {max} from {count} review', $values)
				: $this->phrase('rating.summary_scale', '{average} of {max} from {count} reviews', $values);
		}

		return $one
			? $this->phrase('rating.summary_one', '{average} from {count} review', $values)
			: $this->phrase('rating.summary', '{average} from {count} reviews', $values);
	}

	/** One row of stars, filled as far as the average reaches. */
	private function stars(RatingAggregate $aggregate): string
	{
		if ($aggregate->max === 1 || $aggregate->max > RatingAggregate::HISTOGRAM_MAX) {
			return '';
		}

		$average = self::number($aggregate->average);

		return HTMLUtils::element('span', '', [
			'class'      => 'engagement-stars',
			'role'       => 'img',
			'aria-label' => $this->phrase('rating.stars', '{average} of {max}', ['{average}' => $average, '{max}' => (string)$aggregate->max]),
			'style'      => "--rating: {$average}; --rating-max: {$aggregate->max}",
		]);
	}

	/** A bar per value of the scale, the highest first, as long as its share of the reviews. */
	private function histogram(RatingAggregate $aggregate): string
	{
		if ($aggregate->counts === null || $aggregate->max === 1) {
			return '';
		}

		$rows = '';
		for ($value = $aggregate->max; $value >= 1; --$value) {
			$count = $aggregate->counts[$value - 1] ?? 0;
			$share = self::number($count / $aggregate->total * 100, 1);

			$rows .= HTMLUtils::element(
				'li',
				HTMLUtils::element('span', (string)$value, ['class' => 'engagement-bar-label'])
				. HTMLUtils::element('span', '', ['class' => 'engagement-bar', 'style' => "--share: {$share}%"])
				. HTMLUtils::element('span', (string)$count, ['class' => 'engagement-bar-count']),
				['class' => 'engagement-bar-row'],
			);
		}

		return HTMLUtils::element('ol', $rows, ['class' => 'engagement-histogram']);
	}
}
