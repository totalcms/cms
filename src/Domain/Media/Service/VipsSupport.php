<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Media\Service;

use Intervention\Image\Drivers\Vips\Driver;

/**
 * Whether this server can make images with libvips.
 *
 * libvips reads and writes an image in strips and never holds the whole of a
 * large one, which makes it several times faster than Imagick and far lighter
 * on memory. It is reached through PHP's FFI extension, and that is three
 * things a server may lack: the driver package, FFI switched on for web
 * requests (`ffi.enable`), and the libvips library itself. Asking is the only
 * way to know, so this asks once per request and remembers.
 *
 * Like ImagickSupport, it answers "usable", not "loaded".
 */
final class VipsSupport
{
	private static ?bool $usable = null;

	/** @var array<string,bool> */
	private static array $writes = [];

	public static function isUsable(): bool
	{
		return self::$usable ??= self::probe();
	}

	/** libvips here can write the format ('jxl', 'avif'…). */
	public static function canWrite(string $format): bool
	{
		$format = strtolower($format);

		if (!self::isUsable()) {
			return false;
		}

		try {
			return self::$writes[$format] ??= new Driver()->supports($format);
		} catch (\Throwable) {
			return self::$writes[$format] = false;
		}
	}

	/** Forget what was found. For tests. */
	public static function reset(): void
	{
		self::$usable = null;
		self::$writes = [];
	}

	/**
	 * Give the process a language before libvips loads, when it has none.
	 *
	 * libvips looks its messages up through gettext as it starts. With no
	 * LC_ALL, LC_MESSAGES or LANG in the environment, gettext on macOS asks
	 * CoreFoundation for the user's language, and macOS ends a forked process
	 * that does: under Apache or PHP-FPM, whose workers are forks and are
	 * started with an empty environment, that was a crashed worker and a
	 * request with no response, which PHP cannot catch.
	 *
	 * `C` is what a process with no language already is, so nothing else
	 * about it changes.
	 */
	public static function nameTheLanguage(): void
	{
		foreach (['LC_ALL', 'LC_MESSAGES', 'LANG'] as $name) {
			if ((string)getenv($name) !== '') {
				return;
			}
		}

		putenv('LANG=C');
	}

	private static function probe(): bool
	{
		if (!extension_loaded('ffi') || !class_exists(Driver::class)) {
			return false;
		}

		self::nameTheLanguage();

		try {
			// Loads libvips through FFI. Throws when FFI is not allowed for
			// this kind of request, or the library is not installed.
			new Driver()->checkHealth();

			return true;
		} catch (\Throwable) {
			return false;
		}
	}
}
