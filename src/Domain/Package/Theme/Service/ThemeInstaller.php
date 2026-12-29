<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Theme\Service;

use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageManifest;
use TotalCMS\Domain\Package\Theme\Data\ThemeInstallResult;
use TotalCMS\Domain\Package\Theme\Data\ThemePlan;
use TotalCMS\Domain\Package\Theme\Repository\ThemeLibrary;
use TotalCMS\Infrastructure\Filesystem\DirectorySwap;
use TotalCMS\Infrastructure\Filesystem\DirectorySwapException;
use TotalCMS\Infrastructure\Filesystem\FileUtils;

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
			DirectorySwap::replace($stage, $target, $vendor . '/.backup-' . $token);
		} catch (DirectorySwapException $e) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, $this->refusal($e, $target), $e);
		} finally {
			FileUtils::deleteTree($stage);
		}

		return new ThemeInstallResult($manifest->id, $target, $plan->templates, $plan->assets, $plan->installed, $plan->existingVersion);
	}

	private function refusal(DirectorySwapException $e, string $target): string
	{
		return match (true) {
			!$e->movedAside        => "The theme could not be stored: the installed copy at {$target} could not be moved aside.",
			$e->keptBackup !== null => "The theme could not be stored at {$target}, and the installed copy could not be put back. It is saved at {$e->keptBackup}.",
			default                => "The theme could not be stored at {$target}. Check the folder's permissions.",
		};
	}
}
