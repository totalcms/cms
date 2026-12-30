<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension\Data;

/**
 * What {@see \TotalCMS\Domain\Extension\ExtensionContext::installCollection()}
 * found or did. Two of the three leave a collection the extension can use;
 * an installer that reports on its work tells them apart from the third.
 */
enum CollectionInstall
{
	/** The collection was made by this call: the moment to add starting records. */
	case Created;

	/** It was already there on the schema asked for, and is as its owner has it. */
	case Existing;

	/** This site cannot have it: the schema is not there, or the edition lacks it. Nothing was made. */
	case Skipped;

	/** Whether this call made the collection. */
	public function created(): bool
	{
		return $this === self::Created;
	}

	/** Whether the collection is on the site now, made by this call or before it. */
	public function available(): bool
	{
		return $this !== self::Skipped;
	}
}
