<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Install\Data;

/**
 * What a package holds. A kind is read from the package's contents, never
 * taken on the word of whoever supplied the link.
 */
enum PackageKind: string
{
	/** PHP code for tcms-data/extensions: a zip with an extension.json. */
	case Extension = 'extension';

	/** Schemas, collections and sample content: a jumpstart.json, alone or in a zip. */
	case JumpStart = 'jumpstart';

	/**
	 * Templates, assets and sample content for a Site Builder site: a starter
	 * that comes from outside Total CMS. Stored on install, used by
	 * `tcms builder:init`.
	 */
	case Theme = 'theme';

	public function label(): string
	{
		return match ($this) {
			self::Extension => 'Extension',
			self::JumpStart => 'JumpStart',
			self::Theme     => 'Theme',
		};
	}
}
