<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Data;

/**
 * Whether a site owns the paid product an extension names.
 *
 * `Unknown` is its own answer and is treated as the benefit of the doubt:
 * a site is told it lacks a product only on a signed answer that says so. A
 * license server that cannot be reached, an offline license file and the old
 * license server (which lists no products at all) all leave it unknown.
 */
enum PaidStatus: string
{
	/** The extension names no product: it is not sold. */
	case Free = 'free';

	case Licensed = 'licensed';

	/** A signed license answer that does not carry the product. */
	case NotLicensed = 'not_licensed';

	case Unknown = 'unknown';
}
