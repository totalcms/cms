<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Collection\Service;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Whether a collection's settings may open it to the public, asked wherever
 * a collection is saved.
 *
 * Two things are never public, whoever asks: the records of a schema the
 * public must not read (the store's orders, transactions, carts and
 * subscriptions, and its discount codes, since a readable discounts
 * collection lists every code), and a product's stock as a counter anyone
 * can count up or down.
 *
 * A collection is judged by its schema, not its name.
 */
final readonly class CollectionPrivacyGuard
{
	public const string PRIVATE_COLLECTION = 'commerce_collection_private';

	public const string STOCK_NOT_PUBLIC = 'commerce_stock_not_public';

	private const string STOCK = 'stock';

	/** @var list<string> The parts of a product that carry a stock counter. */
	private const array STOCK_PARTS = ['commerce-product-inventory', 'commerce-product-variants'];

	public function __construct(
		private SchemaFetcher $schemas,
	) {
	}

	/**
	 * Why these settings are refused for a collection on `$schema`.
	 *
	 * @param array<mixed> $settings the collection's settings, whole or the part being changed
	 *
	 * @return array{0: string, 1: string}|null a code and a message, or null when nothing in them is refused
	 */
	public function refusal(string $schema, array $settings): ?array
	{
		$private = SchemaData::isSystemOnly($schema) || in_array($schema, SchemaData::COMMERCE_SECRET_SCHEMAS, true);
		if ($private && ($settings['publicOperations'] ?? []) !== []) {
			return [self::PRIVATE_COLLECTION, 'This collection holds store records and cannot be opened to the public.'];
		}

		if ($this->opensStock($settings) && $this->schemas->inheritsAny($schema, self::STOCK_PARTS)) {
			return [self::STOCK_NOT_PUBLIC, 'Stock cannot be a public counter: anyone could count it up or down.'];
		}

		return null;
	}

	/**
	 * The settings may be saved.
	 *
	 * A stored record that already says what is refused is not refused again:
	 * every object written to a collection saves its counts through the same
	 * door, and a record an earlier version let through must not stop the
	 * store. It can still be closed, and cannot be opened further.
	 *
	 * @param array<mixed> $settings
	 *
	 * @throws \DomainException with the reason when they may not
	 */
	public function assertAllowed(string $schema, array $settings, ?CollectionData $stored = null): void
	{
		$refusal = $this->refusal($schema, $settings);
		if ($refusal === null) {
			return;
		}

		if ($stored instanceof CollectionData && $this->refusal($schema, $stored->toArray()) === $refusal) {
			return;
		}

		throw new \DomainException($refusal[1]);
	}

	/** @param array<mixed> $settings */
	private function opensStock(array $settings): bool
	{
		$properties = $settings['properties'] ?? null;
		$stock      = is_array($properties) ? ($properties[self::STOCK] ?? null) : null;
		$rules      = is_array($stock) ? ($stock['settings'] ?? null) : null;

		return is_array($rules) && filter_var($rules['publicIncrement'] ?? false, FILTER_VALIDATE_BOOLEAN);
	}
}
