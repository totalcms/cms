<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Account\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\OperationResult;

/**
 * Centralized service for short-lived authentication tokens (password reset,
 * email verification, magic links, etc.).
 *
 * Tokens are namespaced by scope so different flows can't collide on the same
 * token string. Each (scope, email, collection) tuple has at most one active
 * token — creating a new one invalidates the previous.
 *
 * Tokens live in the cache layer with TTL, bypass dev-mode, and survive
 * customer-initiated cache clears (via CacheManager::*PasswordResetData).
 */
readonly class AuthTokenService
{
	private LoggerInterface $logger;

	public function __construct(
		private CacheManager $cacheManager,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::AuthToken);
	}

	/**
	 * Generate a cryptographically secure 64-character hex token.
	 */
	public function generateToken(): string
	{
		return bin2hex(random_bytes(32));
	}

	/**
	 * Create a token tied to a user (email + collection) within a scope.
	 * Invalidates any previous token for the same (scope, email, collection).
	 *
	 * `$extra` rides along with the token — the verification flow carries the
	 * site's post-verify redirect this way — and comes back from
	 * validateToken() beside email and collection. It never overrides them.
	 *
	 * @param array<string,scalar> $extra
	 *
	 * @return OperationResult ['token' => string] on success
	 */
	public function createToken(string $scope, string $email, string $collection, int $ttlSeconds, array $extra = []): OperationResult
	{
		$this->invalidatePreviousToken($scope, $email, $collection);

		$token     = $this->generateToken();
		$tokenData = [
			'email'      => $email,
			'collection' => $collection,
			'scope'      => $scope,
			'createdAt'  => time(),
			'expiresAt'  => time() + $ttlSeconds,
		];

		if ($extra !== []) {
			$tokenData['extra'] = $extra;
		}

		$stored = $this->cacheManager->storePasswordResetData(
			$this->tokenKey($scope, $token),
			$tokenData,
			$ttlSeconds,
		);

		if (!$stored) {
			$this->logger->error('Failed to store auth token', [
				'scope'      => $scope,
				'email'      => $email,
				'collection' => $collection,
			]);

			return OperationResult::failure('Unable to create token. Please try again.');
		}

		// Track the latest token per user so a new request invalidates the old one.
		$this->cacheManager->storePasswordResetData(
			$this->latestKey($scope, $email, $collection),
			['token' => $token],
			$ttlSeconds,
		);

		$this->logger->info('Auth token created', [
			'scope'      => $scope,
			'email'      => $email,
			'collection' => $collection,
			'ttl'        => $ttlSeconds,
		]);

		return OperationResult::success('Token created.', ['token' => $token]);
	}

	/**
	 * Validate a token within a scope. Returns email + collection (and any
	 * `$extra` the token was created with) on success. An expired token's
	 * failure still carries that payload, so a caller can route the user to
	 * a fresh link without losing where they were headed.
	 *
	 * @return OperationResult ['email' => string, 'collection' => string, ...extra] on success
	 */
	public function validateToken(string $scope, string $token): OperationResult
	{
		$tokenData = $this->cacheManager->getPasswordResetData($this->tokenKey($scope, $token));

		if ($tokenData === null) {
			$this->logger->warning('Auth token validation failed (not found)', [
				'scope' => $scope,
				'token' => substr($token, 0, 8) . '...',
			]);

			return OperationResult::failure('Invalid or expired token.');
		}

		// Defensive scope check — keys are scoped but a stored token should never
		// carry the wrong scope. If it does, treat as invalid.
		if (isset($tokenData['scope']) && $tokenData['scope'] !== $scope) {
			$this->logger->warning('Auth token scope mismatch', [
				'expected' => $scope,
				'actual'   => $tokenData['scope'],
			]);

			return OperationResult::failure('Invalid or expired token.');
		}

		// Double-check expiry even though cache TTL should handle it.
		if (isset($tokenData['expiresAt']) && $tokenData['expiresAt'] < time()) {
			$this->logger->warning('Auth token expired', [
				'scope'      => $scope,
				'email'      => $tokenData['email'] ?? 'unknown',
				'collection' => $tokenData['collection'] ?? 'unknown',
			]);

			$this->cacheManager->clearPasswordResetData($this->tokenKey($scope, $token));

			return OperationResult::failure('This token has expired. Please request a new one.', null, $this->payload($tokenData));
		}

		return OperationResult::success('Token is valid.', $this->payload($tokenData));
	}

	/**
	 * The live token of a user within a scope, for a flow that has to show
	 * what is waiting (a pending email change) and not only act on a link.
	 * Null when there is none, or when it has expired.
	 *
	 * @return array<string,mixed>|null the token's payload, as validateToken() returns it, plus `token`
	 */
	public function latest(string $scope, string $email, string $collection): ?array
	{
		$latestData = $this->cacheManager->getPasswordResetData($this->latestKey($scope, $email, $collection));
		$token      = is_string($latestData['token'] ?? null) ? $latestData['token'] : '';
		if ($token === '') {
			return null;
		}

		$tokenData = $this->cacheManager->getPasswordResetData($this->tokenKey($scope, $token));
		if ($tokenData === null || (int)($tokenData['expiresAt'] ?? 0) < time()) {
			return null;
		}

		return $this->payload($tokenData) + ['token' => $token];
	}

	/**
	 * What a validated token hands back: email and collection, plus the
	 * token's extras. Email and collection win any key clash.
	 *
	 * @param array<string,mixed> $tokenData
	 *
	 * @return array<string,mixed>
	 */
	private function payload(array $tokenData): array
	{
		$extra = is_array($tokenData['extra'] ?? null) ? $tokenData['extra'] : [];

		return array_merge($extra, [
			'email'      => $tokenData['email'] ?? '',
			'collection' => $tokenData['collection'] ?? '',
		]);
	}

	/**
	 * Invalidate a specific token (single-use semantics).
	 */
	public function invalidateToken(string $scope, string $token): void
	{
		$this->cacheManager->clearPasswordResetData($this->tokenKey($scope, $token));
	}

	/**
	 * Clear the "latest token" pointer for a user — call after consuming a token
	 * to fully clean up.
	 */
	public function invalidateLatest(string $scope, string $email, string $collection): void
	{
		$this->cacheManager->clearPasswordResetData($this->latestKey($scope, $email, $collection));
	}

	/**
	 * Invalidate any previous token for this (scope, email, collection).
	 */
	public function invalidatePreviousToken(string $scope, string $email, string $collection): void
	{
		$latestData = $this->cacheManager->getPasswordResetData($this->latestKey($scope, $email, $collection));

		if ($latestData !== null && isset($latestData['token'])) {
			$oldToken = (string)$latestData['token'];
			$this->cacheManager->clearPasswordResetData($this->tokenKey($scope, $oldToken));

			$this->logger->info('Previous auth token invalidated', [
				'scope'      => $scope,
				'email'      => $email,
				'collection' => $collection,
			]);
		}
	}

	private function tokenKey(string $scope, string $token): string
	{
		return "{$scope}:token:{$token}";
	}

	private function latestKey(string $scope, string $email, string $collection): string
	{
		return "{$scope}:latest:{$email}:{$collection}";
	}
}
