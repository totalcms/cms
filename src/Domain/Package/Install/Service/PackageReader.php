<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Install\Service;

use TotalCMS\Domain\Extension\Service\Install\ExtensionArchive;
use TotalCMS\Domain\Extension\Service\Install\ExtensionInstaller;
use TotalCMS\Domain\Extension\Service\Install\InstallException;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Service\Import\JumpStartFile;
use TotalCMS\Domain\JumpStart\Service\Import\ZipFileSource;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageContents;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Data\PackageManifest;
use TotalCMS\Domain\Package\Install\Repository\InstalledPackages;
use TotalCMS\Domain\Package\Theme\Data\ThemePlan;
use TotalCMS\Domain\Package\Theme\Service\ThemeArchive;
use TotalCMS\Infrastructure\Filesystem\UnsafeZipException;
use TotalCMS\Infrastructure\Filesystem\UntrustedZip;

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
 * to a size limit, and the definition by the JumpStart domain's own reader.
 * Nothing is unpacked: the images and files a package carries under `files/`
 * are handed on as a source the importer reads one entry at a time.
 */
readonly class PackageReader
{
	/** The largest manifest.json that is read. */
	public const int MAX_JSON_BYTES = JumpStartFile::MAX_JSON_BYTES;

	public function __construct(
		private ExtensionInstaller $extensions,
		private ThemeArchive $themes,
		private InstalledPackages $installed,
	) {
	}

	/**
	 * @param ImportTrust $trust a JumpStart is held to the sizes a file somebody uploaded or linked
	 *                           to may have ({@see JumpStartFile::read()}) unless its import is
	 *                           trusted with a whole site (`tcms jumpstart:import`)
	 *
	 * @throws PackageException
	 */
	public function read(string $path, ImportTrust $trust = ImportTrust::None): PackageContents
	{
		if (!is_file($path)) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, "File not found: {$path}");
		}

		if (!UntrustedZip::isZip($path)) {
			return $this->readDefinitionFile($path, $trust);
		}

		try {
			$zip = UntrustedZip::open($path);
		} catch (UnsafeZipException $e) {
			throw self::refusal($e);
		}

		try {
			$names = $zip->names($trust->capsSize() ? ExtensionArchive::MAX_ENTRIES : PHP_INT_MAX);

			if (UntrustedZip::folderOf($names, ExtensionArchive::MANIFEST) !== null) {
				return $this->readExtension($path);
			}

			$themePrefix = UntrustedZip::folderOf($names, PackageManifest::FILE) ?? UntrustedZip::folderOf($names, JumpStartFile::DEFINITION);
			if ($themePrefix !== null && ThemeArchive::holdsTemplates($names, $themePrefix)) {
				return $this->readTheme($zip, $path, $names, $themePrefix);
			}

			$prefix = UntrustedZip::folderOf($names, JumpStartFile::DEFINITION);
			if ($prefix === null) {
				throw PackageException::of(PackageException::INVALID_PACKAGE, 'This is not a Total CMS package: the zip has no extension.json and no jumpstart.json at its root or inside a single folder.');
			}

			$definition = $this->definition($zip, $prefix, $trust);
			$manifest   = in_array($prefix . PackageManifest::FILE, $names, true) ? $this->manifest($zip, $prefix) : [];

			return new PackageContents(
				PackageManifest::fromArray(PackageKind::JumpStart, $manifest, $definition),
				$definition,
				files: new ZipFileSource($path, $prefix),
			);
		} catch (UnsafeZipException $e) {
			throw self::refusal($e);
		} finally {
			$zip->close();
		}
	}

	/**
	 * @param list<string> $names
	 *
	 * @throws PackageException
	 */
	private function readTheme(UntrustedZip $zip, string $path, array $names, string $prefix): PackageContents
	{
		if (!in_array($prefix . PackageManifest::FILE, $names, true)) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'This theme has no manifest.json. A theme needs one, with an id like vendor/name.');
		}

		$definition = in_array($prefix . JumpStartFile::DEFINITION, $names, true) ? $this->definition($zip, $prefix) : null;
		$manifest   = PackageManifest::fromArray(PackageKind::Theme, $this->manifest($zip, $prefix));
		if ($manifest->id === '') {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'This theme\'s manifest.json has no id. A theme needs one like vendor/name: it is the name this site records the theme under.');
		}

		$counted  = $this->themes->inspect($path, $prefix);
		$record   = $this->installed->get($manifest->id);
		$existing = $record === null ? null : (is_scalar($record['version'] ?? null) ? (string)$record['version'] : '');

		return new PackageContents(
			$manifest,
			$definition,
			files: new ZipFileSource($path, $prefix),
			theme: new ThemePlan($prefix, $counted->templates, $counted->assets, $counted->assetBytes, $counted->leftOut, $existing !== null, $existing, $counted->templateFiles, $counted->assetFiles),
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
	private function readDefinitionFile(string $path, ImportTrust $trust): PackageContents
	{
		try {
			$definition = JumpStartFile::read($path, $trust)['definition'];
		} catch (\RuntimeException) {
			$definition = [];
		}
		if ($definition === []) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'This is not a Total CMS package: it is neither a zip nor a JumpStart file.');
		}

		return new PackageContents(PackageManifest::fromArray(PackageKind::JumpStart, [], $definition), $definition);
	}

	/**
	 * The zip's `jumpstart.json`, read as every JumpStart is.
	 *
	 * @throws PackageException
	 * @throws UnsafeZipException
	 *
	 * @return array<string,mixed>
	 */
	private function definition(UntrustedZip $zip, string $prefix, ImportTrust $trust = ImportTrust::None): array
	{
		try {
			return JumpStartFile::definitionIn($zip, $prefix, $trust);
		} catch (UnsafeZipException $e) {
			// A RuntimeException too, but its words are the reader's: too large, unsafe.
			throw $e;
		} catch (\RuntimeException) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, JumpStartFile::DEFINITION . ' is not valid JSON.');
		}
	}

	/**
	 * The zip's `manifest.json`.
	 *
	 * @throws PackageException
	 * @throws UnsafeZipException
	 *
	 * @return array<string,mixed>
	 */
	private function manifest(UntrustedZip $zip, string $prefix): array
	{
		$data = json_decode($zip->read($prefix . PackageManifest::FILE, self::MAX_JSON_BYTES), true);
		if (!is_array($data) || ($data !== [] && array_is_list($data))) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, PackageManifest::FILE . ' is not valid JSON.');
		}

		/** @var array<string,mixed> $data */
		return $data;
	}

	/** The shared reader's refusal, as a package reports one. */
	private static function refusal(UnsafeZipException $e): PackageException
	{
		return PackageException::of(PackageException::INVALID_PACKAGE, 'This package cannot be read. ' . $e->getMessage(), $e);
	}
}
