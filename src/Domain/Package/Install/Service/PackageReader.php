<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Install\Service;

use TotalCMS\Domain\Extension\Service\Install\ExtensionArchive;
use TotalCMS\Domain\Extension\Service\Install\ExtensionInstaller;
use TotalCMS\Domain\Extension\Service\Install\InstallException;
use TotalCMS\Domain\JumpStart\Service\Import\ZipFileSource;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageContents;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Data\PackageManifest;
use TotalCMS\Domain\Package\Theme\Data\ThemePlan;
use TotalCMS\Domain\Package\Theme\Repository\ThemeLibrary;
use TotalCMS\Domain\Package\Theme\Service\ThemeArchive;

/**
 * Work out what a package file is and read it, without writing anything.
 *
 * The kind comes from what is in the file, never from its name or from the
 * link that led to it:
 *
 *  - a zip with an `extension.json` is an extension, and the extension
 *    installer's own checks read it;
 *  - a zip with Twig templates in `layouts/` or `pages/` beside its
 *    `manifest.json` is a theme, and ThemeArchive counts what it holds;
 *  - a zip with a `jumpstart.json`, at its root or inside one folder, is a
 *    JumpStart, with an optional `manifest.json` beside it;
 *  - a JSON file is a JumpStart definition on its own, the file
 *    `tcms jumpstart:export` writes.
 *
 * Only the two JSON entries of a JumpStart zip are read here, by name and up
 * to a size limit. Nothing is unpacked: the images and files a package
 * carries under `files/` are handed on as a source the importer reads one
 * entry at a time.
 */
readonly class PackageReader
{
	public const string JUMPSTART = 'jumpstart.json';

	/** The largest jumpstart.json or manifest.json that is read. */
	public const int MAX_JSON_BYTES = 32 * 1024 * 1024;

	public function __construct(
		private ExtensionInstaller $extensions,
		private ThemeArchive $themes,
		private ThemeLibrary $library,
	) {
	}

	/**
	 * @throws PackageException
	 */
	public function read(string $path): PackageContents
	{
		if (!is_file($path)) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, "File not found: {$path}");
		}

		$zip = new \ZipArchive();
		if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
			return $this->readDefinitionFile($path);
		}

		try {
			$names = [];
			for ($i = 0; $i < $zip->numFiles && $i < ExtensionArchive::MAX_ENTRIES; $i++) {
				$name = (string)$zip->getNameIndex($i);
				if (!ExtensionArchive::isIgnored($name)) {
					$names[] = $name;
				}
			}

			if ($this->prefixOf($names, ExtensionArchive::MANIFEST) !== null) {
				return $this->readExtension($path);
			}

			$themePrefix = $this->prefixOf($names, PackageManifest::FILE) ?? $this->prefixOf($names, self::JUMPSTART);
			if ($themePrefix !== null && ThemeArchive::holdsTemplates($names, $themePrefix)) {
				return $this->readTheme($zip, $path, $names, $themePrefix);
			}

			$prefix = $this->prefixOf($names, self::JUMPSTART);
			if ($prefix === null) {
				throw PackageException::of(PackageException::INVALID_PACKAGE, 'This is not a Total CMS package: the zip has no extension.json and no jumpstart.json at its root or inside a single folder.');
			}

			$definition = $this->decode($this->entry($zip, $prefix . self::JUMPSTART), self::JUMPSTART);
			$manifest   = in_array($prefix . PackageManifest::FILE, $names, true)
				? $this->decode($this->entry($zip, $prefix . PackageManifest::FILE), PackageManifest::FILE)
				: [];

			return new PackageContents(
				PackageManifest::fromArray(PackageKind::JumpStart, $manifest, $definition),
				$definition,
				files: new ZipFileSource($path, $prefix),
			);
		} finally {
			$zip->close();
		}
	}

	/**
	 * @param list<string> $names
	 *
	 * @throws PackageException
	 */
	private function readTheme(\ZipArchive $zip, string $path, array $names, string $prefix): PackageContents
	{
		if (!in_array($prefix . PackageManifest::FILE, $names, true)) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'This theme has no manifest.json. A theme needs one, with an id like vendor/name.');
		}

		$definition = in_array($prefix . self::JUMPSTART, $names, true)
			? $this->decode($this->entry($zip, $prefix . self::JUMPSTART), self::JUMPSTART)
			: null;
		$manifest = PackageManifest::fromArray(PackageKind::Theme, $this->decode($this->entry($zip, $prefix . PackageManifest::FILE), PackageManifest::FILE));
		if ($manifest->id === '') {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'This theme\'s manifest.json has no id. A theme needs one like vendor/name: it is the name you build a site from.');
		}

		$counted  = $this->themes->inspect($path, $prefix);
		$existing = $this->library->version($manifest->id);

		return new PackageContents(
			$manifest,
			$definition,
			files: new ZipFileSource($path, $prefix),
			theme: new ThemePlan($prefix, $counted->templates, $counted->assets, $counted->assetBytes, $counted->leftOut, $existing !== null, $existing),
		);
	}

	private function readExtension(string $path): PackageContents
	{
		try {
			$plan = $this->extensions->plan($path);
		} catch (InstallException $e) {
			throw PackageException::of($e->codeName, $e->getMessage(), $e);
		}

		$manifest = new PackageManifest(
			PackageKind::Extension,
			$plan->manifest->name,
			$plan->manifest->version,
			$plan->manifest->description,
			$plan->manifest->id,
		);

		return new PackageContents($manifest, null, $plan);
	}

	/** A file that is not a zip: a JumpStart definition, or nothing this can install. */
	private function readDefinitionFile(string $path): PackageContents
	{
		$size = filesize($path);
		if ($size === false || $size > self::MAX_JSON_BYTES) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'This is not a Total CMS package: it is neither a zip nor a JumpStart file.');
		}

		$content = file_get_contents($path);
		$data    = json_decode($content === false ? '' : $content, true);
		if (!is_array($data) || array_is_list($data)) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'This is not a Total CMS package: it is neither a zip nor a JumpStart file.');
		}

		/** @var array<string,mixed> $data */
		return new PackageContents(PackageManifest::fromArray(PackageKind::JumpStart, [], $data), $data);
	}

	/**
	 * Where `$file` sits: `''` at the root, `folder/` inside one top-level
	 * folder, null when it is in neither place.
	 *
	 * @param list<string> $names
	 */
	private function prefixOf(array $names, string $file): ?string
	{
		if (in_array($file, $names, true)) {
			return '';
		}

		foreach ($names as $name) {
			if (preg_match('#^([^/]+)/' . preg_quote($file, '#') . '$#', $name, $m) === 1) {
				return $m[1] . '/';
			}
		}

		return null;
	}

	private function entry(\ZipArchive $zip, string $name): string
	{
		$stat = $zip->statName($name);
		if ($stat === false || (int)$stat['size'] > self::MAX_JSON_BYTES) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, "The package's {$name} is missing or too large to read.");
		}

		$content = $zip->getFromName($name, self::MAX_JSON_BYTES);
		if ($content === false) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, "The package is damaged: {$name} could not be read.");
		}

		return $content;
	}

	/** @return array<string,mixed> */
	private function decode(string $json, string $file): array
	{
		$data = json_decode($json, true);
		if (!is_array($data) || ($data !== [] && array_is_list($data))) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, basename($file) . ' is not valid JSON.');
		}

		/** @var array<string,mixed> $data */
		return $data;
	}
}
