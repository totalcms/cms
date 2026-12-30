<?php

declare(strict_types=1);

namespace TotalCMS\Support;

use DI\Container;
use DI\ContainerBuilder;

/**
 * Builds the PHP-DI container with production compilation enabled.
 *
 * In production (`$config->env === 'prod'`), PHP-DI compiles every definition
 * — both the explicit closures in `config/container.php` AND the autowired
 * classes that aren't listed there — into a single optimized PHP class
 * cached under `{cachedir}/container/`. Subsequent requests skip reflection
 * and closure invocation entirely; resolving any class is a method dispatch
 * on the compiled container.
 *
 * The compiled class name is keyed off the app version/build AND `container.php`'s
 * mtime, so any update (or an edited container.php) rolls forward to a fresh
 * compiled class on first request — old compiled files are never loaded, which
 * avoids stale-definition bugs (and OPcache serving old bytecode for a reused
 * filename) without requiring a manual cache clear.
 *
 * A compiled container is `include`d once and only regenerated when it's absent,
 * so a stale or corrupt file (partial write, PHP-version mismatch, or a manual /
 * Stacks-publish update that never ran our cache-clearing updater) is a fatal
 * ParseError on EVERY request until the file is deleted by hand. To avoid that,
 * `build()` self-heals: if building the compiled container throws, it wipes the
 * compiled files and boots uncompiled for that one request; the next request
 * recompiles cleanly.
 *
 * Know the limit of that self-heal: it covers what `build()` itself throws —
 * a compiled file that will not parse or load. PHP-DI resolves entries LAZILY,
 * so a compiled container that loads fine but holds a definition referencing
 * something no longer resolvable does not fail here. It fails later, at
 * `$container->get(...)`, far outside this try/catch, as a DependencyException
 * naming a class the caller never asked for. Nothing wipes the cache in that
 * case. The version/mtime keying above is what is actually relied on to
 * prevent it; the catch below is the backstop for a corrupt file, not for a
 * stale definition.
 *
 * The compiled class extends {@see LazyCompiledContainer}, which adds the one
 * thing a compiled container lacks: a service registered at runtime (an
 * extension's) that is built on first use.
 *
 * Dev / test environments build an uncompiled container — definitions are
 * live-editable, no cache invalidation to think about.
 */
final class ContainerFactory
{
	/** @var array<string,mixed> */
	private static array $overrides = [];

	/**
	 * Definitions laid over config/container.php in every container built
	 * after this call. The test suite binds its offline HTTP client here, so
	 * services resolved while the app boots never reach the network; a swap
	 * after the build comes too late for them. Production never calls it.
	 *
	 * @param array<string,mixed> $definitions
	 */
	public static function override(array $definitions): void
	{
		self::$overrides = $definitions + self::$overrides;
	}

	public static function build(): Container
	{
		$config = Config::init();

		if ($config->env !== 'prod') {
			return self::builder()->build();
		}

		$cacheDir = $config->cachedir . '/container';
		if (!is_dir($cacheDir)) {
			@mkdir($cacheDir, 0755, true);
		}

		// Can't compile (no writable cache dir) — run uncompiled.
		if (!is_dir($cacheDir) || !is_writable($cacheDir)) {
			return self::builder()->build();
		}

		try {
			return self::builder()
				->enableCompilation($cacheDir, self::compiledClassName(), LazyCompiledContainer::class)
				->build();
		} catch (\Throwable) {
			// The compiled container is stale or corrupt (see class docblock).
			// Wipe it and boot uncompiled this once so the site stays up instead
			// of white-screening; the next request regenerates a clean compile.
			self::wipeCompiledContainer($cacheDir);

			return self::builder()->build();
		}
	}

	/**
	 * A fresh builder with the base definitions loaded. Used for both the
	 * compiled attempt and the uncompiled fallback, so neither reuses a builder
	 * left in a partial state.
	 *
	 * @return ContainerBuilder<Container>
	 */
	private static function builder(): ContainerBuilder
	{
		$builder = new ContainerBuilder();
		$builder->addDefinitions(PathResolver::packageRoot() . '/config/container.php');
		if (self::$overrides !== []) {
			$builder->addDefinitions(self::$overrides);
		}

		return $builder;
	}

	/**
	 * Class name for the compiled container — incorporates the app version/build
	 * and container.php's mtime so a new build or an edited container.php produces
	 * a new class. Prevents stale-cache bugs on updates without a manual clear.
	 */
	private static function compiledClassName(): string
	{
		$path  = PathResolver::packageRoot() . '/config/container.php';
		$mtime = (int)@filemtime($path);
		// The parent class is in the key so a container compiled on another
		// parent (before LazyCompiledContainer) is not reused at the same version.
		$key = Version::get() . '|' . $mtime . '|' . $path . '|' . LazyCompiledContainer::class;

		return 'CompiledContainer_' . substr(sha1($key), 0, 12);
	}

	/**
	 * Delete every compiled container file so the next request regenerates one,
	 * invalidating OPcache per path in case a reused filename would otherwise
	 * serve stale/corrupt bytecode.
	 */
	private static function wipeCompiledContainer(string $cacheDir): void
	{
		foreach (glob($cacheDir . '/CompiledContainer_*.php') ?: [] as $file) {
			if (function_exists('opcache_invalidate')) {
				@opcache_invalidate($file, true);
			}
			@unlink($file);
		}
	}
}
