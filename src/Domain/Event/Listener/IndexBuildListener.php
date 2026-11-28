<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Event\Listener;

use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\JobQueue\Service\JobQueuer;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Keeps collection tables right when something other than a single save
 * changes them.
 *
 * A save and a delete write their own row (ObjectRepository), so there is no
 * listener for them. What is left: a schema change may need the table
 * rebuilt, and an import or a bulk delete ends with one build.
 */
class IndexBuildListener
{
	public function __construct(
		private readonly IndexBuilder $indexBuilder,
		private readonly CollectionLister $collectionLister,
		private readonly EventDispatcher $eventDispatcher,
		private readonly SchemaFetcher $schemaFetcher,
		private readonly JobQueuer $jobQueuer,
	) {
	}

	public function register(EventDispatcher $dispatcher): void
	{
		$dispatcher->listen('schema.saved', $this->onSchemaSaved(...), -100);
		$dispatcher->listen('import.completed', $this->onImportCompleted(...), -100);
		$dispatcher->listen('bulk.deleted', $this->onBulkDeleted(...), -100);
	}

	/**
	 * A new property gets its column, and a changed index list its SQL
	 * indexes, the next time the table is opened. Only a property whose kind
	 * changed needs the table rebuilt at once, and schemaChanged() rebuilds
	 * only then. It always drops the cached listing: the list of properties
	 * a listing returns may have changed.
	 *
	 * Every collection whose schema is the saved one, or inherits from it at
	 * any depth, is affected: a child's table has the parent's columns.
	 *
	 * A rebuild from the files is queued as well. A changed definition can
	 * change what an old value reads as without changing its column's kind
	 * (text made a date, a new default), and only reading the files again
	 * puts those rows right. Queued, because it is not urgent and a schema
	 * save must not wait on a large collection.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function onSchemaSaved(array $payload): void
	{
		$schemaId    = (string)$payload['schema'];
		$collections = $this->collectionLister->listAllCollections();

		foreach ($collections as $collection) {
			if ($collection->schema !== $schemaId && !$this->schemaFetcher->isOrInherits($collection->schema, $schemaId)) {
				continue;
			}

			$this->indexBuilder->schemaChanged($collection->id);

			if ($this->indexBuilder->rebuildsFromFiles($collection->id)) {
				$this->jobQueuer->queueBuildIndex($collection->id);
			}
		}
	}

	/** @param array<string,mixed> $payload */
	public function onImportCompleted(array $payload): void
	{
		$collection = (string)$payload['collection'];

		$this->eventDispatcher->resumeIndexRebuild($collection);
		$this->indexBuilder->buildIndex($collection);
	}

	/**
	 * End of a bulk delete: one build, which also puts `totalObjects` right,
	 * so the suppressed per-object metadata decrements need no flush.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function onBulkDeleted(array $payload): void
	{
		$collection = (string)$payload['collection'];

		$this->eventDispatcher->resumeIndexRebuild($collection);
		$this->indexBuilder->buildIndex($collection);
	}
}
