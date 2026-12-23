<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Builder\Data;

readonly class StarterManifest
{
	public string $name;
	public string $description;
	public string $version;

	/** @var list<string> what the site must have before this starter can be scaffolded, such as `commerce` */
	public array $requires;

	/**
	 * @param array<string,mixed> $data
	 * @param string              $id   `vendor/name` for a theme installed on the site; '' for a starter that ships with Total CMS
	 */
	public function __construct(array $data, public string $directory, public string $id = '')
	{
		$this->name        = (string)($data['name'] ?? 'Unknown');
		$this->description = (string)($data['description'] ?? '');
		$this->version     = (string)($data['version'] ?? '1.0.0');
		$this->requires    = array_values(array_filter(is_array($data['requires'] ?? null) ? $data['requires'] : [], is_string(...)));
	}

	/** Whether this is a theme installed on the site, as opposed to a starter that ships with Total CMS. */
	public function isInstalledTheme(): bool
	{
		return $this->id !== '';
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id'          => $this->id,
			'source'      => $this->isInstalledTheme() ? 'installed' : 'bundled',
			'name'        => $this->name,
			'description' => $this->description,
			'version'     => $this->version,
			'requires'    => $this->requires,
		];
	}
}
