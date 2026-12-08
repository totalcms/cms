<?php

declare(strict_types=1);

namespace TotalCMS\Domain\WebhookSubscription\Data;

use TotalCMS\Domain\Event\Data\CoreEvent;

/**
 * One registered webhook: a URL that receives a signed POST when one of its
 * events fires, for one collection or for all of them.
 */
final readonly class WebhookSubscriptionData
{
	/** The events a webhook can ask for. */
	public const array EVENTS = [
		CoreEvent::OBJECT_CREATED,
		CoreEvent::OBJECT_UPDATED,
		CoreEvent::OBJECT_DELETED,
		CoreEvent::IMPORT_COMPLETED,
		CoreEvent::ORDER_CREATED,
		CoreEvent::ORDER_PAID,
		CoreEvent::ORDER_FULFILLED,
		CoreEvent::ORDER_REFUNDED,
		CoreEvent::ORDER_DISPUTED,
		CoreEvent::SUBSCRIPTION_CREATED,
		CoreEvent::SUBSCRIPTION_RENEWED,
		CoreEvent::SUBSCRIPTION_PAST_DUE,
		CoreEvent::SUBSCRIPTION_CANCELED,
		CoreEvent::STOCK_LOW,
		CoreEvent::STOCK_OUT,
	];

	public string $id;

	/** What its owner calls it; may be empty. */
	public string $name;

	public string $url;

	/** @var list<string> */
	public array $events;

	/**
	 * The collections it sends from; empty for every collection.
	 *
	 * @var list<string>
	 */
	public array $collections;

	public string $secret;

	public string $created;

	/** The ID of the API key that registered it; empty when an admin did. */
	public string $apiKeyId;

	public bool $enabled;

	/** Deliveries failed in a row. */
	public int $failures;

	/** Sent during the save itself; the job queue only takes the ones that fail. */
	public bool $instant;

	/**
	 * @param array<string,mixed> $data
	 */
	public function __construct(array $data)
	{
		$this->id          = (string)($data['id'] ?? '');
		$this->name        = (string)($data['name'] ?? '');
		$this->url         = (string)($data['url'] ?? '');
		$this->events      = array_values(array_filter((array)($data['events'] ?? []), is_string(...)));
		$this->collections = array_values(array_filter((array)($data['collections'] ?? []), is_string(...)));
		$this->secret      = (string)($data['secret'] ?? '');
		$this->created     = (string)($data['created'] ?? '');
		$this->apiKeyId    = (string)($data['apiKeyId'] ?? '');
		$this->enabled     = (bool)($data['enabled'] ?? true);
		$this->failures    = (int)($data['failures'] ?? 0);
		$this->instant     = (bool)($data['instant'] ?? false);
	}

	public function wants(string $event, string $collection): bool
	{
		return $this->enabled
			&& in_array($event, $this->events, true)
			&& ($this->collections === [] || in_array($collection, $this->collections, true));
	}

	/**
	 * What is stored, the signing secret included.
	 *
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [...$this->toPublicArray(), 'secret' => $this->secret, 'apiKeyId' => $this->apiKeyId];
	}

	/**
	 * What a list may show: everything but the signing secret.
	 *
	 * @return array<string,mixed>
	 */
	public function toPublicArray(): array
	{
		return [
			'id'          => $this->id,
			'name'        => $this->name,
			'url'         => $this->url,
			'events'      => $this->events,
			'collections' => $this->collections,
			'created'     => $this->created,
			'enabled'     => $this->enabled,
			'failures'    => $this->failures,
			'instant'     => $this->instant,
		];
	}
}
