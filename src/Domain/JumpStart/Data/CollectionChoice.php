<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Data;

/**
 * What an export takes from one collection besides its definition: none of
 * its objects, all of them, the ones picked, or an order for generated
 * sample content, and whether the images and files of those objects go too.
 */
final readonly class CollectionChoice
{
	public const string NONE   = 'none';
	public const string ALL    = 'all';
	public const string PICK   = 'pick';
	public const string SAMPLE = 'sample';

	/** Sample content shows a design filled in; it is not a load test. */
	public const int MAX_SAMPLE = 500;

	/**
	 * @param list<string> $objectIds the objects to take, for PICK
	 * @param int          $count     how many objects the receiving site generates, for SAMPLE
	 * @param bool         $files     with the objects, also their images and files
	 */
	public function __construct(
		public string $content = self::NONE,
		public array $objectIds = [],
		public int $count = 0,
		public bool $files = false,
	) {
	}

	/** Whether any real object of the collection is exported. */
	public function bringsObjects(): bool
	{
		return $this->content === self::ALL || ($this->content === self::PICK && $this->objectIds !== []);
	}

	public function takes(string $objectId): bool
	{
		return $this->content === self::ALL || ($this->content === self::PICK && in_array($objectId, $this->objectIds, true));
	}

	/** How many objects to ask the receiving site to generate; 0 when none. */
	public function sampleCount(): int
	{
		return $this->content === self::SAMPLE ? max(1, min($this->count, self::MAX_SAMPLE)) : 0;
	}

	/** Whether the files of the exported objects go with them. */
	public function bringsFiles(): bool
	{
		return $this->files && $this->bringsObjects();
	}
}
