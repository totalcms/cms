<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Theme\Service;

use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageManifest;
use TotalCMS\Domain\Package\Theme\Data\ThemeInstallResult;
use TotalCMS\Domain\Package\Theme\Data\ThemePlan;
use TotalCMS\Domain\Package\Theme\Repository\ThemeLibrary;
use TotalCMS\Infrastructure\Filesystem\FileUtils;
use TotalCMS\Support\QuietCall;

/**
 * Stores a theme zip in `tcms-data/themes/{vendor}/{name}`.
 *
 * The theme is unpacked into a folder beside its destination and moved into
 * place with one rename, so a failed or half-finished unpack never leaves a
 * half theme for `tcms builder:init` to find. A theme the site already has
 * is moved aside first and put back if the new one cannot take its place.
 *
 * Storing a theme changes nothing on the site: no template, asset, page or
 * collection is touched until somebody builds a site from it.
 */
readonly class ThemeInstaller
{
	public function __construct(
		private ThemeArchive $archive,
		private ThemeLibrary $library,
	) {
	}

	/**
	 * @throws PackageException
	 */
	public function install(string $zipPath, PackageManifest $manifest, ThemePlan $plan): ThemeInstallResult
	{
		$target = $this->library->path($manifest->id);
		$vendor = dirname($target);
		$token  = bin2hex(random_bytes(6));
		$stage  = $vendor . '/.staging-' . $token;

		if (!FileUtils::ensureDirectory($stage)) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, "The theme could not be stored: {$vendor} is not writable.");
		}

		try {
			$this->archive->extractTo($zipPath, $plan->prefix, $stage);
			$this->swap($stage, $target, $vendor . '/.backup-' . $token);
		} finally {
			$this->deleteTree($stage);
		}

		return new ThemeInstallResult($manifest->id, $target, $plan->templates, $plan->assets, $plan->installed, $plan->existingVersion);
	}

	/**
	 * @throws PackageException
	 */
	private function swap(string $stage, string $target, string $backup): void
	{
		$hadOld = is_dir($target);
		if ($hadOld && !QuietCall::run(static fn (): bool => rename($target, $backup))) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, "The theme could not be stored: the installed copy at {$target} could not be moved aside.");
		}

		if (!QuietCall::run(static fn (): bool => rename($stage, $target))) {
			if ($hadOld) {
				QuietCall::run(static fn (): bool => rename($backup, $target));
			}

			throw PackageException::of(PackageException::INVALID_PACKAGE, "The theme could not be stored at {$target}. Check the folder's permissions.");
		}

		if ($hadOld) {
			$this->deleteTree($backup);
		}
	}

	private function deleteTree(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}

		$entries = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($entries as $entry) {
			/** @var \SplFileInfo $entry */
			$entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
		}
		@rmdir($dir);
	}
}
