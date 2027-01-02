<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Theme\Data;

/**
 * What installing a theme did to the site. A file the site already had is
 * kept unless the install was told to replace it: then the theme's took its
 * place, and it is counted among the files written.
 */
final readonly class ThemeInstallResult
{
	/**
	 * @param int         $templates         templates written, the replaced ones included
	 * @param int         $templatesExisting of the theme's templates, the ones the site already had
	 * @param int         $assets            assets written, the replaced ones included
	 * @param int         $assetsExisting    of the theme's assets, the ones the site already had
	 * @param bool|null   $contentImported   null when the theme has no sample content
	 * @param string      $contentError      why the sample content was not imported, or ''
	 * @param string|null $previousVersion   the version of this theme the site had installed before
	 * @param bool        $replaced          whether the files the site already had were replaced, not kept
	 */
	public function __construct(
		public string $id,
		public int $templates,
		public int $templatesExisting,
		public int $assets,
		public int $assetsExisting,
		public ?bool $contentImported = null,
		public string $contentError = '',
		public bool $isUpdate = false,
		public ?string $previousVersion = null,
		public bool $replaced = false,
	) {
	}

	/** The templates and assets are written either way; sample content that failed is what makes it a failure. */
	public function succeeded(): bool
	{
		return $this->contentImported !== false;
	}

	/** Templates the theme brought and did not write, because the site had them. */
	public function templatesKept(): int
	{
		return $this->replaced ? 0 : $this->templatesExisting;
	}

	public function templatesReplaced(): int
	{
		return $this->replaced ? $this->templatesExisting : 0;
	}

	/** Assets the theme brought and did not write, because the site had them. */
	public function assetsKept(): int
	{
		return $this->replaced ? 0 : $this->assetsExisting;
	}

	public function assetsReplaced(): int
	{
		return $this->replaced ? $this->assetsExisting : 0;
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id'                => $this->id,
			'templates'         => $this->templates,
			'templatesKept'     => $this->templatesKept(),
			'templatesReplaced' => $this->templatesReplaced(),
			'assets'            => $this->assets,
			'assetsKept'        => $this->assetsKept(),
			'assetsReplaced'    => $this->assetsReplaced(),
			'contentImported'   => $this->contentImported,
			'contentError'      => $this->contentError,
			'isUpdate'          => $this->isUpdate,
			'previousVersion'   => $this->previousVersion,
		];
	}
}
