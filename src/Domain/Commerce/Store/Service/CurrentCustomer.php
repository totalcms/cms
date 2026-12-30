<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Store\Service;

use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Support\Config;

/**
 * Who the store's customer is in the request in hand.
 *
 * A customer is someone signed in to the collection Settings → Commerce
 * names for customer accounts. Anyone else is a guest to the store: a
 * visitor, and also an admin signed in to the site's own users.
 */
final readonly class CurrentCustomer
{
	public function __construct(
		private CommerceSettings $settings,
		private ActorContext $actors,
		private Config $config,
		private ObjectFetcher $objects,
	) {
	}

	/** @return array{collection: string, id: string}|null null for a guest */
	public function get(): ?array
	{
		$customers = $this->settings->customerCollection();
		$actor     = $this->actors->current();
		if ($customers === '' || $actor->userId === '') {
			return null;
		}

		$default    = $this->config->auth['collection'] ?? 'auth';
		$collection = $actor->authCollection !== '' ? $actor->authCollection : (is_string($default) ? $default : 'auth');

		return $collection === $customers ? ['collection' => $collection, 'id' => $actor->userId] : null;
	}

	/**
	 * The email of the customer's account, for a form to start with. ''
	 * for a guest, and for an account that cannot be read or has none.
	 */
	public function email(): string
	{
		$customer = $this->get();
		if ($customer === null) {
			return '';
		}

		try {
			$email = $this->objects->fetchObject($customer['collection'], $customer['id'])->toArray()['email'] ?? null;
		} catch (\Throwable) {
			return '';
		}

		return is_string($email) ? $email : '';
	}
}
