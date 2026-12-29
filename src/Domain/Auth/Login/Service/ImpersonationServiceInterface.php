<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Login\Service;

use TotalCMS\Domain\Auth\Login\Exception\ImpersonationException;
use TotalCMS\Domain\Collection\Data\CollectionData;

/**
 * Contract for user impersonation. Extracted so actions can type-hint against
 * the interface and unit tests can mock it without removing the `final` keyword
 * from the concrete service.
 */
interface ImpersonationServiceInterface
{
	/**
	 * @throws ImpersonationException when a guard check fails
	 */
	public function start(string $collection, string $userId): void;

	public function stop(): void;

	public function isImpersonating(): bool;

	/** @return array{userId: string, collection: string}|null */
	public function impersonator(): ?array;

	/**
	 * Whether the admin offers Impersonate on the users of this collection to
	 * whoever is signed in: start()'s rules about the actor and the collection.
	 */
	public function offeredIn(CollectionData $collection): bool;

	/**
	 * Whether one user of a collection that offeredIn() passed can be the
	 * target: start()'s rules about the user. $groups is the user's groups
	 * when the caller has the record in hand, which saves reading it.
	 */
	public function canTarget(string $collection, string $userId, mixed $groups = null): bool;
}
