<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Which collections hold reviews or comments: those whose schema is the
 * reserved `reviews` or `comments` schema, or inherits it.
 */
final class EngagementCollections
{
	/** @var array<string,?EngagementKind> The kind each schema makes, asked once per request. */
	private array $bySchema = [];

	public function __construct(
		private readonly SchemaFetcher $schemas,
		private readonly CollectionFetcher $collections,
		private readonly CollectionLister $lister,
	) {
	}

	/** Reviews, comments, or null for any other collection and for one that does not exist. */
	public function kindOf(string $collection): ?EngagementKind
	{
		if ($collection === '') {
			return null;
		}

		$data = $this->collections->fetchCollection($collection);

		return $data instanceof CollectionData ? $this->kindOfSchema($data->schema) : null;
	}

	public function exists(string $collection): bool
	{
		return $collection !== '' && $this->collections->fetchCollection($collection) instanceof CollectionData;
	}

	/**
	 * The ids of every engagement collection, sorted.
	 *
	 * @return list<string>
	 */
	public function all(): array
	{
		$ids = [];
		foreach ($this->lister->listAllCollections() as $collection) {
			if ($this->kindOfSchema($collection->schema) instanceof EngagementKind) {
				$ids[] = $collection->id;
			}
		}
		sort($ids);

		return $ids;
	}

	private function kindOfSchema(string $schemaId): ?EngagementKind
	{
		if (array_key_exists($schemaId, $this->bySchema)) {
			return $this->bySchema[$schemaId];
		}

		$kind = null;
		foreach (EngagementKind::cases() as $case) {
			try {
				$is = $this->schemas->isOrInherits($schemaId, $case->value);
			} catch (\Throwable) {
				// A collection whose schema cannot be read holds nothing we know of.
				$is = false;
			}
			if ($is) {
				$kind = $case;

				break;
			}
		}

		return $this->bySchema[$schemaId] = $kind;
	}
}
