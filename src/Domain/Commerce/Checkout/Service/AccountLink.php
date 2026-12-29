<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Checkout\Service;

use TotalCMS\Domain\Auth\Account\Service\PasswordResetService;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Security\SignedToken;
use TotalCMS\Support\Config;

/**
 * The link a guest buyer is mailed to set the password of the account
 * their order made ({@see GuestAccounts}).
 *
 * The link is signed with the site's key and good for thirty days, so it
 * still works when the email is opened days later, and it needs nothing
 * kept in a cache that a restart would empty. It names the account and
 * carries a fingerprint of the account's password and email as they were
 * when the account was made. Once either changes, by this link or by
 * "Forgot password", the link is dead.
 *
 * Opening it sets nothing. It hands the visitor on to the site's own reset
 * password page with a reset token made that minute, so the form, its
 * rules and a site's own reset page are the ones every password change uses.
 */
final readonly class AccountLink
{
	private const string PURPOSE = 'commerce-account';

	public const int THIRTY_DAYS = 2592000;

	/** Where an order keeps the fingerprint of the account it made. */
	public const string MADE = 'accountMade';

	public function __construct(
		private SignedToken $tokens,
		private ObjectFetcher $objects,
		private PasswordResetService $resets,
		private Config $config,
	) {
	}

	/**
	 * The fingerprint of an account's password and email as stored now.
	 * '' when there is no such account.
	 */
	public function fingerprintOf(string $collection, string $id): string
	{
		$account = $this->account($collection, $id);

		return $account === null ? '' : $this->fingerprint($account);
	}

	/**
	 * The address where the buyer of $order sets the password of the account
	 * the order made. '' for any other order, and once the account has a
	 * password of its owner's choosing.
	 */
	public function url(OrderData $order): string
	{
		$made = $order->flags()[self::MADE] ?? null;
		if (!is_string($made) || $made === '' || $order->customerId() === '') {
			return '';
		}
		if (!hash_equals($made, $this->fingerprintOf($order->customerCollection(), $order->customerId()))) {
			return '';
		}

		try {
			$token = $this->tokens->sign(self::PURPOSE, ['c' => $order->customerCollection(), 'id' => $order->customerId(), 'h' => $made], time() + self::THIRTY_DAYS);
		} catch (\RuntimeException) {
			// A site with no key cannot sign anything; the email then points at "Forgot password".
			return '';
		}

		return rtrim($this->config->url, '/') . rtrim($this->config->api, '/') . '/commerce/account/' . rawurlencode($token);
	}

	/**
	 * A reset token for the account a link names, for the reset password
	 * page. Null when the link is not one of this site's, has run out, or
	 * its account has changed its password or email since, or is switched off.
	 */
	public function open(string $token): ?string
	{
		$payload = $token === '' ? null : $this->tokens->verify(self::PURPOSE, $token);
		if ($payload === null || !is_string($payload['c'] ?? null) || !is_string($payload['id'] ?? null) || !is_string($payload['h'] ?? null)) {
			return null;
		}

		$account = $this->account($payload['c'], $payload['id']);
		if ($account === null || ($account['active'] ?? false) !== true || !hash_equals($this->fingerprint($account), $payload['h'])) {
			return null;
		}

		$reset = $this->resets->createResetToken((string)$account['email'], $payload['c']);
		$made  = $reset->data['token'] ?? null;

		return $reset->success && is_string($made) && $made !== '' ? $made : null;
	}

	/** @return array<string,mixed>|null the account as stored, or null when it is not there or has no email */
	private function account(string $collection, string $id): ?array
	{
		if ($collection === '' || $id === '') {
			return null;
		}

		try {
			$account = $this->objects->fetchObjectFresh($collection, $id)->toArray();
		} catch (\Throwable) {
			return null;
		}

		return is_string($account['email'] ?? null) && $account['email'] !== '' ? $account : null;
	}

	/** @param array<string,mixed> $account */
	private function fingerprint(array $account): string
	{
		$password = is_string($account['password'] ?? null) ? $account['password'] : '';
		$email    = is_string($account['email'] ?? null) ? mb_strtolower(trim($account['email'])) : '';

		return substr(hash('sha256', $password . '|' . $email), 0, 32);
	}
}
