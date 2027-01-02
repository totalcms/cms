<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Theme\Service;

use TotalCMS\Domain\Builder\Service\StarterService;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageManifest;
use TotalCMS\Domain\Package\Theme\Data\ThemeInstallResult;
use TotalCMS\Domain\Package\Theme\Data\ThemePlan;
use TotalCMS\Infrastructure\Filesystem\FileUtils;
use TotalCMS\Support\Config;

/**
 * Builds the site from a theme: its templates and assets are copied in, and
 * its pages and sample content are added.
 *
 * It is a one-time import. The zip is unpacked into a folder of its own in
 * the temp directory, the site is built from that, and the folder is
 * deleted. Nothing of the theme is kept but what was written to the site
 * and the line in the list of installed packages.
 *
 * A template or an asset the site already has is kept, unless the install
 * is told to replace them.
 */
readonly class ThemeInstaller
{
	public function __construct(
		private ThemeArchive $archive,
		private StarterService $starters,
		private Config $config,
	) {
	}

	/**
	 * Which of the theme's files the site already has. The review names
	 * them, and the install keeps or replaces exactly those.
	 *
	 * @return array{templates: list<string>, assets: list<string>, assetsFolder: bool}
	 */
	public function existing(ThemePlan $plan): array
	{
		return $this->starters->existingFiles($plan->templateFiles, array_keys($plan->assetFiles));
	}

	/**
	 * @throws PackageException
	 */
	public function install(string $zipPath, PackageManifest $manifest, ThemePlan $plan, bool $replace = false): ThemeInstallResult
	{
		$stage = rtrim($this->config->tmpdir, '/') . '/theme-' . bin2hex(random_bytes(6));
		if (!FileUtils::ensureDirectory($stage, 0700)) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, "The theme could not be unpacked: {$stage} could not be created.");
		}

		// Counted before anything is written: these are the files the review named.
		$existing = $this->existing($plan);

		try {
			$this->archive->extractTo($zipPath, $plan->prefix, $stage);
			$built = $this->starters->buildFromPackage($manifest, $stage, $replace);
		} finally {
			FileUtils::deleteTree($stage);
		}

		if (!$built->success) {
			throw PackageException::of(PackageException::REQUIREMENT, $built->message);
		}

		$content = $built->data['jumpStart'];

		return new ThemeInstallResult(
			$manifest->id,
			(int)$built->data['filesCopied'],
			$replace ? 0 : count($existing['templates']),
			(int)$built->data['assetsCopied'],
			$replace ? 0 : count($existing['assets']),
			is_array($content) ? (bool)$content['ok'] : null,
			is_array($content) ? (string)($content['error'] ?? '') : '',
			$plan->installed,
			$plan->existingVersion,
		);
	}
}
