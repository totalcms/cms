<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Collection\Service;

use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Says which collections only the site itself writes: the store's orders,
 * transactions, carts and subscriptions, and any collection on a schema
 * flagged `"systemOnly": true`, such as an extension's own records. A
 * collection is one by its schema, not its name, so a site's own `orders`
 * collection is not. The definition is the schema's
 * ({@see \TotalCMS\Domain\Schema\Data\SchemaData::ownedBySystem()}), the
 * same one the access guard refuses other writers by.
 *
 * These records are bookkeeping, not content. A cart is saved every time a
 * signed-in customer changes it, so the listeners that report content
 * changes (the activity log, event automations, webhooks, the search index)
 * ask here and leave those writes alone. What happens to an order is told
 * through the store's own events.
 */
final readonly class SystemCollectionChecker
{
	/** The events an object write fires. */
	private const array OBJECT_EVENTS = [CoreEvent::OBJECT_CREATED, CoreEvent::OBJECT_UPDATED, CoreEvent::OBJECT_DELETED];

	public function __construct(
		private SchemaFetcher $schemas,
	) {
	}

	public function isSystemOnly(string $collection): bool
	{
		if ($collection === '') {
			return false;
		}

		try {
			return $this->schemas->fetchSchemaForCollection($collection)->ownedBySystem();
		} catch (\Throwable) {
			// A listener asks this on every write: it must never be the reason one fails.
			return false;
		}
	}

	/**
	 * Whether $event is the site writing one of its own records, which is
	 * not a content change.
	 *
	 * @param array<string,mixed> $payload
	 */
	public function isSystemWrite(string $event, array $payload): bool
	{
		$collection = $payload['collection'] ?? '';

		return in_array($event, self::OBJECT_EVENTS, true) && is_string($collection) && $this->isSystemOnly($collection);
	}
}
