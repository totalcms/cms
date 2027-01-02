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
	 * @param bool                $installed       whether this site has installed the theme before
	 * @param string|null         $existingVersion the version of it that was installed; null when it never was
	 * @param list<string>        $templateFiles   every template, as the site names it: `layouts/default.twig`
	 * @param array<string,int>   $assetFiles      every asset under `assets/`, and its size in bytes: `css/style.css`
	 */
	public function __construct(
		public string $prefix,
		public int $templates,
		public int $assets,
		public int $assetBytes,
		public int $leftOut,
		public bool $installed = false,
		public ?string $existingVersion = null,
		public array $templateFiles = [],
		public array $assetFiles = [],
	) {
	}
}
