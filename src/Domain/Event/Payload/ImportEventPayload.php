<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Event\Payload;

/**
 * Payload for import.completed events.
 */
readonly class ImportEventPayload extends EventPayload
{
	/**
	 * @param array<string> $created IDs of newly created objects
	 * @param array<string> $updated IDs of updated objects
	 */
	public function __construct(
		public string $collection,
		public int $count,
		public array $created = [],
		public array $updated = [],
	) {
	}

	/** @return array<string,mixed> */
	#[\Override]
	public function toArray(): array
	{
		return [
			'collection' => $this->collection,
			'count'      => $this->count,
			'created'    => $this->created,
			'updated'    => $this->updated,
		];
	}
}
