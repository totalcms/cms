<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Session\Service;

use TotalCMS\Domain\Session\Contract\FlashInterface;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Domain\Session\Contract\SessionManagerInterface;

/**
 * A session kept in an array and gone with the request. For a test, of core
 * or of an extension, that needs a session it can start and give a new id
 * without PHP's own.
 */
final class MemorySession implements SessionInterface, SessionManagerInterface
{
	/** @var array<string,mixed> */
	private array $storage;

	private Flash $flash;

	private string $id = '';

	private bool $started = false;

	public function __construct(private readonly string $name = 'app')
	{
		$values        = [];
		$this->storage = &$values;
		$this->flash   = new Flash($values);
	}

	#[\Override]
	public function getFlash(): FlashInterface
	{
		return $this->flash;
	}

	#[\Override]
	public function start(): void
	{
		if ($this->id === '') {
			$this->regenerateId();
		}

		$this->started = true;
	}

	#[\Override]
	public function isStarted(): bool
	{
		return $this->started;
	}

	#[\Override]
	public function regenerateId(): void
	{
		$this->id = str_replace('.', '', uniqid('sess_', true));
	}

	#[\Override]
	public function destroy(): void
	{
		$this->clear();
		$this->regenerateId();
	}

	#[\Override]
	public function getId(): string
	{
		return $this->id;
	}

	#[\Override]
	public function getName(): string
	{
		return $this->name;
	}

	#[\Override]
	public function get(string $key, mixed $default = null): mixed
	{
		return $this->storage[$key] ?? $default;
	}

	#[\Override]
	public function all(): array
	{
		return $this->storage;
	}

	#[\Override]
	public function set(string $key, mixed $value): void
	{
		$this->storage[$key] = $value;
	}

	#[\Override]
	public function setValues(array $values): void
	{
		foreach ($values as $key => $value) {
			$this->storage[$key] = $value;
		}
	}

	#[\Override]
	public function has(string $key): bool
	{
		return array_key_exists($key, $this->storage);
	}

	#[\Override]
	public function delete(string $key): void
	{
		unset($this->storage[$key]);
	}

	#[\Override]
	public function clear(): void
	{
		foreach (array_keys($this->storage) as $key) {
			unset($this->storage[$key]);
		}
	}

	#[\Override]
	public function save(): void
	{
	}
}
