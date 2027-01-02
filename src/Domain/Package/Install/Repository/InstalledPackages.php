<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Install\Repository;

use TotalCMS\Domain\Package\Install\Data\PackageManifest;
use TotalCMS\Domain\Storage\AtomicJsonStore;
use TotalCMS\Domain\Storage\CorruptPolicy;

/**
 * The packages this site has installed, in `tcms-data/.system/packages.json`:
 * what each one is, its version, and the address and SHA-256 it came from.
 *
 * A package is a one-time import: nothing of the file is kept, so this list
 * is the only record that it was installed. The review of a theme reads it
 * to say which version the site installed before. It is also kept so that a
 * later version can say which packages have an update, and so an operator
 * can see where a schema, a template or an extension came from.
 *
 * A package with an id (`vendor/name`) has one entry, replaced when a newer
 * version is installed. One without is listed under its SHA-256.
 */
readonly class InstalledPackages
{
	private const string FILE = '.system/packages.json';

	public function __construct(private AtomicJsonStore $store)
	{
	}

	/** @return array<string,array<string,mixed>> keyed by package id, or `sha256:…` */
	public function all(): array
	{
		$packages = [];
		foreach ($this->store->load(self::FILE, CorruptPolicy::RefuseWrites) as $key => $entry) {
			if (is_array($entry)) {
				$packages[(string)$key] = $entry;
			}
		}

		return $packages;
	}

	/** @return array<string,mixed>|null */
	public function get(string $id): ?array
	{
		return $this->all()[$id] ?? null;
	}

	/**
	 * @param string $url '' for a file the operator supplied
	 */
	public function record(PackageManifest $manifest, string $url, string $sha256): void
	{
		$key   = $manifest->id !== '' ? $manifest->id : 'sha256:' . $sha256;
		$entry = [
			'kind'        => $manifest->kind->value,
			'id'          => $manifest->id,
			'name'        => $manifest->name,
			'version'     => $manifest->version,
			'source'      => $url !== '' ? 'url' : 'file',
			'url'         => $url,
			'sha256'      => $sha256,
			'installedAt' => gmdate('Y-m-d\TH:i:s\Z'),
		];

		$this->store->mutate(
			self::FILE,
			static fn (array $data): array => [$key => $entry] + $data,
			CorruptPolicy::RefuseWrites,
			lock: true,
		);
	}
}
