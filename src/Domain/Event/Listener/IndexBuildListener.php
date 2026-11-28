<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Event\Listener;

use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Index\Service\IndexBuilder;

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
	 * changed needs the table rebuilt, and schemaChanged() rebuilds only
	 * then. It always drops the cached listing: the list of properties a
	 * listing returns may have changed.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function onSchemaSaved(array $payload): void
	{
		$schemaId    = (string)$payload['schema'];
		$collections = $this->collectionLister->listAllCollections();

		foreach ($collections as $collection) {
			if ($collection->schema === $schemaId) {
				$this->indexBuilder->schemaChanged($collection->id);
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
