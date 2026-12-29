<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension\Service\Install;

use TotalCMS\Domain\Extension\Data\ExtensionManifest;
use TotalCMS\Domain\Extension\Service\ManifestValidator;
use TotalCMS\Infrastructure\Filesystem\FileUtils;
use TotalCMS\Infrastructure\Filesystem\UnsafeZipException;
use TotalCMS\Infrastructure\Filesystem\UntrustedZip;

/**
 * Reads an operator-supplied extension zip.
 *
 * Nothing here trusts the archive, and the checks are UntrustedZip's: every
 * entry name is checked before any byte is written, and each file is
 * streamed into a path built here. The manifest must sit at the zip root or
 * inside exactly one top-level folder (the shape `tcms extension:package`
 * writes and the shape Finder produces when a folder is compressed).
 */
final readonly class ExtensionArchive
{
	public const string MANIFEST = 'extension.json';

	/** Sanity caps — a real extension is nowhere near either. */
	public const int MAX_ENTRIES            = 20_000;
	public const MAX_UNCOMPRESSED_BYTES     = 200 * 1024 * 1024;

	/** The largest extension.json or composer.json that is read into memory. */
	private const int MAX_JSON_BYTES = 8 * 1024 * 1024;

	public function __construct(
		private ManifestValidator $validator,
	) {
	}

	/**
	 * Validate the archive and read its manifest without extracting anything.
	 *
	 * @throws InstallException
	 */
	public function inspect(string $zipPath): InstallPlan
	{
		$zip = $this->open($zipPath);

		try {
			$entries = $zip->entries(self::MAX_ENTRIES);
			$bytes   = array_sum(array_column($entries, 'size'));
			if ($bytes > self::MAX_UNCOMPRESSED_BYTES) {
				throw InstallException::invalidArchive('The archive unpacks to more than 200 MB; refusing to install it.');
			}

			$names    = array_column($entries, 'name');
			$prefix   = $this->locateManifestPrefix($names);
			$manifest = $this->parseManifest($zip->read($prefix . self::MANIFEST, self::MAX_JSON_BYTES));

			$fileCount = count(array_filter($names, static fn (string $n): bool => !str_ends_with($n, '/')));
			$warnings  = $this->composerWarnings($zip, $prefix, $names);

			return new InstallPlan($manifest, $prefix, $fileCount, $bytes, $warnings);
		} catch (UnsafeZipException $e) {
			throw self::refusal($e);
		} finally {
			$zip->close();
		}
	}

	/**
	 * Stream every non-ignored entry into $destination with $plan->prefix
	 * stripped. $destination must not exist yet; it is created 0755.
	 *
	 * @throws InstallException
	 */
	public function extractTo(string $zipPath, InstallPlan $plan, string $destination): void
	{
		if (!FileUtils::ensureDirectory($destination)) {
			throw InstallException::writeFailed("Could not create {$destination}.");
		}

		$zip = $this->open($zipPath);

		try {
			// inspect() already checked every name; entries() checks them again
			// so this method is safe to call on its own.
			foreach ($zip->names(self::MAX_ENTRIES) as $name) {
				$relative = $this->relativeName($name, $plan);
				if ($relative === '') {
					continue; // the wrapper directory entry itself
				}

				$target = $destination . '/' . $relative;
				if (str_ends_with($name, '/')) {
					if (!FileUtils::ensureDirectory($target)) {
						throw InstallException::writeFailed("Could not create {$target}.");
					}

					continue;
				}

				$zip->extract($name, $target);
			}
		} catch (UnsafeZipException $e) {
			throw self::refusal($e);
		} finally {
			$zip->close();
		}
	}

	/**
	 * @throws InstallException
	 */
	private function open(string $zipPath): UntrustedZip
	{
		try {
			return UntrustedZip::open($zipPath);
		} catch (UnsafeZipException $e) {
			throw self::refusal($e);
		}
	}

	/** The shared reader's refusal, as the installer reports one. */
	private static function refusal(UnsafeZipException $e): InstallException
	{
		return $e->writeFailed ? InstallException::writeFailed($e->getMessage()) : InstallException::invalidArchive($e->getMessage());
	}

	/**
	 * Entry name with the plan's wrapper folder stripped.
	 *
	 * @throws InstallException
	 */
	private function relativeName(string $name, InstallPlan $plan): string
	{
		if ($plan->prefix === '') {
			return $name;
		}
		if (!str_starts_with($name, $plan->prefix)) {
			throw InstallException::invalidArchive("The archive entry {$name} is outside the expected folder {$plan->prefix}.");
		}

		return substr($name, strlen($plan->prefix));
	}

	/**
	 * Find extension.json at the root or inside exactly one top-level folder,
	 * and in the folder case check that every other entry lives under it.
	 *
	 * @param list<string> $names non-ignored entry names
	 *
	 * @return string the folder prefix ending in `/`, or `''`
	 */
	private function locateManifestPrefix(array $names): string
	{
		$candidates = UntrustedZip::foldersOf($names, self::MANIFEST);

		if ($candidates === []) {
			throw InstallException::invalidArchive('The archive does not contain an extension.json at its root or inside a single top-level folder.');
		}

		if (count($candidates) > 1) {
			throw InstallException::invalidArchive('The archive contains more than one extension.json; upload one extension at a time.');
		}

		$prefix = $candidates[0];
		if ($prefix === '') {
			return '';
		}

		foreach ($names as $name) {
			if (!str_starts_with($name, $prefix)) {
				throw InstallException::invalidArchive("The archive must contain a single folder ({$prefix}) with the extension inside it; found {$name} beside it.");
			}
		}

		return $prefix;
	}

	private function parseManifest(string $json): ExtensionManifest
	{
		$data = json_decode($json, true);
		if (!is_array($data)) {
			throw InstallException::invalidManifest('extension.json is not valid JSON.');
		}

		// fromArray() casts with (string); an array there is a warning, not an
		// exception, and would yield the id "Array". Refuse it up front.
		foreach (['id', 'name', 'description', 'version', 'entrypoint', 'settings_schema', 'min_edition', 'entitlement', 'license', 'icon', 'reviewNote'] as $key) {
			if (isset($data[$key]) && !is_scalar($data[$key])) {
				throw InstallException::invalidManifest("extension.json has a malformed field: {$key} must be a string.");
			}
		}

		try {
			$manifest = ExtensionManifest::fromArray($data);
		} catch (\Throwable $e) {
			throw InstallException::invalidManifest('extension.json has a malformed field: ' . $e->getMessage());
		}

		$error = $this->validator->validate($manifest);
		if ($error !== null) {
			throw InstallException::invalidManifest($error);
		}

		$reasons = $this->validator->getIncompatibilityReasons($manifest);
		if ($reasons !== []) {
			throw InstallException::incompatible(implode('; ', $reasons));
		}

		return $manifest;
	}

	/**
	 * An extension with Composer dependencies loads them through its own
	 * `vendor/autoload.php` (see ExtensionEntrypointLoader). A zip that
	 * carries a composer.json with real requires but no vendor/ will not work,
	 * and the developer is the one who can fix that — so we say so, loudly,
	 * rather than refuse.
	 *
	 * @param list<string> $names
	 *
	 * @return list<string>
	 */
	private function composerWarnings(UntrustedZip $zip, string $prefix, array $names): array
	{
		if (!in_array($prefix . 'composer.json', $names, true)) {
			return [];
		}

		$data = json_decode($zip->read($prefix . 'composer.json', self::MAX_JSON_BYTES), true);
		if (!is_array($data) || !is_array($data['require'] ?? null)) {
			return [];
		}

		$packages = array_filter(
			array_keys($data['require']),
			static fn (mixed $k): bool => is_string($k) && $k !== 'php' && !str_starts_with($k, 'ext-'),
		);
		if ($packages === []) {
			return [];
		}

		if (in_array($prefix . 'vendor/autoload.php', $names, true)) {
			return [];
		}

		return [sprintf(
			'composer.json requires %s but the archive has no vendor/autoload.php — the extension will not load until its dependencies are included. Run `composer install --no-dev` in the extension and package it again.',
			implode(', ', $packages),
		)];
	}
}
