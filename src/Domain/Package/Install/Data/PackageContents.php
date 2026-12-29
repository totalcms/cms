<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Install\Data;

use TotalCMS\Domain\Extension\Service\Install\InstallPlan;
use TotalCMS\Domain\JumpStart\Service\Import\FileSource;
use TotalCMS\Domain\Package\Theme\Data\ThemePlan;

/**
 * A package that has been read and not yet installed: what kind it is, what
 * it says about itself, and the part an installer needs.
 */
final readonly class PackageContents
{
	/**
	 * @param array<string,mixed>|null $definition the JumpStart definition, for a JumpStart
	 * @param InstallPlan|null         $plan       the extension installer's plan, for an extension
	 * @param FileSource|null          $files      the images and files a JumpStart zip carries; null for a definition on its own
	 * @param ThemePlan|null           $theme      what the zip holds, for a theme; `definition` is then its sample content, if it has any
	 */
	public function __construct(
		public PackageManifest $manifest,
		public ?array $definition = null,
		public ?InstallPlan $plan = null,
		public ?FileSource $files = null,
		public ?ThemePlan $theme = null,
	) {
	}

	public function kind(): PackageKind
	{
		return $this->manifest->kind;
	}
}
