<?php

namespace TotalCMS\Domain\Property\Data;

/**
 * Number type property data.
 */
class NumberData extends PropertyData implements \Stringable
{
	public float $number;

	public function __construct(string|int|float $number = 0, public array $settings = [])
	{
		$this->number = floatval($number);
	}

	#[\Override]
	public function transform(): float
	{
		return $this->number;
	}

	#[\Override]
	public function __toString(): string
	{
		return (string)$this->number;
	}

	#[\Override]
	public static function defaultValue(mixed $value, mixed $default): mixed
	{
		if (isset($default) && $value === null) {
			// Set the value from the schema default
			return floatval($default);
		}

		return $value;
	}
}
