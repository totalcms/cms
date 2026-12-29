<?php

declare(strict_types=1);

namespace TotalCMS\Domain\ImageWorks\Filter\Service;

use Intervention\Image\Interfaces\ImageInterface;
use TotalCMS\Domain\ImageWorks\Contract\ImageFilter;
use TotalCMS\Domain\ImageWorks\Filter\Data\FilterContext;
use TotalCMS\Domain\ImageWorks\Filter\Data\FilterStep;

/**
 * Maps the image's luminance onto a gradient between two colors. The colors
 * come from the render context (`duo`), which ImageWorks resolves from the
 * `duo` parameter; without them it is plain black to white.
 */
final readonly class DuotoneFilter implements ImageFilter
{
	#[\Override]
	public function label(): string
	{
		return 'imageworks.filter.duotone';
	}

	#[\Override]
	public function apply(ImageInterface $image, FilterContext $context): ImageInterface
	{
		[$shadow, $highlight] = $context->duo ?? ['000000', 'ffffff'];
		$step                 = new FilterStep('gradient-map', [$shadow, $highlight]);

		return RecipeRenderers::for($image)->apply($image, [$step], $context);
	}

	#[\Override]
	public function version(): string
	{
		return '1';
	}
}
