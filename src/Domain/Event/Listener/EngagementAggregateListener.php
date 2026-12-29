<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Event\Listener;

use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Service\EngagementAggregator;
use TotalCMS\Domain\Engagement\Service\EngagementCollections;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Object\Data\ObjectData;

/**
 * Has the aggregate on a rated or commented object follow its reviews or comments,
 * whatever wrote them: the rating and comment routes, a moderator's save in
 * the admin, a generic API call, an import, a bulk delete.
 *
 * Registered at priority -40: after the listeners at -100 that keep the
 * collection's own bookkeeping, before extension listeners at 0, so an
 * extension that reads the object on `object.created` sees the new numbers.
 *
 * In a batch (an import, a bulk delete) the objects to count are noted and
 * each is counted once when the batch ends.
 */
final class EngagementAggregateListener
{
	/** @var array<string,array<string,array{0: string, 1: string}>> Objects waiting to be counted, by engagement collection. */
	private array $pending = [];

	public function __construct(
		private readonly EngagementCollections $collections,
		private readonly EngagementAggregator $aggregator,
		private readonly EventDispatcher $events,
	) {
	}

	/**
	 * `object.created`, `object.updated`, `object.deleted`.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function onObjectChanged(array $payload): void
	{
		$collection = $this->engagementCollection($payload);
		if ($collection === null) {
			return;
		}

		$targets = $this->targetsOf($payload);
		if ($this->events->isIndexRebuildSuspended($collection)) {
			// A bulk delete: `bulk.deleted` ends it.
			$this->pending[$collection] = $targets + ($this->pending[$collection] ?? []);

			return;
		}

		foreach ($targets as [$targetCollection, $targetId]) {
			$this->aggregator->recompute($collection, $targetCollection, $targetId);
		}
	}

	/**
	 * `import.created`, `import.updated`: `import.completed` ends a batch; an
	 * object imported on its own is counted at once.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function onImportObject(array $payload): void
	{
		$collection = $this->engagementCollection($payload);
		if ($collection === null) {
			return;
		}

		$targets = $this->targetsOf($payload);
		if ($this->events->isSingleImport($collection)) {
			// One object imported on its own (a queued job): nothing will
			// say the import is over, so it is counted now.
			foreach ($targets as [$targetCollection, $targetId]) {
				$this->aggregator->recompute($collection, $targetCollection, $targetId);
			}

			return;
		}

		$this->pending[$collection] = $targets + ($this->pending[$collection] ?? []);
	}

	/**
	 * `bulk.deleted`, `import.completed`: count what the batch touched.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function onBatchEnd(array $payload): void
	{
		$collection = is_string($payload['collection'] ?? null) ? $payload['collection'] : '';
		$targets    = $this->pending[$collection] ?? [];
		unset($this->pending[$collection]);

		foreach ($targets as [$targetCollection, $targetId]) {
			$this->aggregator->recompute($collection, $targetCollection, $targetId);
		}
	}

	/**
	 * The event's collection when it holds reviews or comments, else null.
	 *
	 * @param array<string,mixed> $payload
	 */
	private function engagementCollection(array $payload): ?string
	{
		$collection = is_string($payload['collection'] ?? null) ? $payload['collection'] : '';

		return $this->collections->kindOf($collection) instanceof EngagementKind ? $collection : null;
	}

	/**
	 * The objects a changed review or comment belongs to: the one it names now, and
	 * the one it named before when that differs (it was moved).
	 *
	 * @param array<string,mixed> $payload
	 *
	 * @return array<string,array{0: string, 1: string}>
	 */
	private function targetsOf(array $payload): array
	{
		$targets = [];
		foreach (['object', 'previous'] as $key) {
			if (!($payload[$key] ?? null) instanceof ObjectData) {
				continue;
			}

			$data       = $payload[$key]->toArray();
			$collection = is_string($data['targetCollection'] ?? null) ? $data['targetCollection'] : '';
			$id         = is_string($data['targetId'] ?? null) ? $data['targetId'] : '';
			if ($collection !== '' && $id !== '') {
				$targets[$collection . "\0" . $id] = [$collection, $id];
			}
		}

		return $targets;
	}
}
