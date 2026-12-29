<?php

namespace TotalCMS\Domain\Auth\Login\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Auth\Login\Exception\AccountNotActiveException;
use TotalCMS\Domain\Auth\Login\Exception\InvalidCredentialsException;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Payload\UserEventPayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

class LoginService
{
	private readonly LoggerInterface $logger;
	private string $account = '';

	public function __construct(
		private readonly UserValidationService $validator,
		private readonly LastLoginUpdateService $updateService,
		private readonly FirstLoginChecker $firstLoginChecker,
		private readonly LoggerFactory $loggerFactory,
		private readonly Config $config,
		private readonly EventDispatcher $eventDispatcher,
	) {
		$this->logger = $this->loggerFactory->channelLogger(LogChannel::Login);
	}

	/**
	 * Authenticate a user against the configured auth collection. The first
	 * argument is whatever the user typed into the login form's identifier
	 * field — an email address, a user ID, or either, per the `auth.loginWith`
	 * config. UserValidationService::validateUser() dispatches between the
	 * two lookup strategies transparently.
	 *
	 * With $fallbackToDefault, an identifier that matches no user in
	 * $collection is looked up in the default collection instead (any user,
	 * not only super admins), and the user returned is marked with
	 * `_authenticated_collection`. Used for the OAuth login page, so staff can
	 * connect an AI client from the members' login. A miss in both still
	 * costs one password hash.
	 *
	 * @return array<string,mixed>
	 */
	public function authenticate(string $idOrEmail, string $password, string $collection = '', bool $fallbackToDefault = false): array
	{
		if ($this->firstLoginChecker->isNewInstallation()) {
			$this->logger->info('First login detected, creating first user');
			$this->firstLoginChecker->createFirstUser($idOrEmail, $password);
			// for first login, force the user to login to the default auth collection
			$collection = $this->config->auth['collection'];
		}

		$defaultCollection = $this->config->auth['collection'];

		// SuperAdmin Authentication: Check if this user is a SuperAdmin in the default collection
		// If they are, authenticate them against the default collection regardless of the requested collection
		if ($collection !== $defaultCollection) {
			$superAdminUser = $this->tryAuthenticateSuperAdmin($idOrEmail, $password);
			if ($superAdminUser !== null) {
				return $superAdminUser;
			}
		}

		if ($collection === '') {
			$collection = $defaultCollection;
		}

		// Normal authentication flow for the requested collection
		try {
			$user = $this->findUser($idOrEmail, $collection, $fallbackToDefault ? $defaultCollection : '');
			if (isset($user['_authenticated_collection'])) {
				$collection = (string)$user['_authenticated_collection'];
			}
		} catch (\Exception $e) {
			$this->spendHashTime($password);
			$this->logger->error("$collection: login failed, " . $e->getMessage());
			throw new InvalidCredentialsException();
		}
		$userId = $user['id'];

		$this->account = "$collection/$userId";

		if (!password_verify($password, (string)$user['password'])) {
			$this->logger->error("{$this->account}: Invalid password");
			throw new InvalidCredentialsException();
		}

		// Account state is checked only once the password is verified: these
		// errors name the account, so they must not be reachable by someone
		// who merely knows (or is guessing) an identifier.
		$this->testUserActive($user);
		$this->testUserExpiration($user);
		$this->testUserMaxLoginCount($user);

		// Update the last login date of the user
		$this->updateService->updateLoginDate($collection, $user['id']);

		$this->logger->info("User {$this->account} logged in");

		$this->eventDispatcher->dispatch(CoreEvent::USER_LOGIN, new UserEventPayload($user['id'] ?? $this->account, $collection));

		return $user;
	}

	/**
	 * The user $idOrEmail names in $collection, else in $fallback (marked with
	 * `_authenticated_collection`). Throws when neither has one.
	 *
	 * @return array<string,mixed>
	 */
	private function findUser(string $idOrEmail, string $collection, string $fallback): array
	{
		try {
			return $this->validator->validateUser($idOrEmail, $collection);
		} catch (\Exception $e) {
			if ($fallback === '' || $fallback === $collection) {
				throw $e;
			}
		}

		$user                              = $this->validator->validateUser($idOrEmail, $fallback);
		$user['_authenticated_collection'] = $fallback;

		return $user;
	}

	/**
	 * Try to authenticate a user as SuperAdmin against the default collection.
	 *
	 * @return array<string,mixed>|null User data if SuperAdmin authentication succeeds, null otherwise
	 */
	private function tryAuthenticateSuperAdmin(string $idOrEmail, string $password): ?array
	{
		try {
			$defaultCollection = $this->config->auth['collection'];

			// Try to find and validate the user in the default collection
			$user   = $this->validator->validateUser($idOrEmail, $defaultCollection);
			$userId = $user['id'];

			// Check if this user is a SuperAdmin
			if (!$this->validator->isSuperAdmin($userId)) {
				return null; // Not a SuperAdmin
			}

			// Set account for logging
			$this->account = "$defaultCollection/$userId";

			// Run all the standard validation tests
			$this->testUserActive($user);
			$this->testUserExpiration($user);
			$this->testUserMaxLoginCount($user);

			// Verify password
			if (!password_verify($password, (string)$user['password'])) {
				return null; // Invalid password - fall back to normal auth
			}

			// Update the last login date
			$this->updateService->updateLoginDate($defaultCollection, $user['id']);

			$this->logger->info("SuperAdmin {$this->account} logged in via cross-collection authentication");

			// Mark this user data to indicate it was authenticated as SuperAdmin from default collection
			$user['_authenticated_collection'] = $defaultCollection;

			return $user;
		} catch (\Throwable) {
			// If any step fails, return null to fall back to normal authentication
			return null;
		}
	}

	/** @param array<string,mixed> $user */
	private function testUserActive(array $user): void
	{
		if (!isset($user['active']) || !$user['active']) {
			$error = "User account {$this->account} is not active";
			$this->logger->error($error);
			throw new AccountNotActiveException($error);
		}
	}

	/** @param array<string,mixed> $user */
	private function testUserExpiration(array $user): void
	{
		if (
			isset($user['expiration'])
			&& !empty($user['expiration'])
			&& strtotime((string)$user['expiration']) < time()
		) {
			$error = "User account {$this->account} has expired";
			$this->logger->error($error);
			throw new \Exception($error);
		}
	}

	/** @param array<string,mixed> $user */
	private function testUserMaxLoginCount(array $user): void
	{
		if (
			isset($user['maxLoginCount'], $user['loginCount'])
			&& $user['maxLoginCount'] > 0
			&& $user['loginCount'] >= $user['maxLoginCount']
		) {
			$error = "User account {$this->account} has reached the maximum login count";
			$this->logger->error($error);
			throw new \Exception($error);
		}
	}

	/**
	 * Hash the password and throw the hash away: the time it takes is the
	 * point. A miss then costs about what a wrong password does, so response
	 * time doesn't say which one it was.
	 */
	private function spendHashTime(string $password): void
	{
		$discarded = password_hash($password, PASSWORD_DEFAULT);
		unset($discarded);
	}
}
