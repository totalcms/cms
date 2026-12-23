<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Data;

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

	public function label(): string
	{
		return match ($this) {
			self::Extension => 'Extension',
			self::JumpStart => 'JumpStart',
		};
	}
}
