<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Data;

use TotalCMS\Domain\Extension\Service\Install\InstallResult;
use TotalCMS\Support\OperationResult;

/** What installing a package did: the extension installer's result, or the JumpStart importer's report. */
final readonly class PackageInstallResult
{
	public function __construct(
		public PackageManifest $manifest,
		public ?InstallResult $extension = null,
		public ?OperationResult $import = null,
	) {
	}

	/** A JumpStart import that finished with errors is not a success; an extension that installed is. */
	public function succeeded(): bool
	{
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
		];
	}
}
