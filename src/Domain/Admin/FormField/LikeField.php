<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\FormField;

/**
 * An object's likes in the admin: the count, and a link to them. A like is
 * a rating on a scale of one, so the field has no `max` to set.
 */
class LikeField extends RatingField
{
	protected string $defaultFieldType = 'like';

	#[\Override]
	protected function scale(): int
	{
		return 1;
	}

	#[\Override]
	protected function wording(string $phrase): string
	{
		return match ($phrase) {
			'unset' => $this->t('like.unset', 'Likes are not set up for this collection'),
			'view'  => $this->t('like.view', 'View likes'),
			default => $this->t('like.none', 'No likes yet'),
		};
	}
}
