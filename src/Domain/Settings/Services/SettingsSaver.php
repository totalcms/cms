<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Settings\Services;

use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Mcp\Session\Service\McpSessionInvalidator;
use TotalCMS\Domain\Settings\Repository\SettingsRepository;
use TotalCMS\Support\Config;

/**
 * Saves settings to settings.json in tcms-data/.system/.
 */
readonly class SettingsSaver
{
	public function __construct(
		private SettingsValidator $settingsValidator,
		private CacheManager $cacheManager,
		private SettingsRepository $settingsRepository,
		// Nullable so non-MCP-aware tests (most of them) don't need to wire
		// the dep. Container always populates it in production.
		private ?McpSessionInvalidator $mcpSessionInvalidator = null,
	) {
	}

	/**
	 * Save settings for a specific section.
	 *
	 * @param array<string,mixed> $sectionData
	 */
	public function saveSection(string $section, array $sectionData): void
	{
		// Validate and process the section data
		$sectionData = $this->settingsValidator->processSection($section, $sectionData);

		// Which file owns this section decides which file we load, mutate and
		// write back. Loading effective (merged) settings here would copy every
		// shared value into whichever file we write — see the repository's
		// class docblock.
		$toOverlay = $this->settingsRepository->ownsSection($section);
		$settings  = $toOverlay
			? $this->settingsRepository->loadOverlay()
			: $this->settingsRepository->loadBase();

		// General settings are saved at the top level, not under 'general' key
		if ($section === 'general') {
			$settings = self::deepMergeArrays($settings, $sectionData);
		} elseif ($section === 'presets') {
			// Presets use deck field - each submitted top-level key (e.g. presetsettings)
			// is the full intended state of that deck, so we replace those keys outright
			// (deep-merge can't represent deletions). Other keys under 'presets' that
			// weren't submitted are preserved.
			if (!isset($settings[$section]) || !is_array($settings[$section])) {
				$settings[$section] = [];
			}
			foreach ($sectionData as $key => $value) {
				$settings[$section][$key] = $value;
			}
		} elseif (isset($settings[$section]) && is_array($settings[$section])) {
			// Deep merge the section data
			$settings[$section] = self::deepMergeArrays($settings[$section], $sectionData);
		} else {
			$settings[$section] = $sectionData;
		}

		$this->writeSettings($settings, $toOverlay);
		$this->cacheManager->clearAllCaches();

		// Tool-surface-changing settings (mcp.publicAccess, mcp.toolPrefix,
		// mcp.enabled) force MCP client sessions to re-initialize so they
		// pick up the new surface — otherwise cached `tools/list` responses
		// drift and clients hit "tool not found" on subsequent calls.
		if ($section === 'mcp' && $this->mcpSessionInvalidator instanceof McpSessionInvalidator) {
			$this->mcpSessionInvalidator->invalidateAll();
		}
	}

	/**
	 * Save the entire settings array to the shared file.
	 *
	 * @param array<string,mixed> $settings
	 */
	public function saveSettings(array $settings): void
	{
		$this->writeSettings($settings, false);
		$this->cacheManager->clearAllCaches();
	}

	/**
	 * Delete a specific section from settings. Removes it from whichever file
	 * owns it, by the same rule saveSection() routes by.
	 */
	public function deleteSection(string $section): void
	{
		$fromOverlay = $this->settingsRepository->ownsSection($section);
		$settings    = $fromOverlay
			? $this->settingsRepository->loadOverlay()
			: $this->settingsRepository->loadBase();

		foreach ($this->settingsRepository->sectionKeys($section) as $key) {
			unset($settings[$key]);
		}

		$this->writeSettings($settings, $fromOverlay);
		$this->cacheManager->clearAllCaches();
	}

	/**
	 * Write settings to one of the two files in tcms-data/.system/.
	 *
	 * @param array<string,mixed> $settings
	 */
	private function writeSettings(array $settings, bool $toOverlay = false): void
	{
		if ($toOverlay) {
			$this->settingsRepository->saveOverlay($settings);
		} else {
			$this->settingsRepository->saveBase($settings);
		}

		// Config::init() is memoized and settings.php reads both files, so the
		// memo is stale the moment we write. Drop it here — the single funnel for
		// every settings write — to keep read-after-write within a request.
		Config::reset();
	}

	/**
	 * Deep merge two arrays recursively.
	 *
	 * Associative arrays (config maps) are merged key-by-key so a saved section
	 * can override individual nested settings without replacing the whole map.
	 * **List arrays** (sequential, e.g. `allowedOrigins`) are REPLACED wholesale,
	 * not merged — otherwise removed items would be re-merged from the prior
	 * value by index, making it impossible to clear or shrink a list setting
	 * (clearing it left the old items; saving one item kept the rest).
	 *
	 * @param array<string,mixed> $array1
	 * @param array<string,mixed> $array2
	 *
	 * @return array<string,mixed>
	 */
	public static function deepMergeArrays(array $array1, array $array2): array
	{
		$merged = $array1;

		foreach ($array2 as $key => $value) {
			// Recurse only when BOTH sides are associative maps. If either side
			// is a list (or the new value isn't an array), replace outright.
			if (
				is_array($value) && isset($merged[$key]) && is_array($merged[$key])
				&& !array_is_list($value) && !array_is_list($merged[$key])
			) {
				$merged[$key] = self::deepMergeArrays($merged[$key], $value);
			} else {
				$merged[$key] = $value;
			}
		}

		return $merged;
	}
}
