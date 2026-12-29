<?php

declare(strict_types=1);

namespace TotalCMS\Domain\ImageWorks\Render\Service;

use League\Glide\Manipulators\Filter;
use League\Glide\Manipulators\ManipulatorInterface;
use League\Glide\Manipulators\Orientation;
use League\Glide\Manipulators\Watermark;
use TotalCMS\Domain\ImageWorks\Filter\Service\FilterManipulator;
use TotalCMS\Domain\ImageWorks\Watermark\Service\MarkLayersManipulator;

/**
 * Glide's manipulators, with ImageWorks' own in the places they take. The
 * order is Glide's and is kept: each step still runs where Glide runs it.
 *
 * - The filter step is always ImageWorks': it runs the registry's filters,
 *   and greyscale keeps Glide's output.
 * - `or` turns the way it always has here (see OrientationManipulator).
 * - The watermark step is the mark layers, when a request has any.
 */
final readonly class ManipulatorSwap
{
	/**
	 * @param array<int,ManipulatorInterface> $manipulators
	 *
	 * @return list<ManipulatorInterface>
	 */
	public static function apply(array $manipulators, FilterManipulator $filter, ?MarkLayersManipulator $marks): array
	{
		return array_values(array_map(
			static fn (ManipulatorInterface $manipulator): ManipulatorInterface => match (true) {
				$manipulator instanceof Filter                                               => $filter,
				$manipulator instanceof Orientation                                          => new OrientationManipulator(),
				$marks instanceof MarkLayersManipulator && $manipulator instanceof Watermark => $marks,
				default                                                                      => $manipulator,
			},
			$manipulators,
		));
	}
}
