<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Property\Data;

/**
 * List type property data.
 */
class ListData extends PropertyData implements \Stringable
{
	/** @var array<string> */
	public array $list;

	/** @param array<string>|string $list */
	public function __construct(array|string $list = [], public array $settings = [])
	{
		// Convert string input to array if needed
		if (is_string($list)) {
			$list = $list === '' ? [] : explode(',', $list);
		}

		$this->list = $this->repairList($list);
	}

	/**
	 * @param array<mixed> $list
	 *
	 * @return array<string>
	 * */
	private function repairList(array $list): array
	{
		$list = array_filter($list);
		$list = array_unique($list);
		$list = array_values($list);
		$list = array_map(strval(...), $list);

		if (!$this->verifyList($list)) {
			throw new \InvalidArgumentException('List must be a list:' . json_encode($list));
		}

		return $list;
	}

	/** @param array<mixed> $list */
	private function verifyList(array $list): bool
	{
		if (!array_is_list($list)) {
			return false;
		}
		foreach ($list as $item) {
			if (!is_scalar($item)) {
				return false;
			}
		}

		return true;
	}

	/** @return array<string> */
	#[\Override]
	public function transform(): array
	{
		return $this->list;
	}

	#[\Override]
	public function __toString(): string
	{
		return implode(',', $this->list);
	}
}
