<?php

declare(strict_types=1);

namespace TotalCMS\Domain\ImageWorks\Render\Service;

use TotalCMS\Domain\Media\Service\ImagickSupport;
use TotalCMS\Domain\Media\Service\VipsSupport;

/**
 * Whether this server can write an output format that not every server can.
 *
 * JPEG XL is written by Imagick where ImageMagick was built with it, and by
 * libvips where that has it; GD writes it nowhere. Asking first is what keeps
 * a page from pointing a browser at a file that cannot be made.
 */
final class OutputFormats
{
	public static function canWriteJxl(): bool
	{
		return ImagickSupport::canWrite('JXL') || VipsSupport::canWrite('jxl');
	}
}
