<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Service;

use Odan\Session\SessionInterface;
use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Auth\Exception\ImpersonationException;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Domain\Session\SessionUser;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

/**
 * Lets a super-admin temporarily become another user. Stashes the real
 * identity in SessionKeys::IMPERSONATOR, then swaps the active user via
 * SessionLogin so every access check (which reads AUTH_USER) sees the target.
 */
final readonly class ImpersonationService implements ImpersonationServiceInterface
{
	private LoggerInterface $logger;

	public function __construct(
		private SessionInterface $session,
		private SessionLogin $sessionLogin,
		private UserValidationService $userValidation,
		private ObjectFetcher $objectFetcher,
		private Config $config,
		private RegistrationCollections $registrationCollections,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::Access);
	}

	#[\Override]
	public function isImpersonating(): bool
	{
		return $this->session->has(SessionKeys::IMPERSONATOR);
	}

	/** @return array{userId: string, collection: string}|null */
	#[\Override]
	public function impersonator(): ?array
	{
		$data = $this->session->get(SessionKeys::IMPERSONATOR);

		return (is_array($data) && isset($data['userId'], $data['collection']))
			? ['userId' => (string)$data['userId'], 'collection' => (string)$data['collection']]
			: null;
	}

	#[\Override]
	public function offeredIn(CollectionData $collection): bool
	{
		$actor = $this->actor();

		// A super admin impersonating someone is signed in as that someone,
		// who is never a super admin, so this is false until they stop.
		return $actor instanceof SessionUser
			&& $this->userValidation->isSuperAdmin($actor->id, $actor->collection)
			&& ($collection->id === $this->defaultCollection() || $this->registrationCollections->isEnabledFor($collection));
	}

	#[\Override]
	public function canTarget(string $collection, string $userId, mixed $groups = null): bool
	{
		$actor = $this->actor();
		if ($actor instanceof SessionUser && $actor->id === $userId && $actor->collection === $collection) {
			return false;
		}

		// Super admins exist only in the default auth collection: the same id
		// in another collection is somebody else.
		if ($collection !== $this->defaultCollection()) {
			return true;
		}

		if (is_array($groups)) {
			return !in_array(UserValidationService::ADMINGROUP, $groups, true);
		}

		return !$this->userValidation->isSuperAdmin($userId, $collection);
	}

	#[\Override]
	public function start(string $collection, string $userId): void
	{
		$realUser          = (string)($this->session->get(SessionKeys::AUTH_USER) ?? '');
		$defaultCollection = (string)($this->config->auth['collection'] ?? 'auth');
		$realCollection    = (string)($this->session->get(SessionKeys::AUTH_COLLECTION) ?? $defaultCollection);

		if (!$this->userValidation->isSuperAdmin($realUser, $realCollection)) {
			throw new ImpersonationException('Only super-admins may impersonate.');
		}
		if ($this->isImpersonating()) {
			throw new ImpersonationException('Already impersonating — stop first.');
		}
		if ($collection === $realCollection && $userId === $realUser) {
			throw new ImpersonationException('You cannot impersonate yourself.');
		}
		// Only the operator collection and public-registration (member)
		// collections (config list or the collection's toggle) hold real
		// users. Never swap the session identity into an arbitrary collection
		// (e.g. a blog post id) — the UI hides this, and the server enforces
		// it so a crafted POST cannot produce a nonsensical session.
		if ($collection !== $defaultCollection && !$this->registrationCollections->isEnabled($collection)) {
			throw new ImpersonationException('That collection cannot be impersonated.');
		}
		if (!$this->objectFetcher->existsObject($collection, $userId)) {
			throw new ImpersonationException('That user does not exist.');
		}
		if ($this->userValidation->isSuperAdmin($userId, $collection)) {
			throw new ImpersonationException('You cannot impersonate another super-admin.');
		}

		// Stash BEFORE the swap. establish() regenerates the session id but
		// migrates data, so the key survives.
		$this->session->set(SessionKeys::IMPERSONATOR, ['userId' => $realUser, 'collection' => $realCollection]);
		$this->sessionLogin->establish($userId, $collection, false);

		$this->logger->info('Impersonation started', [
			'actor'            => $realUser,
			'target'           => $userId,
			'targetCollection' => $collection,
		]);
	}

	#[\Override]
	public function stop(): void
	{
		$real = $this->impersonator();
		if ($real === null) {
			return;
		}

		$this->sessionLogin->establish($real['userId'], $real['collection'], false);
		$this->session->delete(SessionKeys::IMPERSONATOR);

		$this->logger->info('Impersonation stopped', ['actor' => $real['userId']]);
	}

	/** Whoever is signed in, with a session that names no collection read as the default one. */
	private function actor(): ?SessionUser
	{
		$user = SessionUser::fromSession($this->session);
		if (!$user instanceof SessionUser || $user->collection !== '') {
			return $user;
		}

		return new SessionUser($user->id, $this->defaultCollection());
	}

	private function defaultCollection(): string
	{
		return (string)($this->config->auth['collection'] ?? 'auth');
	}
}
