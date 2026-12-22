<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Exception;

use TotalCMS\Support\SiteOrigin;

/**
 * The site's domain is not known, so there is no site to ask the license
 * server about.
 *
 * It happens on the command line, which has no Host header: the domain is
 * `domain` from config/tcms.php, or else the one a page request last
 * recorded ({@see SiteOrigin}). With neither, and no stored answer, the
 * license was not looked up at all, which is not the same as a site without
 * a license. A command that refuses for the license says this, not what the
 * site would have to buy.
 */
class UnknownDomainException extends LicenseException
{
	public const string HELP = "The site's domain is not known on the command line, so its license cannot be checked. "
		. "Set 'domain' in config/tcms.php, or load a page of the site in a browser, then run the command again.";

	public function __construct()
	{
		parent::__construct(self::HELP);
	}
}
