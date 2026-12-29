<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service\Import;

use TotalCMS\Infrastructure\Filesystem\UnsafeZipException;
use TotalCMS\Infrastructure\Filesystem\UntrustedZip;

/**
 * Read a JumpStart from disk, in either of the two forms it comes in:
 *
 *  - a JSON file, the definition on its own;
 *  - a zip, with `jumpstart.json` at its root or inside one folder, and the
 *    images and files of its objects under `files/` beside it.
 *
 * This is the one reader of that format: an import, its dry run and a
 * package all come through here, so they agree on what a JumpStart is.
 *
 * Nothing is unpacked. The zip's files are handed on as a source the
 * importer reads one entry at a time.
 */
final class JumpStartFile
{
	public const string DEFINITION = 'jumpstart.json';

	/** The largest definition read from a file somebody uploaded or linked to. */
	public const int MAX_JSON_BYTES = 32 * 1024 * 1024;

	/** The most entries such a zip may hold. */
	public const int MAX_ENTRIES = 20_000;

	/**
	 * @param bool $limited hold the file to MAX_JSON_BYTES and MAX_ENTRIES. Pass false
	 *                      only for a shell-trusted caller (the command line), which
	 *                      may bring a whole site
	 *
	 * @throws \RuntimeException naming what is wrong with the file
	 *
	 * @return array{definition: array<string,mixed>, files: ?FileSource}
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") The limit is the caller's one choice here.
	 */
	public static function read(string $path, bool $limited = true): array
	{
		if (!is_file($path)) {
			throw new \RuntimeException("Jumpstart file not found: {$path}");
		}

		if (!self::isZip($path)) {
			return ['definition' => self::definitionFile($path, $limited), 'files' => null];
		}

		try {
			$zip = UntrustedZip::open($path);
		} catch (UnsafeZipException) {
			throw new \RuntimeException('The zip is damaged and could not be opened.');
		}

		try {
			$prefix = UntrustedZip::folderOf($zip->names($limited ? self::MAX_ENTRIES : PHP_INT_MAX), self::DEFINITION);
			if ($prefix === null) {
				throw new \RuntimeException('This zip is not a JumpStart: it has no jumpstart.json at its root or inside a single folder.');
			}

			$definition = self::definitionIn($zip, $prefix, $limited);
		} catch (UnsafeZipException $e) {
			throw new \RuntimeException($e->getMessage(), 0, $e);
		} finally {
			$zip->close();
		}

		return ['definition' => $definition, 'files' => new ZipFileSource($path, $prefix)];
	}

	/** Whether the first bytes of the file are a zip's. */
	public static function isZip(string $path): bool
	{
		return UntrustedZip::isZip($path);
	}

	/**
	 * The definition of a JumpStart zip that is already open, for a caller
	 * that has more to read from it (a package reads its manifest too).
	 *
	 * @param string $prefix where `jumpstart.json` sits: `''`, or `folder/`
	 *
	 * @throws \RuntimeException    when the definition is not a JSON object
	 * @throws UnsafeZipException when it is missing, unreadable or, with `$limited`, too large
	 *
	 * @return array<string,mixed>
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") The limit is the caller's one choice here.
	 */
	public static function definitionIn(UntrustedZip $zip, string $prefix, bool $limited = true): array
	{
		return self::decode($zip->read($prefix . self::DEFINITION, $limited ? self::MAX_JSON_BYTES : PHP_INT_MAX));
	}

	/**
	 * A JumpStart that is not zipped: the definition on its own.
	 *
	 * @return array<string,mixed>
	 */
	private static function definitionFile(string $path, bool $limited): array
	{
		$size = filesize($path);
		if ($limited && ($size === false || $size > self::MAX_JSON_BYTES)) {
			throw new \RuntimeException('The jumpstart file is too large to read.');
		}

		$content = file_get_contents($path);
		if ($content === false) {
			throw new \RuntimeException("Failed to read jumpstart file: {$path}");
		}

		return self::decode($content);
	}

	/** @return array<string,mixed> */
	private static function decode(string $json): array
	{
		$definition = json_decode($json, true);
		if (json_last_error() !== JSON_ERROR_NONE) {
			throw new \RuntimeException('Invalid JSON in jumpstart file: ' . json_last_error_msg());
		}
		if (!is_array($definition) || ($definition !== [] && array_is_list($definition))) {
			throw new \RuntimeException('Invalid JSON in jumpstart file: the definition must be an object.');
		}

		/** @var array<string,mixed> $definition */
		return $definition;
	}
}
