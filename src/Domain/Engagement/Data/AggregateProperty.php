<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Data;

use TotalCMS\Domain\Property\Data\CommentsData;
use TotalCMS\Domain\Property\Data\PropertyData;
use TotalCMS\Domain\Property\Data\RatingData;

/**
 * The properties that hold a count the site keeps: a `rating` and a
 * `comments` property. Their value belongs to the reviews and comments of
 * one object, so it is not copied to another and is not an edit of its own.
 */
final class AggregateProperty
{
	public static function is(mixed $property): bool
	{
		return $property instanceof RatingData || $property instanceof CommentsData;
	}

	/** The same property with nothing counted yet, or null when it is not one of them. */
	public static function emptied(mixed $property): ?PropertyData
	{
		return match (true) {
			$property instanceof RatingData   => new RatingData([], $property->settings),
			$property instanceof CommentsData => new CommentsData([], $property->settings),
			default                           => null,
		};
	}
}
