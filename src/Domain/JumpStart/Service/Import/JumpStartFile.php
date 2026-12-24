<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service\Import;

/**
 * Read a JumpStart from disk, in either of the two forms it comes in:
 *
 *  - a JSON file, the definition on its own;
 *  - a zip, with `jumpstart.json` at its root or inside one folder, and the
 *    images and files of its objects under `files/` beside it.
 *
 * Nothing is unpacked. The zip's files are handed on as a source the
 * importer reads one entry at a time.
 */
final class JumpStartFile
{
	public const string DEFINITION = 'jumpstart.json';

	/**
	 * @throws \RuntimeException naming what is wrong with the file
	 *
	 * @return array{definition: array<string,mixed>, files: ?FileSource}
	 */
	public static function read(string $path): array
	{
		if (!is_file($path)) {
			throw new \RuntimeException("Jumpstart file not found: {$path}");
		}

		if (!self::isZip($path)) {
			$content = file_get_contents($path);
			if ($content === false) {
				throw new \RuntimeException("Failed to read jumpstart file: {$path}");
			}

			return ['definition' => self::decode($content), 'files' => null];
		}

		$zip = new \ZipArchive();
		if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
			throw new \RuntimeException('The zip is damaged and could not be opened.');
		}

		try {
			$prefix = self::prefix($zip);
			if ($prefix === null) {
				throw new \RuntimeException('This zip is not a JumpStart: it has no jumpstart.json at its root or inside a single folder.');
			}

			$content = $zip->getFromName($prefix . self::DEFINITION);
			if ($content === false) {
				throw new \RuntimeException('The zip is damaged: its jumpstart.json could not be read.');
			}
		} finally {
			$zip->close();
		}

		return ['definition' => self::decode($content), 'files' => new ZipFileSource($path, $prefix)];
	}

	/** Whether the first bytes of the file are a zip's. */
	public static function isZip(string $path): bool
	{
		$handle = is_file($path) ? fopen($path, 'rb') : false;
		if ($handle === false) {
			return false;
		}
		$magic = fread($handle, 4);
		fclose($handle);

		return $magic === "PK\x03\x04";
	}

	/**
	 * Where `jumpstart.json` sits: `''` at the root, `folder/` inside one
	 * top-level folder (a package zipped as a folder), null when it is in
	 * neither place.
	 */
	private static function prefix(\ZipArchive $zip): ?string
	{
		if ($zip->locateName(self::DEFINITION) !== false) {
			return '';
		}

		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = (string)$zip->getNameIndex($i);
			if (preg_match('#^([^/]+)/' . preg_quote(self::DEFINITION, '#') . '$#', $name, $m) === 1 && $m[1] !== '__MACOSX') {
				return $m[1] . '/';
			}
		}

		return null;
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
