<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension\Service;

use TotalCMS\Domain\Extension\Data\ExtensionManifest;
use TotalCMS\Domain\Extension\Exception\EntrypointLoadException;

/**
 * Loads an extension's own classes from the folders its manifest names:
 *
 *     "autoload": { "psr-4": { "Acme\\SeoPro\\": "src/" } }
 *
 * A namespace also takes a list of folders (`["src/", "lib/"]`), searched in
 * the order given.
 *
 * The same block a `composer.json` carries, so an extension that is also a
 * Composer package writes it once in each file. It is for the copies Composer
 * does not install (a zip in `tcms-data/extensions/`, the site's own
 * `extensions/` folder), which otherwise need a `vendor/autoload.php` or a
 * list of `require_once` lines in the entry file. On a Composer install the
 * project's autoloader finds the class first and this one is never asked.
 */
final class ExtensionAutoloader
{
	/** @var array<string,true> extension folders already registered in this process */
	private static array $registered = [];

	/**
	 * @throws EntrypointLoadException When a folder leaves the extension, or a namespace is reserved (see ReservedNamespaces)
	 */
	public static function register(ExtensionManifest $manifest, string $extPath): void
	{
		if ($manifest->autoload === [] || isset(self::$registered[$extPath])) {
			return;
		}

		$folders = [];
		foreach ($manifest->autoload as $namespace => $paths) {
			$prefix = trim($namespace, '\\') . '\\';

			// Core's own namespace, as for container definitions: only an
			// extension shipped in the package lives under it.
			if (str_starts_with($prefix, 'TotalCMS\\') && !$manifest->bundled) {
				throw new EntrypointLoadException("autoload: the namespace '{$namespace}' belongs to Total CMS");
			}

			// And the namespace of Total CMS's own extensions, for any other vendor.
			$refusal = ReservedNamespaces::refusal($prefix, $manifest->id);
			if ($refusal !== null) {
				throw new EntrypointLoadException("autoload: '{$namespace}' cannot be used: {$refusal}");
			}

			foreach ($paths as $folder) {
				$folder = trim(str_replace('\\', '/', $folder), '/');
				if (in_array('..', explode('/', $folder), true)) {
					throw new EntrypointLoadException("autoload: '{$folder}' is outside the extension");
				}

				$folders[$prefix][] = rtrim($extPath . '/' . $folder, '/');
			}
		}

		self::$registered[$extPath] = true;

		spl_autoload_register(static function (string $class) use ($folders): void {
			foreach ($folders as $prefix => $paths) {
				if (!str_starts_with($class, $prefix)) {
					continue;
				}

				$relative = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
				foreach ($paths as $folder) {
					if (is_file($folder . '/' . $relative)) {
						require_once $folder . '/' . $relative;

						return;
					}
				}
			}
		});
	}
}
