<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Account\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Auth\Account\Exception\EmailChangeRefused;
use TotalCMS\Domain\Auth\Account\Repository\PendingEmailChanges;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Auth\Login\Service\UserValidationService;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Exception\UniqueValueException;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Security\RateLimit\RateLimiter;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;

/**
 * A member's change of their own email on a collection with Require Email
 * Verification: asked for here, confirmed from the new mailbox, and only
 * then written to the user record.
 *
 * Until then the stored address stays the live one, for login and for a
 * password reset alike, so a typo locks nobody out. Which writes are held is
 * decided by {@see EmailChangeHold}; what is waiting is kept by
 * {@see PendingEmailChanges}.
 *
 * Two mails per request ({@see AuthMailer}): the confirm link to the new
 * address, and a notice with a cancel link to the current one, so the owner
 * of an account learns of a change they did not ask for.
 */
readonly class EmailChangeService
{
	/** The same address asked for again within this many seconds sends nothing more. */
	public const int RESEND_AFTER = 300;

	/** Window of the per-member limit on requests, in seconds. The limit is `auth.mailRatePerIp`. */
	private const int RATE_WINDOW = 900;

	private LoggerInterface $logger;

	/**
	 * @SuppressWarnings("PHPMD.ExcessiveParameterList") one collaborator per
	 * step of the flow: pending store, lookup, write, mail, limits.
	 */
	public function __construct(
		private PendingEmailChanges $pending,
		private UserValidationService $userValidator,
		private ObjectFetcher $objectFetcher,
		private ObjectUpdater $objectUpdater,
		private ActorContext $actors,
		private AuthMailer $mailer,
		private PasswordResetService $passwordResets,
		private RateLimiter $limiter,
		private Config $config,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::EmailVerification);
	}

	/**
	 * Start the change: remember the new address and send both mails. A new
	 * request replaces an older one. The same address asked for again within
	 * {@see RESEND_AFTER} is already on its way and sends nothing; after
	 * that both mails go out again, with new links.
	 *
	 * @param string $redirect where the confirm link lands, already same-origin; '' for the login page
	 *
	 * @throws EmailChangeRefused   for an address that is not one, and past the member's limit
	 * @throws UniqueValueException when another user of the collection has the address
	 */
	public function request(string $collection, string $userId, string $currentEmail, string $newEmail, string $name = '', string $redirect = ''): void
	{
		if (filter_var($newEmail, FILTER_VALIDATE_EMAIL) === false) {
			throw EmailChangeRefused::invalidAddress();
		}

		// The same refusal a direct save of the address gives.
		$holder = $this->userValidator->findUserByEmail($newEmail, $collection);
		if ($holder instanceof ObjectData && $holder->id !== $userId) {
			throw new UniqueValueException('Email', $newEmail);
		}

		// A second save of the same address soon after the first sends
		// nothing: the links already mailed stay the live ones.
		$waiting = $this->pending->find($collection, $currentEmail);
		if ($waiting !== null && self::same($waiting['email'], $newEmail) && time() - $waiting['requestedAt'] < self::RESEND_AFTER) {
			return;
		}

		// The new address is any address the member types: without a limit an
		// account is a way to send this site's mail to strangers.
		$limit = (int)($this->config->auth['mailRatePerIp'] ?? 5);
		if (!$this->limiter->attempt('auth-email-change', $collection . ':' . $userId, $limit, self::RATE_WINDOW)->allowed) {
			$this->logger->warning('Email change rate limited', ['collection' => $collection, 'userId' => $userId]);

			throw EmailChangeRefused::tooMany();
		}

		$tokens = $this->pending->open($collection, $userId, $currentEmail, $newEmail, $redirect);
		if ($tokens === null) {
			throw EmailChangeRefused::notStored();
		}

		// Both, every time: new links replace the old ones, so a notice sent
		// earlier no longer cancels anything.
		$this->send($this->mailer->sendEmailChangeConfirm($newEmail, $tokens['confirm'], $collection, $name, $currentEmail), 'confirm', $collection, $userId);
		$this->send($this->mailer->sendEmailChangeNotice($currentEmail, $tokens['cancel'], $collection, $name, $newEmail), 'notice', $collection, $userId);

		$this->logger->info('Email change requested', ['collection' => $collection, 'userId' => $userId]);
	}

	/**
	 * Make the new address the live one, on the strength of a confirm link.
	 *
	 * Refused when the link is spent, replaced or expired, when the stored
	 * address is no longer the one the request was made from (an admin set
	 * another in between), and when another user took the address meanwhile.
	 *
	 * Sessions stay as they are: they hold the user id, not the address. A
	 * password reset link sent to the old address is ended.
	 *
	 * @return OperationResult data: `collection` and `redirect` whenever the
	 *                         link could be read; on failure `reason` is
	 *                         `taken` when the address is in use
	 */
	public function confirm(string $token): OperationResult
	{
		$link = $this->pending->fromConfirmToken($token);
		if (!$link->success) {
			return OperationResult::failure($link->message);
		}

		$collection   = (string)$link->data['collection'];
		$userId       = (string)$link->data['userId'];
		$currentEmail = (string)$link->data['currentEmail'];
		$newEmail     = (string)$link->data['email'];
		$where        = ['collection' => $collection, 'redirect' => (string)$link->data['redirect']];

		$user = $this->member($collection, $userId);
		if ($user === null || !self::same((string)($user['email'] ?? ''), $currentEmail)) {
			$this->pending->drop($collection, $currentEmail);
			$this->logger->warning('Email change link no longer matches the account', ['collection' => $collection, 'userId' => $userId]);

			return OperationResult::failure('This link is no longer valid.', null, $where);
		}

		$user['email'] = $newEmail;

		try {
			// The confirm link is the authority here, not the caller, who may
			// not be signed in at all.
			$this->actors->runAs(Actor::system(), fn (): ObjectData => $this->objectUpdater->updateObject($collection, $userId, $user));
		} catch (UniqueValueException) {
			$this->pending->drop($collection, $currentEmail);

			return OperationResult::failure('That email address is now used by another account.', null, $where + ['reason' => 'taken']);
		} catch (\Exception $e) {
			$this->logger->error('Failed to change email', ['collection' => $collection, 'userId' => $userId, 'error' => $e->getMessage()]);

			return OperationResult::failure('Failed to change the email address. Please try again.', null, $where);
		}

		$this->pending->drop($collection, $currentEmail);
		$this->passwordResets->forget($currentEmail, $collection);

		$this->logger->info('Email changed after confirmation', ['collection' => $collection, 'userId' => $userId]);

		return OperationResult::success('Your email address has been changed.', $where + ['email' => $newEmail]);
	}

	/**
	 * Cancel the pending change a cancel link (from the notice to the current
	 * address) stands for.
	 *
	 * @return OperationResult data: `collection` on success
	 */
	public function cancelByToken(string $token): OperationResult
	{
		$link = $this->pending->fromCancelToken($token);
		if (!$link->success) {
			return OperationResult::failure($link->message);
		}

		$collection = (string)$link->data['collection'];
		$this->pending->drop($collection, (string)$link->data['currentEmail']);

		$this->logger->info('Email change canceled from the notice', ['collection' => $collection]);

		return OperationResult::success('The email change has been canceled.', ['collection' => $collection]);
	}

	/**
	 * Whether two addresses are the same one. Without case, as the login
	 * lookup compares them.
	 */
	public static function same(string $one, string $other): bool
	{
		return mb_strtolower(trim($one)) === mb_strtolower(trim($other));
	}

	/**
	 * The stored user, passwords included (the write puts the whole record back).
	 *
	 * @return array<string,mixed>|null
	 */
	private function member(string $collection, string $userId): ?array
	{
		if ($collection === '' || $userId === '' || !$this->objectFetcher->existsObject($collection, $userId)) {
			return null;
		}

		return $this->objectFetcher->fetchObjectFresh($collection, $userId)->toArray();
	}

	/** A mail that did not go out is logged; the request stands, and asking again later resends it. */
	private function send(OperationResult $sent, string $mail, string $collection, string $userId): void
	{
		if (!$sent->success) {
			$this->logger->error('Email change mail not sent', ['mail' => $mail, 'collection' => $collection, 'userId' => $userId, 'error' => $sent->message]);
		}
	}
}
