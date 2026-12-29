<?php

declare(strict_types=1);

namespace TotalCMS\Domain\ImageWorks\Render\Service;

use Intervention\Image\Interfaces\ImageInterface;
use League\Glide\Manipulators\Orientation;

/**
 * Glide's `or` parameter, turning the way it always has here.
 *
 * `or=90` turned an image a quarter counter-clockwise for as long as
 * ImageWorks has had it. Intervention Image 4 turns clockwise for a positive
 * angle, and Glide 4 hands it the number as it is, so the same URL would turn
 * every image the other way. A site's templates and the images it has
 * already cached say counter-clockwise, so that is kept.
 *
 * `auto` (the photo's EXIF orientation) and `0` are Glide's own.
 */
final class OrientationManipulator extends Orientation
{
	#[\Override]
	public function run(ImageInterface $image): ImageInterface
	{
		$orientation = $this->getOrientation();

		if ($orientation === 'auto' || $orientation === '0') {
			return parent::run($image);
		}

		return $image->rotate(-(float)$orientation);
	}
}
