<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Property\Data;

use TotalCMS\Domain\Engagement\Data\CommentAggregate;

/**
 * The `comments` property of a commented object: the count of its approved
 * comments and the date of the newest (see {@see CommentAggregate}). The
 * comments themselves are objects in the collection the field's `collection`
 * setting names.
 *
 * Only the site writes it: the property is server-only by its type
 * ({@see \TotalCMS\Domain\Schema\Data\SchemaData::SERVER_OWNED_FIELDS}).
 */
class CommentsData extends PropertyData
{
	/** @var array<int|string,mixed> The stored aggregate; empty before the first comment is counted. */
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
		return $this->stored === [] ? [] : CommentAggregate::fromArray($this->stored)->toArray();
	}

	/** The number of approved comments. */
	#[\Override]
	public function __toString(): string
	{
		return (string)CommentAggregate::fromArray($this->stored)->total;
	}
}
