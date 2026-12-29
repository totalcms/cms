<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Object\Repository;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Index\Repository\IndexRepository;

/**
 * The objects of a json or markdown collection: each is a file, and the
 * collection's table holds a copy of it as a row.
 */
final readonly class FileObjectStore implements ObjectStore
{
	public function __construct(
		private ObjectFiles $files,
		private IndexRepository $index,
		private CollectionFetcher $collections,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function read(string $collection, string $id): ?array
	{
		$path = $this->path($collection, $id);
		if ($path === null) {
			return null;
		}

		try {
			return $this->files->read($collection, $id, $path);
		} catch (\UnexpectedValueException $e) {
			$this->logger->warning('Skipping unreadable object file', [
				'collection' => $collection,
				'id'         => $id,
				'path'       => $path,
				'error'      => $e->getMessage(),
			]);

			return null;
		}
	}

	#[\Override]
	public function exists(string $collection, string $id): bool
	{
		return $this->path($collection, $id) !== null;
	}

	#[\Override]
	public function write(string $collection, array $data): void
	{
		$format = $this->format($collection);

		// The file and its row are written under one lock, the file first:
		// it is the truth, and two saves of one object at once must not
		// leave one's file with the other's row. A row that cannot be
		// written does not fail the save (see IndexRepository::putObject()).
		$this->index->putObject($collection, $data, function () use ($collection, $data, $format): void {
			$this->files->write($collection, $data, $format);
		});
	}

	#[\Override]
	public function delete(string $collection, string $id): bool
	{
		$deleted = false;

		// The file and its row go under one lock, like a save's. Whether or
		// not a file was there: a row with no file must go too.
		$this->index->removeObject($collection, $id, function () use ($collection, $id, &$deleted): void {
			$deleted = $this->files->remove($collection, $id);
		});

		return $deleted;
	}

	/**
	 * The collection's format is tried first, then the other extension, so
	 * a half-converted collection and a file dropped in by hand both load.
	 */
	#[\Override]
	public function path(string $collection, string $id): ?string
	{
		return $this->files->find($collection, $id, $this->format($collection));
	}

	/**
	 * The format a write takes. Not memoized: CollectionFetcher holds the
	 * request-level cache and is the one place it is cleared, so a format
	 * that flips mid-request (the markdown converter) is seen here.
	 */
	private function format(string $collection): string
	{
		$info = $this->collections->fetchCollection($collection);

		return $info instanceof CollectionData && $info->format === CollectionData::FORMAT_MARKDOWN
			? CollectionData::FORMAT_MARKDOWN
			: CollectionData::FORMAT_JSON;
	}
}
