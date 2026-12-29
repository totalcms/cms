<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Access\Data;

use TotalCMS\Domain\Auth\Access\Service\FileAccessManager;

/**
 * What a request for a file meets at its collection's access groups: the
 * outcome of a {@see FileAccessManager} check.
 *
 * Each entry point maps the two refusals onto its own answer. A download
 * link sends a visitor to the login page and shows a member the denied page;
 * a stream or a raw upload has no page to show, so both are a 403.
 */
enum FileDecision: string
{
	/** The file does not answer to access groups: anyone may have it. */
	case Open = 'open';

	/** The file is protected, and the signed-in user may have it. */
	case Allow = 'allow';

	/** The file is protected, and nobody is signed in. */
	case Login = 'login';

	/** The file is protected, and the signed-in user is in none of its groups. */
	case Deny = 'deny';

	/** Whether the entry point may go on to serve the file. */
	public function passes(): bool
	{
		return $this === self::Open || $this === self::Allow;
	}

	/** Whether access groups stand in front of the file, whoever is asking. */
	public function isProtected(): bool
	{
		return $this !== self::Open;
	}

	/** What a 403 says for a refusal, or null when the file may be served. */
	public function refusal(): ?string
	{
		return match ($this) {
			self::Login => 'Authentication required',
			self::Deny  => 'Access denied',
			default     => null,
		};
	}
}
