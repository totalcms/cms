<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Event\Payload;

use TotalCMS\Domain\Engagement\Data\EngagementVerdict;

/**
 * Payload of the guard events `ratings.before_write` and
 * `comments.before_write`: a review or comment that has passed every check
 * of core's and is about to be written (or deleted). A listener that wants
 * it refused calls `$event['verdict']->deny('why')`.
 */
readonly class EngagementWritePayload extends EventPayload
{
	/**
	 * @param string                   $operation        `save` or `delete` for a review; `create`, `update` or `delete` for a comment
	 * @param string                   $collection       the collection the review or comment is stored in
	 * @param string                   $targetCollection the collection of the object responded to
	 * @param string                   $targetId         that object's id
	 * @param string                   $userCollection   the author's auth collection, '' when anonymous
	 * @param string                   $userId           the author's id, '' when anonymous
	 * @param array<string,mixed>      $data             the fields to be written, after validation
	 * @param array<string,mixed>|null $existing         the stored object on an update or delete
	 */
	public function __construct(
		public string $operation,
		public string $collection,
		public string $targetCollection,
		public string $targetId,
		public string $userCollection,
		public string $userId,
		public array $data,
		public ?array $existing,
		public EngagementVerdict $verdict,
	) {
	}

	/** @return array<string,mixed> */
	#[\Override]
	public function toArray(): array
	{
		return [
			'operation'        => $this->operation,
			'collection'       => $this->collection,
			'targetCollection' => $this->targetCollection,
			'targetId'         => $this->targetId,
			'userCollection'   => $this->userCollection,
			'userId'           => $this->userId,
			'data'             => $this->data,
			'existing'         => $this->existing,
			'verdict'          => $this->verdict,
		];
	}
}
