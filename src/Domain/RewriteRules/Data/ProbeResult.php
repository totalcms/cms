<?php

declare(strict_types=1);

namespace TotalCMS\Domain\RewriteRules\Data;

/** What the web server did with a request into the rewrite test folder. */
enum ProbeResult
{
	/** The expected file came back. */
	case Works;

	/** Not found: the server does not read .htaccess rewrite rules. */
	case Ignored;

	/** A server error: the server rejects them. */
	case Error;

	/** No answer that says either way (no connection, a login, a redirect elsewhere). */
	case Unknown;
}
