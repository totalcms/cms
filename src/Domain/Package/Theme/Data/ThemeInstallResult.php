<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Theme\Data;

/**
 * What installing a theme did to the site. A file the site already had is
 * kept unless the install was told to replace it, so "kept" is what the
 * theme brought and did not write.
 */
final readonly class ThemeInstallResult
{
	/**
	 * @param int         $templates       templates written
	 * @param int         $assets          assets written
	 * @param bool|null   $contentImported null when the theme has no sample content
	 * @param string      $contentError    why the sample content was not imported, or ''
	 * @param string|null $previousVersion the version of this theme the site had installed before
	 */
	public function __construct(
		public string $id,
		public int $templates,
		public int $templatesKept,
		public int $assets,
		public int $assetsKept,
		public ?bool $contentImported = null,
		public string $contentError = '',
		public bool $isUpdate = false,
		public ?string $previousVersion = null,
	) {
	}

	/** The templates and assets are written either way; sample content that failed is what makes it a failure. */
	public function succeeded(): bool
	{
		return $this->contentImported !== false;
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id'              => $this->id,
			'templates'       => $this->templates,
			'templatesKept'   => $this->templatesKept,
			'assets'          => $this->assets,
			'assetsKept'      => $this->assetsKept,
			'contentImported' => $this->contentImported,
			'contentError'    => $this->contentError,
			'isUpdate'        => $this->isUpdate,
			'previousVersion' => $this->previousVersion,
		];
	}
}
