<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Theme\Repository;

use TotalCMS\Support\Config;

/**
 * The themes installed on this site: `tcms-data/themes/{vendor}/{name}`,
 * each a folder laid out like a bundled starter.
 *
 * A theme here is only stored. It changes nothing on the site until
 * `tcms builder:init vendor/name` builds a site from it.
 */
readonly class ThemeLibrary
{
	public function __construct(private Config $config)
	{
	}

	public function directory(): string
	{
		return rtrim($this->config->datadir, '/') . '/themes';
	}

	public function path(string $id): string
	{
		return $this->directory() . '/' . $id;
	}

	/**
	 * @return array<string,string> theme id => its folder, sorted by id. A
	 *                              name starting with a dot is skipped: the
	 *                              installer stages and backs up under those.
	 */
	public function all(): array
	{
		$themes = [];
		foreach ($this->folders($this->directory()) as $vendor) {
			foreach ($this->folders($this->directory() . '/' . $vendor) as $name) {
				$dir = $this->directory() . '/' . $vendor . '/' . $name;
				if (is_file($dir . '/manifest.json')) {
					$themes[$vendor . '/' . $name] = $dir;
				}
			}
		}
		ksort($themes);

		return $themes;
	}

	/** The version the stored theme states; null when the site does not have the theme. */
	public function version(string $id): ?string
	{
		$manifest = $this->path($id) . '/manifest.json';
		if (!is_file($manifest)) {
			return null;
		}

		$data    = json_decode((string)file_get_contents($manifest), true);
		$version = is_array($data) ? ($data['version'] ?? '') : '';

		return is_scalar($version) ? (string)$version : '';
	}

	/** @return list<string> */
	private function folders(string $dir): array
	{
		$entries = is_dir($dir) ? scandir($dir) : false;
		if ($entries === false) {
			return [];
		}

		return array_values(array_filter(
			$entries,
			static fn (string $entry): bool => !str_starts_with($entry, '.') && is_dir($dir . '/' . $entry),
		));
	}
}
