<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Object\Repository;

/**
 * Where a collection keeps its objects: as files, or as the rows of its
 * table. ObjectRepository picks one per collection and asks it the same
 * five things, so nothing above it has to know which it got.
 *
 * A store keeps and returns an object as stored: no validation, no cache,
 * no event, and not the files uploaded to the object. Those are the
 * repository's.
 */
interface ObjectStore
{
	/**
	 * The object as stored, or null when there is none with the id or what
	 * is stored cannot be read.
	 *
	 * @return array<string,mixed>|null
	 */
	public function read(string $collection, string $id): ?array;

	public function exists(string $collection, string $id): bool;

	/**
	 * Store the object, replacing the one with its id.
	 *
	 * @param array<string,mixed> $data every property, with the id
	 */
	public function write(string $collection, array $data): void;

	/**
	 * Remove the object.
	 *
	 * @return bool whether there was one to remove
	 */
	public function delete(string $collection, string $id): bool;

	/**
	 * The file the object is, relative to the data folder, or null when it
	 * has none: no such object, or a store that keeps no files.
	 */
	public function path(string $collection, string $id): ?string;
}
