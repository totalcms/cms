<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Data;

/**
 * The two kinds of engagement a visitor leaves on an object. The value is the
 * reserved schema its collection uses, or inherits.
 */
enum EngagementKind: string
{
	case Review  = 'reviews';
	case Comment = 'comments';

	/**
	 * The field types that keep this kind's aggregate on the object. Reviews
	 * feed three: a like, a rating and a review ({@see RatingFieldType}).
	 *
	 * @return list<string>
	 */
	public function fieldTypes(): array
	{
		return match ($this) {
			self::Review  => RatingFieldType::names(),
			self::Comment => ['comments'],
		};
	}

	/** Whether a field of this type keeps this kind's aggregate. */
	public function keptBy(mixed $fieldType): bool
	{
		return is_string($fieldType) && in_array($fieldType, $this->fieldTypes(), true);
	}

	/** The field setting that names the collection the reviews or comments live in. */
	public function settingKey(): string
	{
		return match ($this) {
			self::Review  => 'reviews',
			self::Comment => 'collection',
		};
	}

	/** The kind whose aggregate a field of this type keeps, or null for any other field. */
	public static function ofField(string $fieldType): ?self
	{
		return match (true) {
			self::Review->keptBy($fieldType)  => self::Review,
			self::Comment->keptBy($fieldType) => self::Comment,
			default                           => null,
		};
	}
}
