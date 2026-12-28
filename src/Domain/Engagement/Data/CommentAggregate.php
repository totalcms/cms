<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Data;

/**
 * What a commented object stores about its approved comments: how many, and
 * when the newest one was written.
 */
final readonly class CommentAggregate
{
	/**
	 * @param string $latest the newest comment's `created` date, '' when there is none
	 */
	public function __construct(
		public int $total,
		public string $latest,
	) {
	}

	/**
	 * Build the aggregate of a list of comments. Each carries `created`; one
	 * without a readable date still counts.
	 *
	 * @param array<int|string,mixed> $items
	 */
	public static function fromItems(array $items): self
	{
		$latest     = '';
		$latestTime = null;

		foreach ($items as $item) {
			$created = is_array($item) && is_string($item['created'] ?? null) ? $item['created'] : '';
			$time    = $created !== '' ? strtotime($created) : false;
			if ($time !== false && ($latestTime === null || $time > $latestTime)) {
				$latestTime = $time;
				$latest     = $created;
			}
		}

		return new self(count($items), $latest);
	}

	/**
	 * Read a stored aggregate back. Nothing stored is no comments.
	 *
	 * @param array<int|string,mixed> $stored
	 */
	public static function fromArray(array $stored): self
	{
		$total = $stored['total'] ?? 0;

		return new self(
			is_numeric($total) ? max(0, (int)$total) : 0,
			is_string($stored['latest'] ?? null) ? $stored['latest'] : '',
		);
	}

	/** @return array{total: int, latest: string} */
	public function toArray(): array
	{
		return ['total' => $this->total, 'latest' => $this->latest];
	}

	public function equals(self $other): bool
	{
		return $this->toArray() === $other->toArray();
	}
}
