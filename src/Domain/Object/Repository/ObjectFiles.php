<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Object\Repository;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Object\Service\ObjectFileCodec;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Infrastructure\Filesystem\PathUtils;

/**
 * A collection's object files, written and removed as files and nothing
 * else: no row, no validation, no cache, no event.
 *
 * For the format converter, which turns the rows of a sqlite collection
 * into files while the rows are still the objects. Everything else saves
 * through ObjectRepository.
 */
final readonly class ObjectFiles
{
	public function __construct(
		private StorageAdapterInterface $filesystem,
		private ObjectFileCodec $codec,
		private SchemaFetcher $schemaFetcher,
		private IndexRepository $index,
	) {
	}

	/**
	 * Write an object's file from what is stored for it.
	 *
	 * @param array<string,mixed> $stored the object as stored, with its id
	 */
	public function write(string $collection, array $stored, string $format): void
	{
		$this->filesystem->write(
			PathUtils::buildPath(collection: $collection, filename: $stored['id'] . $this->codec->extension($format)),
			$this->codec->encode($stored, $format, $this->bodyProperty($collection)),
		);
	}

	/**
	 * Remove every object file of the collection except `{id}` in $format
	 * for the ids given: the other format's file for an id, and both for an
	 * id not given. Folders, uploads and dot files are not object files.
	 *
	 * @param list<string> $ids
	 */
	public function removeExcept(string $collection, array $ids, string $format): void
	{
		$keep = array_fill_keys($ids, true);

		foreach ($this->index->fetchObjectIdsFromDisk($collection) as $id) {
			foreach ([CollectionData::FORMAT_JSON, CollectionData::FORMAT_MARKDOWN] as $candidate) {
				if ($candidate === $format && isset($keep[$id])) {
					continue;
				}

				$path = PathUtils::buildPath(collection: $collection, filename: $id . $this->codec->extension($candidate));
				if ($this->filesystem->fileExists($path)) {
					$this->filesystem->delete($path);
				}
			}
		}
	}

	/** The property a markdown file keeps as its body, as ObjectRepository decides it. */
	private function bodyProperty(string $collection): ?string
	{
		try {
			return $this->codec->bodyProperty($this->schemaFetcher->fetchSchemaForCollection($collection)->properties);
		} catch (\Throwable) {
			return null;
		}
	}
}
