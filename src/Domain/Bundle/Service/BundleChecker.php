<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Bundle\Service;

use TotalCMS\Domain\Bundle\Data\BundleData;
use TotalCMS\Domain\Bundle\Repository\BundleRepository;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Repository\SchemaRepository;
use TotalCMS\Support\PathResolver;

class BundleChecker
{
	private function baseDir(): string
	{
		return PathResolver::packageRoot() . '/';
	}
	private const string REINSTALL = 'Total CMS installation has been corrupted. Please reinstall. ';

	private BundleData $bundle;

	public function __construct(
		private readonly BundleRepository $bundleRepository,
	) {
	}

	public function check(): bool
	{
		if (!$this->bundleRepository->localBundleExists()) {
			$this->verify();
		}

		return $this->bundleRepository->bundleExists()
			&& $this->bundleRepository->localBundleExists();
	}

	public function verify(): bool
	{
		$this->bundle = $this->bundleRepository->fetchBundle();

		if ($this->compareBundle()) {
			$this->saveBundle();
		}

		return $this->check();
	}

	private function saveBundle(): void
	{
		$this->bundleRepository->saveLocalBundle($this->bundle);
	}

	private function compareBundle(): bool
	{
		foreach ($this->bundle->bundle as $name => $bundle) {
			$bundlePath = $this->baseDir() . $name;

			if (!file_exists($bundlePath)) {
				throw new \DomainException(self::REINSTALL . "$name missing from local Bundle.");
			}
			if (hash_file('sha256', $bundlePath) !== $bundle) {
				throw new \UnexpectedValueException(self::REINSTALL . "Bundle $name cannot be verified.");
			}
		}

		return $this->compareLocalBundle();
	}

	/**
	 * Every schema Total CMS ships must be in the manifest. Walks the constant,
	 * not a schema lister: a list built through the cache once took in an
	 * extension's schema id (a custom copy of it, read as a core schema), and
	 * an extension's schema is never in the manifest, so every write failed.
	 */
	private function compareLocalBundle(): bool
	{
		foreach (SchemaData::RESERVED_SCHEMAS as $id) {
			$schemaPath = SchemaRepository::defaultSchemaDir() . "{$id}.json";
			$bundlePath = "resources/schemas/{$id}.json";

			if (!isset($this->bundle->bundle[$bundlePath]) || !is_file($schemaPath)) {
				throw new \DomainException(self::REINSTALL . "$bundlePath missing from Bundle.");
			}
			if (hash_file('sha256', $schemaPath) !== $this->bundle->bundle[$bundlePath]) {
				throw new \UnexpectedValueException(self::REINSTALL . "Bundle $bundlePath cannot be validated.");
			}
		}

		return true;
	}
}
