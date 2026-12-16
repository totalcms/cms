<?php

declare(strict_types=1);

namespace TotalCMS\Domain\OAuth\Data;

/** How an OAuth client came to be known to this site. */
enum OAuthClientKind
{
	/** An admin made it by hand. It is never removed on its own. */
	case Admin;

	/** It registered itself (RFC 7591) and holds a secret. */
	case Registered;

	/** Its id is the URL of a document that describes it. It has no secret. */
	case Document;
}
