<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Property\Service;

use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Property\Data\DepotData;

class DepotRemover extends FileRemover
{
	#[\Override]
	public function deleteFile(
		string $collection,
		string $objectID,
		string $property,
		string $name,
		?string $subpath = null,
	): ObjectData {
		// A blank name makes the storage path resolve to the depot root — or to
		// the parent folder under a subpath — so "delete this entry" would
		// delete every file in it.
		if (trim($name) === '') {
			throw new \InvalidArgumentException('A depot file or folder name is required');
		}

		if (!$this->objectFetcher->existsObject($collection, $objectID)) {
			throw new \UnexpectedValueException("Object $objectID does not exist in $collection");
		}

		$depot = $this->fetchProperty($collection, $objectID, $property);
		if (!$depot instanceof DepotData) {
			throw new \RuntimeException('Expected instance of DepotData');
		}

		// Drop the entry from the depot tree and save the record BEFORE touching
		// disk — a refused save (whole-object validation) must leave the file in
		// place rather than a record that names a file that no longer exists.
		$depotManager = new DepotPropertyManager($depot);
		$depotManager->deleteFile($name, $subpath);

		$updated = $this->updateObject($collection, $objectID, $property, $depot->transform());

		// A file, or a folder with everything in it: to the trash when it is on.
		$this->fileBackups?->setAside($collection, $objectID, $property, $subpath, $name);
		$this->storage->deleteDirectory($collection, $objectID, $property, $name, $subpath);
		$this->storage->deleteFile($collection, $objectID, $property, $name, $subpath);

		return $updated;
	}
}
