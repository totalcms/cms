<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Object\Service\ObjectFetcher;

/**
 * The name a signed-in member's review or comment is shown under: taken
 * from their user record when they write it, never from what they send.
 */
final readonly class AuthorName
{
	public function __construct(private ObjectFetcher $objects)
	{
	}

	/** The member's name on their record, else the part of their id before an @, else "Member". */
	public function of(Actor $actor): string
	{
		try {
			$name = $this->objects->fetchObject($actor->authCollection, $actor->userId)->toArray()['name'] ?? '';
		} catch (\Throwable) {
			$name = '';
		}
		$name = is_string($name) ? trim($name) : '';
		if ($name !== '') {
			return $name;
		}

		$handle = trim(explode('@', $actor->userId)[0]);

		return $handle !== '' ? $handle : 'Member';
	}
}
