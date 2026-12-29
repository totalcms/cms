<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Engagement\Data\CommentAggregate;
use TotalCMS\Domain\Engagement\Data\RatingAggregate;
use TotalCMS\Domain\Engagement\Data\RebuildReport;
use TotalCMS\Domain\Engagement\Data\ResponseKind;
use TotalCMS\Domain\Engagement\Data\ResponseTarget;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Object\Service\BulkObjectService;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

/**
 * Keeps the aggregate a rated or commented object stores: the count, sum
 * and average of its approved reviews, or the count and newest date of its
 * approved comments. The responses are the truth; the aggregate is a copy
 * kept on the object so a listing can show and sort by it without reading
 * them.
 *
 * The object is saved only when the numbers change, as the system (the
 * property is server-only), and with its dates left alone: a new review is
 * not a change to the product.
 */
final readonly class ResponseAggregator
{
	private LoggerInterface $logger;

	public function __construct(
		private ResponseCollections $collections,
		private ResponseTargetResolver $targets,
		private IndexReader $index,
		private ObjectFetcher $objects,
		private ObjectUpdater $updater,
		private BulkObjectService $bulk,
		private ActorContext $actors,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::App);
	}

	/**
	 * Count the approved responses in $responses for one object again and
	 * store the result on it.
	 *
	 * @return bool whether the object was saved; false when the numbers were
	 *              already right, or the object or its field is not there
	 */
	public function recompute(string $responses, string $targetCollection, string $targetId): bool
	{
		$kind = $this->collections->kindOf($responses);
		if (!$kind instanceof ResponseKind) {
			return false;
		}

		$target = $this->targets->find($kind, $responses, $targetCollection, $targetId);
		if (!$target instanceof ResponseTarget) {
			$this->logger->debug('No field to keep an aggregate in.', ['responses' => $responses, 'target' => "{$targetCollection}/{$targetId}"]);

			return false;
		}

		$rows = $this->approved($target);
		if ($rows === null) {
			return false;
		}

		$object = $this->objects->fetchObject($targetCollection, $targetId)->toArray();
		$stored = is_array($object[$target->property] ?? null) ? $object[$target->property] : [];

		if ($kind === ResponseKind::Review) {
			$new = RatingAggregate::fromValues($target->max(), array_column($rows, 'value'));
			if ($new->equals(RatingAggregate::fromArray($stored, $target->max()))) {
				return false;
			}
		} else {
			$new = CommentAggregate::fromItems($rows);
			if ($new->equals(CommentAggregate::fromArray($stored))) {
				return false;
			}
		}

		$object[$target->property] = $new->toArray();
		$this->actors->runAs(
			Actor::system(),
			fn () => $this->updater->updateObject($targetCollection, $targetId, $object, silent: false, preserveDates: true),
		);

		return true;
	}

	/**
	 * Put the aggregate right on every object that has a response in
	 * $responses, and on every object of the collections whose field is
	 * kept from it (so one whose responses are all gone is reset).
	 *
	 * A response whose object no longer exists is an orphan: counted, and
	 * deleted when $prune is set.
	 */
	public function rebuildCollection(string $responses, bool $prune = false): RebuildReport
	{
		if (!$this->collections->kindOf($responses) instanceof ResponseKind) {
			return new RebuildReport();
		}

		$targets = [];
		$orphans = [];
		$exists  = [];
		foreach ($this->rows($responses, RowQuery::all(), 'targetId') as $row) {
			$collection = self::text($row['targetCollection'] ?? '');
			$id         = self::text($row['targetId'] ?? '');
			$key        = $collection . "\0" . $id;

			$exists[$key] ??= $this->targets->targetExists($collection, $id);
			if ($exists[$key]) {
				$targets[$key] = [$collection, $id];
			} else {
				$orphans[] = self::text($row['id'] ?? '');
			}
		}

		foreach ($this->targets->propertiesPointingAt($responses) as $field) {
			foreach ($this->index->find($field['collection'], RowQuery::all())->rows as $row) {
				$id                                       = self::text($row['id'] ?? '');
				$targets[$field['collection'] . "\0" . $id] = [$field['collection'], $id];
			}
		}

		$updated = 0;
		foreach ($targets as [$collection, $id]) {
			$updated += (int)$this->recompute($responses, $collection, $id);
		}

		$pruned = 0;
		if ($prune && $orphans !== []) {
			$pruned = count($this->actors->runAs(Actor::system(), fn (): array => $this->bulk->deleteMany($responses, $orphans))['deleted']);
		}

		return new RebuildReport($updated, count($targets) - $updated, count($orphans), $pruned);
	}

	/**
	 * The approved responses of one object, or null when the collection's
	 * table cannot answer (a schema that inherits `reviews` but has lost one
	 * of its properties).
	 *
	 * @return list<array<string,mixed>>|null
	 */
	private function approved(ResponseTarget $target): ?array
	{
		$query = RowQuery::all()
			->where('targetCollection', $target->collection)
			->where('targetId', $target->id)
			->where('status', 'approved');

		try {
			return $this->rows($target->responses, $query, $target->kind === ResponseKind::Review ? 'value' : 'created');
		} catch (\InvalidArgumentException $e) {
			$this->logger->warning('Responses cannot be counted: ' . $e->getMessage(), ['responses' => $target->responses]);

			return null;
		}
	}

	/**
	 * The rows of a query, each with the property $needed. A query returns
	 * the properties in the schema's index list; a schema that inherits and
	 * leaves $needed out of its list still has the column, so whole rows are
	 * asked for then.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function rows(string $collection, RowQuery $query, string $needed): array
	{
		$rows = $this->index->find($collection, $query)->rows;

		return $rows === [] || array_key_exists($needed, $rows[0]) ? $rows : $this->index->find($collection, $query->whole())->rows;
	}

	private static function text(mixed $value): string
	{
		return is_scalar($value) ? (string)$value : '';
	}
}
