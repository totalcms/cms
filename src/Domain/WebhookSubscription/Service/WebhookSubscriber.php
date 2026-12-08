<?php

declare(strict_types=1);

namespace TotalCMS\Domain\WebhookSubscription\Service;

use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Service\ApiKeyPermissionChecker;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Commerce\Service\CommerceSettings;
use TotalCMS\Domain\WebhookSubscription\Data\WebhookSubscriptionData;
use TotalCMS\Domain\WebhookSubscription\Repository\WebhookSubscriptionRepository;

/**
 * Registers, lists and removes webhooks.
 *
 * A webhook sends whole objects to its URL, so an API key may only register
 * one for collections it can read, and only sees and removes its own. An
 * admin (no key) is held to neither.
 *
 * A webhook that names no collections sends from wherever its events come
 * from. A store event comes from one collection (an order from the orders
 * collection), so the key needs that one; an object or import event can come
 * from any, so the key needs them all.
 */
readonly class WebhookSubscriber
{
	/** How many webhooks one site keeps. */
	public const int MAX_WEBHOOKS = 100;

	private const int MAX_URL_LENGTH = 2000;

	private const int MAX_NAME_LENGTH = 100;

	/** The kind of store record each family of store events is about. */
	private const array STORE_ROLES = ['order' => 'orders', 'subscription' => 'subscriptions', 'stock' => 'products'];

	public function __construct(
		private WebhookSubscriptionRepository $webhooks,
		private CollectionFetcher $collections,
		private ApiKeyPermissionChecker $permissions,
		private CommerceSettings $store,
	) {
	}

	/**
	 * @param array<mixed> $input url, events, and optional name, collections and instant
	 *
	 * @throws \InvalidArgumentException when the input is not a webhook this site can keep
	 * @throws \DomainException          when the key cannot read what the webhook would send
	 */
	public function subscribe(array $input, ?ApiKeyData $apiKey): WebhookSubscriptionData
	{
		$url     = trim(is_string($input['url'] ?? null) ? $input['url'] : '');
		$name    = trim(is_string($input['name'] ?? null) ? $input['name'] : '');
		$events  = array_values(array_unique(array_filter((array)($input['events'] ?? []), is_string(...))));
		$watched = array_values(array_unique(array_filter(
			array_map(static fn (mixed $id): string => is_string($id) ? trim($id) : '', (array)($input['collections'] ?? [])),
			static fn (string $id): bool => $id !== '',
		)));

		$this->assertUrl($url);
		if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
			throw new \InvalidArgumentException('name must be ' . self::MAX_NAME_LENGTH . ' characters or fewer');
		}
		if ($events === [] || array_diff($events, WebhookSubscriptionData::EVENTS) !== []) {
			throw new \InvalidArgumentException('events must list one or more of: ' . implode(', ', WebhookSubscriptionData::EVENTS));
		}
		foreach ($watched as $collection) {
			if (!$this->collections->collectionExists($collection)) {
				throw new \InvalidArgumentException("Collection '{$collection}' does not exist");
			}
		}
		if ($apiKey instanceof ApiKeyData) {
			$this->assertCanRead($apiKey, $this->sources($events, $watched));
		}
		if (count($this->webhooks->getAll()) >= self::MAX_WEBHOOKS) {
			throw new \InvalidArgumentException('This site already has ' . self::MAX_WEBHOOKS . ' webhooks. Remove one first.');
		}

		$webhook = new WebhookSubscriptionData([
			'id'          => 'wh_' . bin2hex(random_bytes(8)),
			'name'        => $name,
			'url'         => $url,
			'events'      => $events,
			'collections' => $watched,
			'secret'      => bin2hex(random_bytes(32)),
			'created'     => gmdate('Y-m-d\TH:i:s\Z'),
			'apiKeyId'    => $apiKey instanceof ApiKeyData ? $apiKey->id : '',
			'instant'     => filter_var($input['instant'] ?? false, FILTER_VALIDATE_BOOLEAN),
		]);
		$this->webhooks->save($webhook);

		return $webhook;
	}

	/**
	 * @return list<WebhookSubscriptionData>
	 */
	public function list(?ApiKeyData $apiKey): array
	{
		return array_values(array_filter(
			$this->webhooks->getAll(),
			fn (WebhookSubscriptionData $webhook): bool => $this->owns($webhook, $apiKey),
		));
	}

	/**
	 * The signing secret of a webhook, for the site owner's own pages. An API
	 * key is shown the secret of its webhook once, when it registers it.
	 */
	public function secret(string $id): ?string
	{
		return $this->webhooks->findById($id)?->secret;
	}

	public function unsubscribe(string $id, ?ApiKeyData $apiKey): bool
	{
		$webhook = $this->webhooks->findById($id);

		return $webhook instanceof WebhookSubscriptionData && $this->owns($webhook, $apiKey) && $this->webhooks->delete($id);
	}

	/**
	 * @param list<string> $sources
	 *
	 * @throws \DomainException
	 */
	private function assertCanRead(ApiKeyData $apiKey, array $sources): void
	{
		foreach ($sources as $source) {
			if (!$this->permissions->allows($apiKey, 'GET', rtrim('collections/' . $source, '/'))) {
				throw new \DomainException($source === ''
					? 'This API key cannot read every collection. Name the collections it can read, or use a key that allows GET on All Collections.'
					: "This API key cannot read collection '{$source}'.");
			}
		}
	}

	/**
	 * The collections the webhook would send from; '' stands for every one.
	 *
	 * @param list<string> $events
	 * @param list<string> $watched the collections the webhook names
	 *
	 * @return list<string>
	 */
	private function sources(array $events, array $watched): array
	{
		if ($watched !== []) {
			return $watched;
		}

		return array_values(array_unique(array_map(function (string $event): string {
			$role = self::STORE_ROLES[explode('.', $event)[0]] ?? '';

			return $role === '' ? '' : $this->store->collection($role);
		}, $events)));
	}

	private function owns(WebhookSubscriptionData $webhook, ?ApiKeyData $apiKey): bool
	{
		return !$apiKey instanceof ApiKeyData || $webhook->apiKeyId === $apiKey->id;
	}

	private function assertUrl(string $url): void
	{
		$parts = strlen($url) <= self::MAX_URL_LENGTH ? parse_url($url) : false;
		if (
			!is_array($parts)
			|| strtolower((string)($parts['scheme'] ?? '')) !== 'https'
			|| (string)($parts['host'] ?? '') === ''
			|| isset($parts['user'])
			|| isset($parts['pass'])
		) {
			throw new \InvalidArgumentException('url must be an https:// address without a user name or password');
		}
	}
}
