<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Property\Data;

/**
 *  @SuppressWarnings("PHPMD.NumberOfChildren")
 */
class PropertyData implements PropertyDataInterface, \Stringable
{
	/** @param array<string,mixed> $settings */
	public function __construct(public string $id, public array $settings = [])
	{
	}

	/**
	 * transform the property data.
	 */
	#[\Override]
	public function transform(): mixed
	{
		return null;
	}

	public static function defaultValue(mixed $value, mixed $default): mixed
	{
		if (isset($default) && $value === null) {
			// Set the value from the schema default
			return $default;
		}

		return $value;
	}

	#[\Override]
	public function __toString(): string
	{
		return $this->id;
	}
}
