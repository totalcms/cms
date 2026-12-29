<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Data;

/**
 * The field of one object that a review or comment belongs to, with the
 * field's settings as they apply to that object (schema, then collection,
 * then the object's own).
 */
final readonly class EngagementTarget
{
	/**
	 * @param string              $collection the collection of the object responded to
	 * @param string              $id         that object's id
	 * @param string              $property   the property that keeps the aggregate
	 * @param string              $engagement  the collection the reviews or comments live in
	 * @param array<string,mixed> $settings   the field's resolved settings
	 * @param string              $field      the property's field type: `like`, `rating`, `reviews` or `comments`
	 */
	public function __construct(
		public string $collection,
		public string $id,
		public string $property,
		public string $engagement,
		public array $settings,
		public EngagementKind $kind,
		public string $field = '',
	) {
	}

	/** Whether a member may send a title and words with a value: a `reviews` field only. */
	public function takesWords(): bool
	{
		return RatingFieldType::tryFrom($this->field)?->takesWords() ?? false;
	}

	/** The top of the rating scale; 0 for a comments field. */
	public function max(): int
	{
		$max = $this->settings['max'] ?? 0;

		return is_int($max) ? $max : 0;
	}

	/**
	 * The rating under which a review waits for approval (`moderateBelow`),
	 * or 0 when every rating is taken as it comes. A `reviews` field only:
	 * a rating with nothing to read gives a moderator nothing to judge.
	 */
	public function moderateBelow(): int
	{
		$below = $this->settings['moderateBelow'] ?? 0;
		if (is_string($below) && ctype_digit($below)) {
			$below = (int)$below;
		}

		return is_int($below) && $below > 1 && $this->takesWords() ? $below : 0;
	}

	/** A boolean setting, or $default when the field does not set it. */
	public function flag(string $setting, bool $default): bool
	{
		$value = $this->settings[$setting] ?? $default;

		return is_bool($value) ? $value : in_array($value, [1, '1', 'true', 'on'], true);
	}
}
