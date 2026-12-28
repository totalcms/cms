<?php

declare(strict_types=1);

namespace TotalCMS\Middleware\License;

use TotalCMS\Domain\License\Data\EditionFeature;

/**
 * Gates the rating and comment routes by edition: Standard or higher.
 */
readonly class RatingsEditionMiddleware extends BaseEditionMiddleware
{
	#[\Override]
	protected function getFeature(): EditionFeature
	{
		return EditionFeature::RATINGS;
	}
}
