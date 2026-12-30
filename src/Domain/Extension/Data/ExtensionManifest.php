<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension\Data;

/**
 * Typed representation of an extension's extension.json manifest.
 */
final readonly class ExtensionManifest
{
	/**
	 * @param string                                  $id             e.g. "vendor/extension-name"
	 * @param string                                  $name           Human-readable name
	 * @param string                                  $description    Short description
	 * @param string                                  $reviewNote     Developer-authored note shown on the pre-enable review screen,
	 *                                                                explaining what the extension does and why it needs its capabilities
	 * @param string                                  $version        Semver version
	 * @param array<string,string>                    $requires       version constraints: totalcms, php, etc
	 * @param string                                  $entrypoint     Relative path to the ExtensionInterface class
	 * @param string|null                             $settingsSchema  Relative path to settings JSON schema
	 * @param string                                  $minEdition      Minimum edition required (lite, standard, pro)
	 * @param array<string,string>                    $author         Author info (name, url)
	 * @param string                                  $license        License identifier
	 * @param list<array{label: string, url: string}> $links          Card-level links (admin pages, docs, etc.)
	 * @param string                                  $icon           Relative path to icon image file
	 * @param bool                                    $bundled        True when shipped with the T3 package (in resources/extensions/)
	 *                                                                rather than installed by the user. Bundled extensions can be
	 *                                                                disabled but not removed. Set by ExtensionDiscovery — not declared
	 *                                                                in the manifest JSON.
	 * @param bool                                    $project        True when loaded from the project-level `extensions/` directory
	 *                                                                (next to tcms-data) rather than `tcms-data/extensions/`. Project
	 *                                                                extensions are site-owned source code — typically committed to the
	 *                                                                site's git repo — so they can be disabled but not removed through
	 *                                                                the CLI/admin. Set by ExtensionDiscovery — not declared in the
	 *                                                                manifest JSON.
	 * @param bool                                    $hidden         When true, the extension is excluded from the admin Extensions
	 *                                                                page and `extension:list` CLI output. It still loads, registers,
	 *                                                                and boots normally — it's just invisible to operators. Useful for
	 *                                                                bundled page-middleware that's enabled/disabled per page, not
	 *                                                                globally via the Extension Manager.
	 * @param string                                  $composerPackage The Composer package name (`acme/thing`) when the extension
	 *                                                                was installed by Composer as a package of type
	 *                                                                `totalcms-extension` into `vendor/`. Empty otherwise. Such an
	 *                                                                extension is code Composer owns: it can be disabled but not
	 *                                                                removed here — `composer remove` does that. Set by
	 *                                                                ExtensionDiscovery — not declared in the manifest JSON.
	 * @param string                                  $entitlement    Declared in the manifest JSON as `entitlement`: the paid
	 *                                                                product (`vendor/name` in the store) a site must own to use
	 *                                                                the extension, on top of `min_edition`. Empty for an
	 *                                                                extension that is not sold. See ExtensionLicense.
	 * @param array<string,list<string>>              $autoload       Declared in the manifest JSON as `autoload.psr-4`, the
	 *                                                                block a composer.json carries: namespace prefix => folder
	 *                                                                inside the extension, or a list of folders searched in
	 *                                                                order. See ExtensionAutoloader.
	 * @param bool                                    $defaultEnabled Declared in the manifest JSON as `default_enabled`.
	 *                                                                Only honoured for bundled extensions with no saved
	 *                                                                state — see ExtensionStateRepository::isEnabled().
	 *                                                                A third-party extension declaring this has no
	 *                                                                effect: bundled status is derived from discovery
	 *                                                                path, never from manifest JSON, so it cannot be
	 *                                                                self-declared.
	 */
	public function __construct(
		public string $id,
		public string $name,
		public string $description,
		public string $version,
		public array $requires,
		public string $entrypoint,
		public ?string $settingsSchema,
		public string $minEdition,
		public array $author,
		public string $license,
		public array $links = [],
		public string $icon = '',
		public bool $bundled = false,
		public bool $hidden = false,
		public string $reviewNote = '',
		public bool $project = false,
		public bool $defaultEnabled = false,
		public string $composerPackage = '',
		public string $entitlement = '',
		public array $autoload = [],
	) {
	}

	/**
	 * Where discovery found this extension: `bundled` (ships in the T3
	 * package), `composer` (a `totalcms-extension` package in vendor/),
	 * `project` (the site's own `extensions/` directory) or `user`
	 * (`tcms-data/extensions/`). The three non-user origins cannot be
	 * removed from the admin or CLI — the package, Composer, or source
	 * control owns the files.
	 */
	public function origin(): string
	{
		return match (true) {
			$this->bundled                => 'bundled',
			$this->project                => 'project',
			$this->composerPackage !== '' => 'composer',
			default                       => 'user',
		};
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		return new self(
			id: (string)($data['id'] ?? ''),
			name: (string)($data['name'] ?? ''),
			description: (string)($data['description'] ?? ''),
			version: (string)($data['version'] ?? '0.0.0'),
			requires: is_array($data['requires'] ?? null) ? $data['requires'] : [],
			entrypoint: (string)($data['entrypoint'] ?? 'Extension.php'),
			settingsSchema: isset($data['settings_schema']) ? (string)$data['settings_schema'] : null,
			minEdition: (string)($data['min_edition'] ?? 'lite'),
			author: is_array($data['author'] ?? null) ? $data['author'] : [],
			license: (string)($data['license'] ?? 'proprietary'),
			links: self::parseLinks($data['links'] ?? null),
			icon: (string)($data['icon'] ?? ''),
			hidden: (bool)($data['hidden'] ?? false),
			reviewNote: (string)($data['reviewNote'] ?? ''),
			defaultEnabled: (bool)($data['default_enabled'] ?? false),
			entitlement: (string)($data['entitlement'] ?? ''),
			autoload: self::parseAutoload($data['autoload'] ?? null),
		);
	}

	/**
	 * The `psr-4` map of the manifest's `autoload` block: the folders of each
	 * namespace, in the order given. A namespace takes one folder or a list
	 * of them, as in a composer.json. Anything else in the block is dropped.
	 *
	 * @return array<string,list<string>>
	 */
	private static function parseAutoload(mixed $raw): array
	{
		$psr4 = is_array($raw) ? ($raw['psr-4'] ?? null) : null;
		if (!is_array($psr4)) {
			return [];
		}

		$map = [];
		foreach ($psr4 as $namespace => $folders) {
			$folders = array_values(array_filter(is_array($folders) ? $folders : [$folders], is_string(...)));
			if (is_string($namespace) && $namespace !== '' && $folders !== []) {
				$map[$namespace] = $folders;
			}
		}

		return $map;
	}

	/**
	 * Normalize the manifest's links field. Accepts a list of {label, url}
	 * objects; silently drops malformed entries.
	 *
	 * @return list<array{label: string, url: string}>
	 */
	private static function parseLinks(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}

		$links = [];
		foreach ($raw as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$label = (string)($entry['label'] ?? '');
			$url   = (string)($entry['url'] ?? '');
			if ($label === '' || $url === '') {
				continue;
			}
			$links[] = ['label' => $label, 'url' => $url];
		}

		return $links;
	}

	public function requiresTotalCmsVersion(): string
	{
		return (string)($this->requires['totalcms'] ?? '>=3.0.0');
	}

	public function requiresPhpVersion(): string
	{
		return (string)($this->requires['php'] ?? '>=8.4');
	}

	/**
	 * @return array<string,string> Extension ID => version constraint
	 */
	public function requiredExtensions(): array
	{
		$extensions = $this->requires['extensions'] ?? [];

		return is_array($extensions) ? $extensions : [];
	}

	/**
	 * Return a copy with the bundled flag set. Used by ExtensionDiscovery
	 * when it finds a manifest under `resources/extensions/` rather than
	 * the user's `tcms-data/extensions/`. Manifest JSON itself never declares
	 * `bundled` — it's derived from the discovery path.
	 */
	public function withBundled(bool $bundled): self
	{
		return $this->with(['bundled' => $bundled]);
	}

	/**
	 * Return a copy with the project flag set. Used by ExtensionDiscovery when
	 * it finds a manifest under the project-level `extensions/` directory
	 * rather than `tcms-data/extensions/`. Manifest JSON itself never declares
	 * `project` — it's derived from the discovery path.
	 */
	public function withProject(bool $project): self
	{
		return $this->with(['project' => $project]);
	}

	/**
	 * Return a copy naming the Composer package that installed it. Used by
	 * ExtensionDiscovery for packages of type `totalcms-extension` found in
	 * vendor/. Manifest JSON itself never declares it — it's derived from
	 * what Composer reports as installed.
	 */
	public function withComposerPackage(string $composerPackage): self
	{
		return $this->with(['composerPackage' => $composerPackage]);
	}

	/**
	 * Return a copy with the version overridden. Used by ExtensionDiscovery
	 * to force bundled extensions to report the running T3 version — they
	 * ship in the package and can never have a different version than core,
	 * so any per-extension version in the manifest would be a fiction.
	 */
	public function withVersion(string $version): self
	{
		return $this->with(['version' => $version]);
	}

	/**
	 * A copy with some fields replaced. Every field is a promoted public
	 * property, so a new field is threaded through here automatically.
	 *
	 * @param array<string,mixed> $overrides
	 */
	private function with(array $overrides): self
	{
		return new self(...array_merge(get_object_vars($this), $overrides));
	}

	public function vendor(): string
	{
		$parts = explode('/', $this->id, 2);

		return $parts[0];
	}

	public function shortName(): string
	{
		$parts = explode('/', $this->id, 2);

		return $parts[1] ?? $this->id;
	}
}
