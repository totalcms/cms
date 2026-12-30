<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Theme\Service;

use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Service\Import\DirectoryFileSource;
use TotalCMS\Domain\JumpStart\Service\Import\JumpStartFile;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Package\Install\Data\PackageManifest;
use TotalCMS\Domain\Package\Plan\Service\JumpStartPackagePlanner;
use TotalCMS\Support\OperationResult;

/**
 * Add an installed theme's sample content to the site, when a site is built
 * from the theme (`tcms builder:init`).
 *
 * A theme came from outside Total CMS, so its sample content is held to
 * the rules of a package: it only adds, and it creates no users. What
 * runs code (an automation, say) was named when the theme was installed,
 * and the operator said yes to it there; building from it is the second
 * yes. The images under the theme's `files/` go on the objects it adds.
 */
readonly class ThemeContentImporter
{
	public function __construct(
		private JumpStartPackagePlanner $planner,
		private JumpStartImporter $importer,
	) {
	}

	/**
	 * @param PackageManifest $theme     the theme, as a package
	 * @param string          $directory the installed theme's folder, holding its `jumpstart.json`
	 */
	public function import(PackageManifest $theme, string $directory): OperationResult
	{
		$definition = json_decode((string)file_get_contents($directory . '/' . JumpStartFile::DEFINITION), true);
		if (!is_array($definition) || array_is_list($definition)) {
			return OperationResult::failure('The theme\'s jumpstart.json is not valid JSON.');
		}

		/** @var array<string,mixed> $definition */
		$files   = new DirectoryFileSource($directory);
		$planned = $this->planner->plan($theme, $definition, $files);

		return $this->importer->importFromDefinition($planned['definition'], false, ImportTrust::Code, $files);
	}
}
