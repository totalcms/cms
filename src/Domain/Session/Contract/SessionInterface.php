<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Session\Contract;

/**
 * The values of the visitor's session. What most of core asks for: a class
 * that only reads and writes values never needs to know how a session starts.
 */
interface SessionInterface
{
	/**
	 * The value stored under a key, or the default when there is none.
	 */
	public function get(string $key, mixed $default = null): mixed;

	/**
	 * @return array<string,mixed>
	 */
	public function all(): array;

	public function set(string $key, mixed $value): void;

	/**
	 * @param array<string,mixed> $values
	 */
	public function setValues(array $values): void;

	public function has(string $key): bool;

	public function delete(string $key): void;

	/**
	 * Removes every value. The session itself stays open.
	 */
	public function clear(): void;

	public function getFlash(): FlashInterface;
}
