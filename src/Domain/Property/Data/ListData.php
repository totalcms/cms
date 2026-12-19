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

		// Checked before anything turns an item into a string: array_unique()
		// and strval() both make the word "Array" of a nested value, with a
		// warning and no error, and that word was what got saved.
		if (!array_all($list, static fn (mixed $item): bool => is_scalar($item))) {
			throw new \InvalidArgumentException('A list item must be text or a number: ' . json_encode($list));
		}

		$list = array_unique($list);
		$list = array_values($list);

		return array_map(strval(...), $list);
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
