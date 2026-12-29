<?php

declare(strict_types=1);

namespace TotalCMS\Domain\ImageWorks\Render\Service;

use Intervention\Image\Drivers\Vips\Driver as VipsDriver;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\EncodedImageInterface;
use Intervention\Image\Interfaces\ImageInterface;
use League\Glide\Api\Encoder;
use TotalCMS\Domain\Media\Service\VipsSupport;

/**
 * Glide's encoder, with one more way to write JPEG XL.
 *
 * A request with a filter or a watermark is drawn by Imagick or GD, and on
 * most servers neither writes JPEG XL. Where libvips can, the finished image
 * is handed to it for that last step, as a PNG so nothing is lost on the way.
 * So `fm=jxl` works for every request on a server where anything can write it.
 */
final class OutputEncoder extends Encoder
{
	#[\Override]
	public function run(ImageInterface $image): EncodedImageInterface
	{
		if ($this->getFormat($image) !== 'jxl' || $image->driver()->supports(Format::JXL) || !VipsSupport::canWrite('jxl')) {
			return parent::run($image);
		}

		return ImageManager::usingDriver(VipsDriver::class)
			->decode($image->encodeUsingFormat(Format::PNG)->toString())
			->encodeUsingFormat(Format::JXL, quality: $this->getQuality());
	}
}
