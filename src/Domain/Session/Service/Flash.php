<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Session\Service;

use TotalCMS\Domain\Session\Contract\FlashInterface;

/**
 * Flash messages, kept under one key of the session's values.
 */
final class Flash implements FlashInterface
{
	/** @var array<string,mixed> */
	private array $storage;

	/**
	 * @param array<string,mixed> $storage the session's values, by reference
	 */
	public function __construct(array &$storage, private readonly string $storageKey = '_flash')
	{
		$this->storage = &$storage;
	}

	#[\Override]
	public function add(string $key, string $message): void
	{
		$messages         = $this->messages();
		$messages[$key][] = $message;

		$this->storage[$this->storageKey] = $messages;
	}

	#[\Override]
	public function get(string $key): array
	{
		$messages = $this->messages();
		if (!isset($messages[$key])) {
			return [];
		}

		$found = $messages[$key];
		unset($messages[$key]);
		$this->storage[$this->storageKey] = $messages;

		return $found;
	}

	#[\Override]
	public function has(string $key): bool
	{
		return isset($this->messages()[$key]);
	}

	#[\Override]
	public function clear(): void
	{
		unset($this->storage[$this->storageKey]);
	}

	#[\Override]
	public function set(string $key, array $messages): void
	{
		$all       = $this->messages();
		$all[$key] = $messages;

		$this->storage[$this->storageKey] = $all;
	}

	#[\Override]
	public function all(): array
	{
		$messages = $this->messages();
		$this->clear();

		return $messages;
	}

	/**
	 * @return array<string,array<int|string,string>>
	 */
	private function messages(): array
	{
		$stored = $this->storage[$this->storageKey] ?? [];
		if (!is_array($stored)) {
			return [];
		}

		$messages = [];
		foreach ($stored as $key => $list) {
			$messages[(string)$key] = array_map(strval(...), array_filter((array)$list, is_scalar(...)));
		}

		return $messages;
	}
}
