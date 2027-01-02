<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Automation\Service;

use TotalCMS\Domain\Extension\Data\AutomationDefinition;

/**
 * In-memory registry of the automations whose handler is code: the ones
 * extensions contribute, keyed `{extensionId}:{automationId}`, and core's own,
 * keyed `core:{automationId}`. Core's are put in when the container builds the
 * registry (config/container.php lists them); an extension's are added once per
 * request by ExtensionManager::bootAll() (from enabled, permitted extensions).
 * AutomationLoader reads it, so both join the schedule/event dispatch alongside
 * file-based ones. A shared (singleton) container service, so boot's writes
 * are visible to every later read.
 */
final class AutomationRegistry
{
	/** Who core's own automations belong to, where an extension's has its `{vendor}/{name}`. */
	public const string CORE = 'core';

	/** @var array<string,AutomationDefinition> */
	private array $automations = [];

	/**
	 * Add one of core's own automations. It runs, is listed and keeps its
	 * run history as `core:{id}`.
	 */
	public function registerCore(AutomationDefinition $definition): void
	{
		$this->automations[self::CORE . ':' . $definition->id] = $definition;
	}

	/** @return array<string,AutomationDefinition> core's own, by key */
	public function core(): array
	{
		return array_filter(
			$this->automations,
			static fn (string $key): bool => str_starts_with($key, self::CORE . ':'),
			ARRAY_FILTER_USE_KEY,
		);
	}

	public function register(string $key, AutomationDefinition $definition): void
	{
		$this->automations[$key] = $definition;
	}

	/** @return array<string,AutomationDefinition> */
	public function all(): array
	{
		return $this->automations;
	}

	public function get(string $key): ?AutomationDefinition
	{
		return $this->automations[$key] ?? null;
	}
}
