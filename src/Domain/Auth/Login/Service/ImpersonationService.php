<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Login\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Auth\Account\Service\RegistrationCollections;
use TotalCMS\Domain\Auth\Login\Exception\ImpersonationException;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Domain\Session\SessionUser;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

/**
 * Lets a super-admin temporarily become another user. Stashes the real
 * identity in SessionKeys::IMPERSONATOR, then swaps the active user via
 * SessionLogin so every access check (which reads AUTH_USER) sees the target.
 *
 * With sign-in switched off (`auth.enable` false) the admin is open and
 * nobody is signed in, so whoever uses it may impersonate: the stashed
 * identity is then "nobody", and stopping signs the session out again.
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
		// Asked first: with sign-in off the impersonated session would pass
		// mayImpersonate() again, and nesting is refused.
		return !$this->isImpersonating()
			&& $this->mayImpersonate()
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

		if (!$this->mayImpersonate()) {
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

		// Nobody was signed in when it started (sign-in is off): back to nobody.
		if ($real['userId'] === '') {
			$this->sessionLogin->forget();
		} else {
			$this->sessionLogin->establish($real['userId'], $real['collection'], false);
		}
		$this->session->delete(SessionKeys::IMPERSONATOR);

		$this->logger->info('Impersonation stopped', ['actor' => $real['userId']]);
	}

	/**
	 * Whether whoever is using the admin may become another user: a signed-in
	 * super admin. With sign-in switched off the admin is open to everyone who
	 * reaches it, so there is nothing to hold back, except on a demo, where
	 * the visitor is a stranger and nothing may change.
	 */
	private function mayImpersonate(): bool
	{
		if (!$this->config->authEnabled()) {
			return !$this->config->demoEnabled();
		}

		$actor = $this->actor();

		return $actor instanceof SessionUser && $this->userValidation->isSuperAdmin($actor->id, $actor->collection);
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
