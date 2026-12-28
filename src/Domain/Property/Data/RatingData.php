<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Property\Data;

use TotalCMS\Domain\Engagement\Data\RatingAggregate;

/**
 * The `rating` property of a rated object: the aggregate of its approved
 * reviews (see {@see RatingAggregate}). The reviews themselves are objects in
 * the collection the field's `reviews` setting names.
 *
 * Only the site writes it: the property is server-only by its type
 * ({@see \TotalCMS\Domain\Schema\Data\SchemaData::SERVER_OWNED_FIELDS}).
 */
class RatingData extends PropertyData
{
	/** @var array<int|string,mixed> The stored aggregate; empty before the first review is counted. */
	private array $stored;

	/**
	 * @param mixed               $value    the stored aggregate, or its JSON from a form
	 * @param array<string,mixed> $settings
	 */
	public function __construct(mixed $value = [], public array $settings = [])
	{
		if (is_string($value) && str_starts_with($value, '{')) {
			$value = json_decode($value, true);
		}

		$this->stored = is_array($value) ? $value : [];
	}

	/**
	 * The normalized aggregate, or an empty array when nothing is stored.
	 *
	 * @return array<string,mixed>
	 */
	#[\Override]
	public function transform(): array
	{
		return $this->stored === [] ? [] : $this->aggregate()->toArray();
	}

	/** The average, with two decimals. */
	#[\Override]
	public function __toString(): string
	{
		return number_format($this->aggregate()->average, 2, '.', '');
	}

	private function aggregate(): RatingAggregate
	{
		$max = $this->settings['max'] ?? 0;

		return RatingAggregate::fromArray($this->stored, is_int($max) ? $max : 0);
	}
}
