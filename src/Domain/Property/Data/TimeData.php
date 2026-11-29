<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Property\Data;

/**
 * Time type property data.
 */
class TimeData extends PropertyData implements \Stringable
{
	public string $time;

	public function __construct(string $time = '', public array $settings = [])
	{
		if ($time !== '' && !$this->verifyTime($time)) {
			throw new \InvalidArgumentException('Invalid Time');
		}

		$this->time = $time;
	}

	private function verifyTime(string $time): bool
	{
		$strtotime = strtotime($time);

		return $time === date('H:i', $strtotime ?: 0);
	}

	#[\Override]
	public function transform(): string
	{
		return (string)$this;
	}

	#[\Override]
	public function __toString(): string
	{
		return $this->time;
	}
}
