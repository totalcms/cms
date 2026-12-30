<?php

declare(strict_types=1);

namespace TotalCMS\Support;

use DI\CompiledContainer;
use DI\DependencyException;

/**
 * The parent of the container PHP-DI compiles in production, with one thing
 * added: a service can be given as a factory that runs the first time the
 * service is asked for.
 *
 * A compiled container refuses a definition added at runtime (see
 * `CompiledContainer::setDefinition()`), and takes only finished values. So
 * the services an extension registers used to be built during registration,
 * all of them, on every request, whether the request used one or not. The
 * uncompiled container in dev has always built them on first use; this gives
 * production the same.
 *
 * `ContainerFactory` names this class when it switches compilation on, and
 * it is part of the compiled class's name, so a container compiled before
 * this existed is not reused.
 */
abstract class LazyCompiledContainer extends CompiledContainer
{
	/** @var array<string,callable(self):mixed> factories not yet run, by service id */
	private array $deferred = [];

	/**
	 * Register a service to be built by $factory on the first get().
	 *
	 * @param callable(self):mixed $factory
	 */
	public function defer(string $id, callable $factory): void
	{
		unset($this->resolvedEntries[$id]);
		$this->deferred[$id] = $factory;
	}

	#[\Override]
	public function get(string $id): mixed
	{
		if (!isset($this->deferred[$id])) {
			return parent::get($id);
		}

		if (isset($this->entriesBeingResolved[$id])) {
			$chain = implode(' -> ', [...array_keys($this->entriesBeingResolved), $id]);

			throw new DependencyException("Circular dependency detected while trying to resolve entry '{$id}': Dependencies: {$chain}");
		}

		$this->entriesBeingResolved[$id] = true;

		try {
			// A factory that throws stays deferred: the next get() tries again,
			// as a PHP-DI factory definition does.
			$value = ($this->deferred[$id])($this);
		} finally {
			unset($this->entriesBeingResolved[$id]);
		}

		unset($this->deferred[$id]);
		$this->resolvedEntries[$id] = $value;

		return $value;
	}

	#[\Override]
	public function has(string $id): bool
	{
		return isset($this->deferred[$id]) || parent::has($id);
	}

	#[\Override]
	public function set(string $name, mixed $value): void
	{
		unset($this->deferred[$name]);
		parent::set($name, $value);
	}

	/**
	 * A deferred service counts as known, so two extensions cannot register
	 * the same id whichever of them is asked first.
	 *
	 * @return list<string>
	 */
	#[\Override]
	public function getKnownEntryNames(): array
	{
		$names = array_unique([...parent::getKnownEntryNames(), ...array_keys($this->deferred)]);
		sort($names);

		return $names;
	}
}
