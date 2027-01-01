<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Session\Contract;

/**
 * Messages kept in the session for the next page to show once.
 */
interface FlashInterface
{
	public function add(string $key, string $message): void;

	/**
	 * The messages under a key. Reading them removes them.
	 *
	 * @return array<int|string,string>
	 */
	public function get(string $key): array;

	public function has(string $key): bool;

	public function clear(): void;

	/**
	 * @param array<int|string,string> $messages
	 */
	public function set(string $key, array $messages): void;

	/**
	 * Every message, by key. Reading them removes them.
	 *
	 * @return array<string,array<int|string,string>>
	 */
	public function all(): array;
}
