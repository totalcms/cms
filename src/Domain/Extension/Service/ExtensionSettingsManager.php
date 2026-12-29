<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension\Service;

use TotalCMS\Domain\Storage\StorageFilesystemAdapter;

/**
 * Manages per-extension settings stored in tcms-data/.system/extension-settings/.
 */
final class ExtensionSettingsManager
{
	private const string SETTINGS_DIR = '.system/extension-settings';

	/** @var array<string,array<string,mixed>> */
	private array $cache = [];

	/** @var array<string,array<string,mixed>> schema defaults by schema file, once read */
	private array $defaults = [];

	/**
	 * @param string $datadir Absolute datadir path, used to enforce 0600 on
	 *                        written settings files. Always supplied in
	 *                        production via the DI container; optional only so
	 *                        test scaffolding can construct the manager with a
	 *                        bare storage adapter.
	 */
	public function __construct(
		private readonly StorageFilesystemAdapter $storage,
		private readonly string $datadir = '',
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function getSettings(string $extensionId): array
	{
		if (isset($this->cache[$extensionId])) {
			return $this->cache[$extensionId];
		}

		$path     = $this->settingsPath($extensionId);
		$settings = [];

		if ($this->storage->fileExists($path)) {
			$json = $this->storage->read($path);
			$data = json_decode($json, true);
			if (is_array($data)) {
				$settings = $data;
			}
		}

		$this->cache[$extensionId] = $settings;

		return $settings;
	}

	public function getSetting(string $extensionId, string $key, mixed $default = null): mixed
	{
		$settings = $this->getSettings($extensionId);

		return $settings[$key] ?? $default;
	}

	/**
	 * The `default` of each property in a settings schema file: what a setting
	 * reads as until the admin saves the form, and what the form shows for it.
	 * A file that is missing or cannot be read has none.
	 *
	 * @return array<string,mixed>
	 */
	public function schemaDefaults(string $schemaFile): array
	{
		if (isset($this->defaults[$schemaFile])) {
			return $this->defaults[$schemaFile];
		}

		$schema     = is_file($schemaFile) ? json_decode((string)file_get_contents($schemaFile), true) : null;
		$properties = is_array($schema) && is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
		$defaults   = [];

		foreach ($properties as $name => $property) {
			if (is_array($property) && array_key_exists('default', $property)) {
				$defaults[(string)$name] = $property['default'];
			}
		}

		return $this->defaults[$schemaFile] = $defaults;
	}

	/**
	 * @param array<string,mixed> $settings
	 */
	public function saveSettings(string $extensionId, array $settings): void
	{
		$this->cache[$extensionId] = $settings;
		$path                      = $this->settingsPath($extensionId);
		$json                      = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

		if ($json !== false) {
			$this->storage->write($path, $json);

			// Settings can hold admin-entered secrets (API keys, tokens). The
			// shared storage adapter writes at the umask default (0644 —
			// group/world-readable on Linux), so enforce secret-grade 0600,
			// matching ExtensionStorage and the OAuth key convention.
			if ($this->datadir !== '') {
				chmod($this->datadir . '/' . $path, 0600);
			}
		}
	}

	public function deleteSettings(string $extensionId): void
	{
		unset($this->cache[$extensionId]);
		$path = $this->settingsPath($extensionId);

		if ($this->storage->fileExists($path)) {
			$this->storage->delete($path);
		}
	}

	private function settingsPath(string $extensionId): string
	{
		// vendor/extension-name → vendor/extension-name.json
		$safeName = str_replace('/', '/', $extensionId);

		return self::SETTINGS_DIR . '/' . $safeName . '.json';
	}
}
