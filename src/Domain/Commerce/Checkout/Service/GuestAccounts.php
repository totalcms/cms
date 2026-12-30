<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Checkout\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Auth\Account\Service\RegistrationCollections;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Index\Service\IndexSearcher;
use TotalCMS\Domain\JobQueue\Service\JobQueuer;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

/**
 * Puts a guest's paid order in an account, when Settings → Commerce →
 * Create an Account for Guest Buyers is on.
 *
 * It happens when the order is paid, not when checkout starts: a checkout
 * nobody finishes makes no account, and nobody can fill a site with
 * accounts, or mail strangers, by starting checkouts. It runs as one of the
 * steps of a paid order, before the receipt is queued and before the
 * `order.paid` listeners are told, so both see whose order it is.
 *
 * Whose account, by the order's email (case and surrounding spaces ignored):
 *
 *  - No account has it: one is made, with the groups a public registration
 *    to that collection gives and a password nobody knows. The buyer is
 *    mailed a link to set their own ({@see AccountLink}). Until they do,
 *    nobody can sign in; "Forgot password" works too, since it also goes
 *    to the mailbox.
 *  - One active account has it: the order goes in that account. Nobody is
 *    signed in by it.
 *  - The account is not active (its email was never confirmed, or staff
 *    switched it off), or more than one account has the address: the order
 *    stays a guest order. Somebody can register another person's address
 *    and never confirm it; that account must not receive what the person
 *    then buys.
 *
 * The account is active from the start, on a collection that requires email
 * verification too: the only ways into it are links sent to its address,
 * which is what verification proves.
 *
 * If anything here fails, the order stays a guest order and is still
 * fulfilled: the buyer has the signed link in their receipt.
 */
final readonly class GuestAccounts
{
	private LoggerInterface $logger;

	public function __construct(
		private CommerceSettings $settings,
		private IndexSearcher $searcher,
		private ObjectFetcher $objects,
		private ObjectSaver $saver,
		private RegistrationCollections $registrations,
		private AccountLink $links,
		private JobQueuer $jobs,
		private FileLock $lock,
		private ActorContext $actors,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::Commerce);
	}

	/**
	 * The paid order with its account on it, or null when it keeps the owner
	 * it has: it has a customer already, it is a renewal, the setting is
	 * off, or the address belongs to an account that must not receive it.
	 *
	 * Called with the order locked, so it must not lock the order itself.
	 */
	public function claim(OrderData $order): ?OrderData
	{
		$email = trim($order->email());
		if ($order->customerId() !== '' || $order->isRenewal() || $email === '' || !$this->settings->guestAccounts()) {
			return null;
		}

		$collection = $this->settings->customerCollection();

		try {
			// One at a time for an address: two orders paid at once must not make two accounts.
			$account = $this->lock->withLock(
				'commerce-accounts/' . hash('sha256', $collection . '|' . mb_strtolower($email)),
				fn (): ?array => $this->accountFor($collection, $email, $order),
			);
		} catch (\Throwable $e) {
			$this->logger->error('A guest order could not be given an account, and stays a guest order', ['orderId' => $order->id(), 'number' => $order->number(), 'collection' => $collection, 'error' => $e->getMessage()]);

			return null;
		}
		if ($account === null) {
			return null;
		}

		$changes = ['customerCollection' => $collection, 'customerId' => $account['id']];
		if ($account['made'] !== '') {
			$changes['flags'] = [AccountLink::MADE => $account['made']] + $order->flags();
			$this->welcome($order);
		}

		return $order->with($changes);
	}

	/**
	 * The account the order goes in: the active one that has its email, or a
	 * new one.
	 *
	 * @return array{id: string, made: string}|null `made` is the new account's fingerprint, '' for one that was there; null leaves the order a guest order
	 */
	private function accountFor(string $collection, string $email, OrderData $order): ?array
	{
		$matches = $this->searcher->findByPropertyExact($collection, 'email', $email);
		if ($matches->count() > 1) {
			$this->logger->warning('More than one account has a guest buyer\'s email, so the order stays a guest order', ['orderId' => $order->id(), 'collection' => $collection]);

			return null;
		}

		$found = $matches->first();
		if (is_array($found)) {
			$id      = is_string($found['id'] ?? null) ? $found['id'] : '';
			$account = $id === '' ? [] : $this->objects->fetchObjectFresh($collection, $id)->toArray();

			return ($account['active'] ?? false) === true ? ['id' => $id, 'made' => ''] : null;
		}

		// The site makes the account, whoever is paying.
		$account = $this->actors->runAs(Actor::system(), fn (): ObjectData => $this->saver->saveObject($collection, [
			'email'    => $email,
			'name'     => $this->nameOn($order),
			// Nobody knows it, so nobody signs in until the buyer sets their own.
			'password' => bin2hex(random_bytes(32)),
			'active'   => true,
			'groups'   => $this->registrations->groupsFor($collection),
		]));
		$this->logger->info('An account was made for a guest buyer', ['orderId' => $order->id(), 'collection' => $collection, 'account' => $account->id]);

		return ['id' => $account->id, 'made' => $this->links->fingerprintOf($collection, $account->id)];
	}

	/** The buyer's name as the order has it: who it was billed to, else who it ships to. */
	private function nameOn(OrderData $order): string
	{
		foreach ([$order->billingAddress(), $order->shippingAddress()] as $address) {
			$name = $address['name'] ?? '';
			if (is_string($name) && trim($name) !== '') {
				return trim($name);
			}
		}

		return '';
	}

	/**
	 * Queue the email that tells the buyer about their account. Its `data`
	 * is the order, as for a receipt, so only the order that made the
	 * account can produce the link ({@see AccountLink::url()}). Never
	 * throws: without the email the buyer still has "Forgot password".
	 */
	private function welcome(OrderData $order): void
	{
		$mailer = $this->settings->accountMailer();
		if ($mailer === '') {
			return;
		}

		try {
			$this->jobs->queueEmail(['mailerId' => $mailer, 'collection' => $this->settings->collection('orders'), 'objectId' => $order->id(), 'locale' => $order->locale()]);
		} catch (\Throwable $e) {
			$this->logger->warning('The new account email could not be queued', ['orderId' => $order->id(), 'error' => $e->getMessage()]);
		}
	}
}
