<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Export\Service;

use TotalCMS\Infrastructure\Filesystem\PathUtils;
use TotalCMS\Support\Config;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Object\Repository\ObjectRepository;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;

/**
 * Service for creating zip files of collection data including all files and folders.
 */
readonly class CollectionZipper
{
	public function __construct(
		private Config $config,
		private ObjectRepository $objects,
		private IndexRepository $index,
	) {
	}

	/**
	 * Create a zip file of a collection's data folder.
	 *
	 * @throws \RuntimeException If zip creation fails
	 *
	 * @return string The path to the created zip file
	 */
	public function createCollectionZip(string $collection): string
	{
		$collectionPath = PathUtils::absolutePath($this->config->datadir, $collection);

		if (!is_dir($collectionPath)) {
			throw new \RuntimeException(sprintf('Collection directory not found: %s', $collectionPath));
		}

		// The collection's table and the lock files stay behind. The table
		// is a binary copy of the object files (rebuilt wherever they go),
		// and a database copied while it is open is not a whole database.
		// Only in the collection's own folder: an uploaded `composer.lock`
		// further down is somebody's file.
		$zip = ZipBuilder::temp('collection-' . $collection);
		$zip->addTree($collectionPath, $collection, static fn (string $path): bool => str_contains($path, DIRECTORY_SEPARATOR)
			|| (!str_starts_with($path, CollectionDatabases::FILE) && !str_ends_with($path, '.lock')));

		// A sqlite collection has no object files: its objects go in as the
		// JSON files they would be, so the zip reads the same either way.
		if ($this->index->holdsData($collection)) {
			foreach ($this->index->fetchObjectIdsFromTable($collection) as $id) {
				$stored = $this->objects->fetchStored($collection, $id);
				if ($stored !== null) {
					$zip->addString((string)json_encode($stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $collection . '/' . $id . '.json');
				}
			}
		}

		return $zip->close();
	}

	/**
	 * Get the filename for the zip download.
	 */
	public function getZipFilename(string $collection): string
	{
		return sprintf('collection-%s.zip', $collection);
	}
}
