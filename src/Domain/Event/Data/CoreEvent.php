<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Event\Data;

/**
 * Canonical names of the core events Total CMS dispatches. Reference these
 * consts at `dispatch()` / `listen()` call sites instead of typing the string
 * literal — a misspelled event name silently matches no listener, so the
 * consts turn that whole class of bug into an IDE/static-analysis error.
 *
 * Single source of truth for anything that enumerates events (automation event
 * triggers, the `events` propertyOptions source, docs). Keep in sync with the
 * dispatch() call sites across the domain services.
 */
final class CoreEvent
{
	public const string OBJECT_CREATED     = 'object.created';
	public const string OBJECT_UPDATED     = 'object.updated';
	public const string OBJECT_DELETED     = 'object.deleted';
	public const string COLLECTION_CREATED = 'collection.created';
	public const string COLLECTION_UPDATED = 'collection.updated';
	public const string COLLECTION_DELETED = 'collection.deleted';
	public const string SCHEMA_SAVED       = 'schema.saved';
	public const string SCHEMA_DELETED     = 'schema.deleted';
	public const string TEMPLATE_SAVED     = 'template.saved';
	public const string USER_LOGIN         = 'user.login';
	public const string USER_LOGOUT        = 'user.logout';
	public const string IMPORT_CREATED     = 'import.created';
	public const string IMPORT_UPDATED     = 'import.updated';
	public const string IMPORT_COMPLETED   = 'import.completed';
	public const string BULK_DELETED       = 'bulk.deleted';
	public const string EXTENSION_ENABLED  = 'extension.enabled';
	public const string EXTENSION_DISABLED = 'extension.disabled';
	public const string DEVMODE_ENABLED    = 'devmode.enabled';
	public const string DEVMODE_DISABLED   = 'devmode.disabled';
	public const string CACHE_CLEARED      = 'cache.cleared';
	public const string ACCESS_DENIED      = 'access.denied';
	public const string FILE_DOWNLOADED    = 'file.downloaded';
	public const string ORDER_CREATED      = 'order.created';
	public const string ORDER_PAID         = 'order.paid';
	public const string ORDER_FULFILLED    = 'order.fulfilled';
	public const string ORDER_REFUNDED     = 'order.refunded';
	public const string ORDER_DISPUTED     = 'order.disputed';

	public const string SUBSCRIPTION_CREATED  = 'subscription.created';
	public const string SUBSCRIPTION_RENEWED  = 'subscription.renewed';
	public const string SUBSCRIPTION_PAST_DUE = 'subscription.past_due';
	public const string SUBSCRIPTION_CANCELED = 'subscription.canceled';

	public const string STOCK_CHANGED = 'stock.changed';
	public const string STOCK_LOW     = 'stock.low';
	public const string STOCK_OUT     = 'stock.out';

	/**
	 * Guard events: asked before a review or comment is written, so a
	 * listener can refuse it through the payload's verdict
	 * ({@see \TotalCMS\Domain\Event\Payload\EngagementWritePayload}).
	 */
	public const string RATINGS_BEFORE_WRITE  = 'ratings.before_write';
	public const string COMMENTS_BEFORE_WRITE = 'comments.before_write';

	/**
	 * The guard events. They are questions, not things that happened, so
	 * they are kept out of {@see ALL}: no automation triggers on one and
	 * the activity log does not record them.
	 *
	 * @var list<string>
	 */
	public const array GUARD = [
		self::RATINGS_BEFORE_WRITE,
		self::COMMENTS_BEFORE_WRITE,
	];

	/**
	 * Every core event that reports something that happened, in a sensible
	 * display order. The {@see GUARD} events are not among them.
	 *
	 * @var list<string>
	 */
	public const array ALL = [
		self::OBJECT_CREATED,
		self::OBJECT_UPDATED,
		self::OBJECT_DELETED,
		self::COLLECTION_CREATED,
		self::COLLECTION_UPDATED,
		self::COLLECTION_DELETED,
		self::SCHEMA_SAVED,
		self::SCHEMA_DELETED,
		self::TEMPLATE_SAVED,
		self::USER_LOGIN,
		self::USER_LOGOUT,
		self::IMPORT_CREATED,
		self::IMPORT_UPDATED,
		self::IMPORT_COMPLETED,
		self::BULK_DELETED,
		self::EXTENSION_ENABLED,
		self::EXTENSION_DISABLED,
		self::DEVMODE_ENABLED,
		self::DEVMODE_DISABLED,
		self::CACHE_CLEARED,
		self::ACCESS_DENIED,
		self::FILE_DOWNLOADED,
		self::ORDER_CREATED,
		self::ORDER_PAID,
		self::ORDER_FULFILLED,
		self::ORDER_REFUNDED,
		self::ORDER_DISPUTED,
		self::SUBSCRIPTION_CREATED,
		self::SUBSCRIPTION_RENEWED,
		self::SUBSCRIPTION_PAST_DUE,
		self::SUBSCRIPTION_CANCELED,
		self::STOCK_CHANGED,
		self::STOCK_LOW,
		self::STOCK_OUT,
	];

	/**
	 * `{value, label}` options for the `events` propertyOptions source.
	 *
	 * @return array<int,array{value: string, label: string}>
	 */
	public static function options(): array
	{
		return array_map(static fn (string $event): array => ['value' => $event, 'label' => $event], self::ALL);
	}
}
