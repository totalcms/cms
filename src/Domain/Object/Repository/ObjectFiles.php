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
 * A collection's object files, found, read, written and removed as files
 * and nothing else: no row, no validation, no cache, no event.
 *
 * FileObjectStore is this with the row beside each file. The format
 * converter uses it bare, to turn the rows of a sqlite collection into
 * files while the rows are still the objects.
 */
final class ObjectFiles
{
	private const array FORMATS = [CollectionData::FORMAT_JSON, CollectionData::FORMAT_MARKDOWN];

	/** @var array<string,?string> collection id → body property, for this request */
	private array $bodyProperties = [];

	public function __construct(
		private readonly StorageAdapterInterface $filesystem,
		private readonly ObjectFileCodec $codec,
		private readonly SchemaFetcher $schemaFetcher,
		private readonly IndexRepository $index,
	) {
	}

	/**
	 * The file an object has, or null: `{id}` in $preferred first, then in
	 * the other format.
	 */
	public function find(string $collection, string $id, string $preferred = CollectionData::FORMAT_JSON): ?string
	{
		$other = $preferred === CollectionData::FORMAT_MARKDOWN ? CollectionData::FORMAT_JSON : CollectionData::FORMAT_MARKDOWN;
		foreach ([$preferred, $other] as $format) {
			$path = $this->path($collection, $id, $format);
			if ($this->filesystem->fileExists($path)) {
				return $path;
			}
		}

		return null;
	}

	/**
	 * What an object file holds.
	 *
	 * @throws \UnexpectedValueException when the file cannot be parsed
	 *
	 * @return array<string,mixed>
	 */
	public function read(string $collection, string $id, string $path): array
	{
		$format = str_ends_with($path, '.md') ? CollectionData::FORMAT_MARKDOWN : CollectionData::FORMAT_JSON;
		$data   = $this->codec->decode($this->filesystem->read($path), $format, $this->bodyProperty($collection));
		// The file name is the object's identity, not whatever an `id:`
		// line in hand-edited frontmatter says (it's optional, and wrong
		// or absent values must not matter). Applies to both formats so a
		// stray/mismatched `id` in a JSON file can't confuse it either.
		$data['id'] = $id;

		return $data;
	}

	/**
	 * Write an object's file from what is stored for it.
	 *
	 * @param array<string,mixed> $stored the object as stored, with its id
	 */
	public function write(string $collection, array $stored, string $format): void
	{
		$this->filesystem->write(
			$this->path($collection, (string)$stored['id'], $format),
			$this->codec->encode($stored, $format, $this->bodyProperty($collection)),
		);
	}

	/**
	 * Remove an object's file, in whichever format it is (both, when it
	 * has both).
	 *
	 * @return bool whether a file was removed
	 */
	public function remove(string $collection, string $id): bool
	{
		$removed = false;
		foreach (self::FORMATS as $format) {
			$removed = $this->removeFile($collection, $id, $format) || $removed;
		}

		return $removed;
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
			foreach (self::FORMATS as $candidate) {
				if ($candidate === $format && isset($keep[$id])) {
					continue;
				}

				$this->removeFile($collection, (string)$id, $candidate);
			}
		}
	}

	private function removeFile(string $collection, string $id, string $format): bool
	{
		$path = $this->path($collection, $id, $format);

		return $this->filesystem->fileExists($path) && $this->filesystem->delete($path);
	}

	private function path(string $collection, string $id, string $format): string
	{
		return PathUtils::buildPath(collection: $collection, filename: $id . $this->codec->extension($format));
	}

	/** The property a markdown file keeps as its body. */
	private function bodyProperty(string $collection): ?string
	{
		if (!array_key_exists($collection, $this->bodyProperties)) {
			try {
				$this->bodyProperties[$collection] = $this->codec->bodyProperty($this->schemaFetcher->fetchSchemaForCollection($collection)->properties);
			} catch (\Throwable) {
				$this->bodyProperties[$collection] = null;
			}
		}

		return $this->bodyProperties[$collection];
	}
}
