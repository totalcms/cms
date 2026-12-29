<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Theme\Data;

/** A theme that was stored on the site. */
final readonly class ThemeInstallResult
{
	public function __construct(
		public string $id,
		public string $path,
		public int $templates,
		public int $assets,
		public bool $isUpdate = false,
		public ?string $previousVersion = null,
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id'              => $this->id,
			'path'            => $this->path,
			'templates'       => $this->templates,
			'assets'          => $this->assets,
			'isUpdate'        => $this->isUpdate,
			'previousVersion' => $this->previousVersion,
		];
	}
}
