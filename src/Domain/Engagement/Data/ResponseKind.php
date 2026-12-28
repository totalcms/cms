<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Data;

/**
 * The two kinds of response a visitor leaves on an object. The value is the
 * reserved schema its collection uses, or inherits.
 */
enum ResponseKind: string
{
	case Review  = 'reviews';
	case Comment = 'comments';

	/** The field type that keeps this kind's aggregate on the object. */
	public function fieldType(): string
	{
		return match ($this) {
			self::Review  => 'rating',
			self::Comment => 'comments',
		};
	}

	/** The field setting that names the collection the responses live in. */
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
		return match ($fieldType) {
			'rating'   => self::Review,
			'comments' => self::Comment,
			default    => null,
		};
	}
}
