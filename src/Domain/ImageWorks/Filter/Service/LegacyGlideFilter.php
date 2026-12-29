<?php

declare(strict_types=1);

namespace TotalCMS\Domain\ImageWorks\Filter\Service;

use Intervention\Image\Interfaces\ImageInterface;
use League\Glide\Manipulators\Filter;
use TotalCMS\Domain\ImageWorks\Contract\ImageFilter;
use TotalCMS\Domain\ImageWorks\Filter\Data\FilterContext;

/**
 * greyscale, rendered by Glide's own manipulator so the output and the old
 * cache files stay exactly as they were. It has no version.
 */
final readonly class LegacyGlideFilter implements ImageFilter
{
	public function __construct(private string $name)
	{
	}

	#[\Override]
	public function label(): string
	{
		return match ($this->name) {
			'greyscale' => 'imageworks.black_white',
			default     => 'imageworks.filter.' . $this->name,
		};
	}

	#[\Override]
	public function apply(ImageInterface $image, FilterContext $context): ImageInterface
	{
		$manipulator = new Filter();
		$manipulator->setParams(['filt' => $this->name]);

		return $manipulator->run($image);
	}

	#[\Override]
	public function version(): string
	{
		return '';
	}
}
