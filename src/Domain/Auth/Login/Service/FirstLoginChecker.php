<?php

namespace TotalCMS\Domain\Auth\Login\Service;

use TotalCMS\Domain\AccessGroup\Service\AccessGroupManager;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Support\Config;

readonly class FirstLoginChecker
{
	public string $collection;

	public function __construct(
		private ObjectSaver $objectSaver,
		private CollectionFetcher $collectionFetcher,
		private IndexRepository $index,
		private Config $config,
		private AccessGroupManager $accessGroupManager,
		private ActorContext $actors,
	) {
		$this->collection = $this->config->auth['collection'];
	}

	public function isNewInstallation(): bool
	{
		// If data directory doesn't exist, it's definitely a new installation
		// Check this BEFORE trying to fetch collection to avoid auto-creating the directory
		if (!is_dir($this->config->datadir)) {
			return true;
		}

		// Ensure the auth collection exists (reserved collections don't auto-create)
		try {
			$this->collectionFetcher->fetchOrCreateReserved($this->collection);
		} catch (\Exception) {
			// If collection doesn't exist and can't be created, it's a new installation
			return true;
		}

		// The answer opens the door to making an admin, so it comes from the
		// users themselves, not from a listing of them. A listing is a copy
		// that can be empty, stale or unreadable while user files sit beside
		// it (copied in from a backup, or a table that would not open), and
		// "no users" from a copy must never be believed.
		try {
			$users = $this->index->holdsData($this->collection)
				? $this->index->fetchObjectIdsFromTable($this->collection)
				: $this->index->fetchObjectIdsFromDisk($this->collection);

			return $users === [];
		} catch (\Throwable) {
			// Could not look: assume there are users.
			return false;
		}
	}

	/**
	 * @throws \DomainException when the install already has a user: this makes
	 *                           an admin, so it only ever makes the first one
	 */
	public function createFirstUser(string $email, string $password, string $name = 'Admin'): void
	{
		// The setup wizard reached this on finished installs through an
		// encoded path (`/%73etup/account`), so it must not trust its callers
		// to have checked (security scan, 2026-10-30).
		if (!$this->isNewInstallation()) {
			throw new \DomainException('The first user already exists.');
		}

		// Ensure auth collection exists
		$this->collectionFetcher->fetchOrCreateReserved($this->collection);

		// Create default access groups before creating first user
		$this->accessGroupManager->createDefaultGroups();

		$name = trim($name);

		// The first admin is created by the installer, before anyone can be
		// signed in: the system writes `groups` and `active`.
		$this->actors->runAs(Actor::system(), fn (): ObjectData => $this->objectSaver->saveObject($this->collection, [
			'name'     => $name !== '' ? $name : 'Admin',
			'email'    => $email,
			'password' => $password,
			'active'   => true,
			'image'    => [],
			'groups'   => [UserValidationService::ADMINGROUP],
		]));
	}
}
