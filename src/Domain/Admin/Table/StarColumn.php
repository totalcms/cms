<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\Table;

use TotalCMS\Domain\Engagement\Data\ResponseKind;
use TotalCMS\Domain\Engagement\Service\ResponseCollections;

/**
 * Which column of a collection table is drawn as stars: the `value` of a
 * review, in a collection whose schema is `reviews` or inherits it. Asked by
 * the table and by the single cell an inline edit draws again, so the two
 * agree.
 */
final readonly class StarColumn
{
	public const string PROPERTY = 'value';

	public function __construct(private ResponseCollections $responses)
	{
	}

	public function applies(string $collection, string $property): bool
	{
		return $property === self::PROPERTY && $this->responses->kindOf($collection) === ResponseKind::Review;
	}
}
