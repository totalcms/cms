<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\FormField;

/**
 * An object's reviews in the admin: the rating card. What sets a `reviews`
 * field apart is on the public side, where a member may write a title and
 * words with the value.
 */
class ReviewsField extends RatingField
{
	protected string $defaultFieldType = 'reviews';
}
