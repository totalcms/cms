<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Theme\Data;

/**
 * What a theme zip holds, counted without unpacking it.
 */
final readonly class ThemePlan
{
	/**
	 * @param string      $prefix          the folder the theme sits in inside the zip, ending in `/`, or `''`
	 * @param int         $leftOut         files in the zip that are not part of a theme and are not unpacked
	 * @param string|null $existingVersion the version of this theme the site already has; null when it has none
	 */
	public function __construct(
		public string $prefix,
		public int $templates,
		public int $assets,
		public int $assetBytes,
		public int $leftOut,
		public bool $installed = false,
		public ?string $existingVersion = null,
	) {
	}
}
