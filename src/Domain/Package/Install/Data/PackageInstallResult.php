<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Install\Data;

use TotalCMS\Domain\Extension\Service\Install\InstallResult;
use TotalCMS\Domain\Package\Theme\Data\ThemeInstallResult;
use TotalCMS\Support\OperationResult;

/** What installing a package did: the extension installer's result, the JumpStart importer's report, or what a theme wrote to the site. */
final readonly class PackageInstallResult
{
	public function __construct(
		public PackageManifest $manifest,
		public ?InstallResult $extension = null,
		public ?OperationResult $import = null,
		public ?ThemeInstallResult $theme = null,
	) {
	}

	/** A JumpStart import that finished with errors is not a success, nor is a theme whose sample content failed; an extension that installed is. */
	public function succeeded(): bool
	{
		if ($this->theme instanceof ThemeInstallResult) {
			return $this->theme->succeeded();
		}

		return !$this->import instanceof OperationResult || $this->import->success;
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'package'   => $this->manifest->toArray(),
			'success'   => $this->succeeded(),
			'extension' => $this->extension?->toArray(),
			'import'    => $this->import?->toArray(),
			'theme'     => $this->theme?->toArray(),
		];
	}
}
