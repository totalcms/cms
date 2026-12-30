<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Data;

/**
 * How far an import is trusted: what it may write, and whether it is held
 * to the sizes of a file somebody uploaded.
 *
 * The caller says which, once, and the reader, the plan and the run all ask
 * this. Each level may do what the one before it may.
 *
 * What runs code is the `automations` collection, whose handler is
 * unsandboxed PHP: writing it is running code on the server. Access groups
 * decide who gets in. Both are a super admin's to add, as
 * SystemCollectionGuardMiddleware holds on the generic write path.
 */
enum ImportTrust
{
	/**
	 * Nobody with a super admin's authority stands behind the file: an API
	 * key, a user who is not a super admin, a package nobody said yes to.
	 * Nothing that runs code, no access groups, an upload's sizes.
	 */
	case None;

	/**
	 * A super admin stands behind what the file holds: their session, a key
	 * only they can make, their yes to a package's review, or a command run
	 * at the site's shell. It may bring what runs code and access groups.
	 * It is still held to an upload's sizes: it came from somewhere else.
	 */
	case Code;

	/**
	 * The operator's own export, imported at their own shell
	 * (`tcms jumpstart:import`). As Code, and not held to any size, so it
	 * can bring a whole site.
	 */
	case WholeSite;

	/** Whether the import may write what runs code or decides who gets in. */
	public function allowsCode(): bool
	{
		return $this !== self::None;
	}

	/** Whether the file is held to the counts and sizes of one somebody uploaded. */
	public function capsSize(): bool
	{
		return $this !== self::WholeSite;
	}
}
