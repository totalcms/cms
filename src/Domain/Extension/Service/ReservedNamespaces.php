<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension\Service;

/**
 * The two namespaces an extension may not put its classes or services in.
 *
 * - `TotalCMS\` is core. A service registered under it would replace a core
 *   class in the container. The extensions shipped in the package live in
 *   `TotalCMS\Bundled\`, which is open: a site's own copy of a bundled
 *   extension (the way to patch one before the next release) keeps that
 *   namespace.
 * - `TotalCMSExt\` is the namespace of the extensions Total CMS publishes
 *   itself, vendor `totalcms`. An extension that started as a copy of one of
 *   them and kept the namespace declares the same classes: with both
 *   installed PHP stops on the second declaration.
 *
 * This catches a mistake, it is not a signature: nothing stops a folder from
 * being named `totalcms`. The marketplace is what refuses that vendor from
 * anyone else.
 */
final class ReservedNamespaces
{
	private const string CORE            = 'TotalCMS\\';
	private const string BUNDLED         = 'TotalCMS\\Bundled\\';
	private const string OFFICIAL        = 'TotalCMSExt\\';
	private const string OFFICIAL_VENDOR = 'totalcms';

	/**
	 * Why the extension may not use a class name, namespace or service id,
	 * or null when it may.
	 *
	 * @param string $name        a class name, a namespace prefix or a container service id
	 * @param string $extensionId `vendor/name`
	 */
	public static function refusal(string $name, string $extensionId): ?string
	{
		$name = ltrim($name, '\\');

		if (str_starts_with($name, self::CORE) && !str_starts_with($name, self::BUNDLED)) {
			return 'the TotalCMS\\ namespace belongs to Total CMS';
		}

		if (str_starts_with($name, self::OFFICIAL) && strstr($extensionId, '/', true) !== self::OFFICIAL_VENDOR) {
			return "the TotalCMSExt\\ namespace belongs to Total CMS's own extensions";
		}

		return null;
	}
}
