<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Account\Repository;

use TotalCMS\Domain\Auth\Account\Service\AuthTokenService;
use TotalCMS\Domain\Auth\Account\Service\EmailChangeHold;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;

/**
 * The email changes that wait to be confirmed. A member of a collection with
 * Require Email Verification asked for a new address ({@see EmailChangeHold});
 * until its mailbox confirms it, the address lives here and the stored one
 * stays the live one.
 *
 * Nothing is written to the user record. A pending change is a pair of
 * {@see AuthTokenService} tokens, both kept under the member's CURRENT
 * address:
 *
 *   - `email-change`: the confirm link, mailed to the new address. It carries
 *     the user id, the new address and the page to return to.
 *   - `email-change-cancel`: the cancel link, mailed to the current address.
 *     A second scope so the current mailbox never holds a token that
 *     confirms: confirming must prove the NEW mailbox.
 *
 * One pending change per member: a new request replaces the older one, as
 * the token service keeps one live token per (scope, email, collection). It
 * expires with `auth.verificationTokenExpiry`, like a registration link.
 *
 * Tokens only, no mail and no object writes, so the Twig adapter can ask
 * what is pending without pulling in the mailer.
 */
final readonly class PendingEmailChanges
{
	private const string CONFIRM = 'email-change';
	private const string CANCEL  = 'email-change-cancel';

	public function __construct(
		private AuthTokenService $tokens,
		private Config $config,
	) {
	}

	/**
	 * Start (or restart) the pending change of a member.
	 *
	 * @param string $redirect where the confirm link lands, already same-origin; '' for the login page
	 *
	 * @return array{confirm: string, cancel: string}|null the two tokens, or null when they could not be stored
	 */
	public function open(string $collection, string $userId, string $currentEmail, string $newEmail, string $redirect): ?array
	{
		$ttl     = $this->expiryMinutes() * 60;
		$confirm = $this->tokens->createToken(self::CONFIRM, $currentEmail, $collection, $ttl, [
			'userId'      => $userId,
			'newEmail'    => $newEmail,
			'requestedAt' => time(),
			'redirect'    => $redirect,
		]);
		$cancel = $this->tokens->createToken(self::CANCEL, $currentEmail, $collection, $ttl, ['newEmail' => $newEmail]);

		if (!$confirm->success || !$cancel->success) {
			$this->drop($collection, $currentEmail);

			return null;
		}

		return ['confirm' => (string)$confirm->data['token'], 'cancel' => (string)$cancel->data['token']];
	}

	/**
	 * The change waiting for the member whose stored address is $currentEmail.
	 *
	 * @return array{email: string, userId: string, requestedAt: int, redirect: string}|null
	 */
	public function find(string $collection, string $currentEmail): ?array
	{
		if ($collection === '' || $currentEmail === '') {
			return null;
		}

		$live = $this->tokens->latest(self::CONFIRM, $currentEmail, $collection);

		return $live === null ? null : $this->change($live);
	}

	/**
	 * Forget the pending change: both links stop working. True when there
	 * was one.
	 */
	public function drop(string $collection, string $currentEmail): bool
	{
		$had = $this->tokens->latest(self::CONFIRM, $currentEmail, $collection) !== null;

		foreach ([self::CONFIRM, self::CANCEL] as $scope) {
			$this->tokens->invalidatePreviousToken($scope, $currentEmail, $collection);
			$this->tokens->invalidateLatest($scope, $currentEmail, $collection);
		}

		return $had;
	}

	/**
	 * What a confirm link stands for.
	 *
	 * @return OperationResult on success: collection, currentEmail, and the keys of {@see find()}
	 */
	public function fromConfirmToken(string $token): OperationResult
	{
		return $this->read(self::CONFIRM, $token);
	}

	/**
	 * What a cancel link stands for.
	 *
	 * @return OperationResult on success: collection, currentEmail, email (the new address)
	 */
	public function fromCancelToken(string $token): OperationResult
	{
		return $this->read(self::CANCEL, $token);
	}

	/** Minutes a pending change waits: the life of a verification link. */
	public function expiryMinutes(): int
	{
		return (int)($this->config->auth['verificationTokenExpiry'] ?? 1440);
	}

	private function read(string $scope, string $token): OperationResult
	{
		$validation = $token === '' ? OperationResult::failure('Invalid or expired token.') : $this->tokens->validateToken($scope, $token);
		if (!$validation->success) {
			return OperationResult::failure($validation->message);
		}

		$data = $validation->data;

		return OperationResult::success('Token is valid.', [
			'collection'   => (string)($data['collection'] ?? ''),
			'currentEmail' => (string)($data['email'] ?? ''),
		] + $this->change($data));
	}

	/**
	 * @param array<string,mixed> $payload a token payload
	 *
	 * @return array{email: string, userId: string, requestedAt: int, redirect: string}
	 */
	private function change(array $payload): array
	{
		return [
			'email'       => (string)($payload['newEmail'] ?? ''),
			'userId'      => (string)($payload['userId'] ?? ''),
			'requestedAt' => (int)($payload['requestedAt'] ?? 0),
			'redirect'    => (string)($payload['redirect'] ?? ''),
		];
	}
}
