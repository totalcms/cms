<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Migration\Migration;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Order\Service\OrderStateMachine;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Migration\Contract\MigrationInterface;

/**
 * An order that was given up is `canceled`, with one L, as a subscription's
 * status always was.
 *
 * The 3.7 betas stored it as `cancelled`. Orders written by one keep that
 * word until something saves them again, and nothing does: a canceled order
 * is finished. Left alone they would drop out of every filter on the status.
 * Each is rewritten here, once, under its own lock.
 *
 * A site without the store, or with an `orders` collection of its own on
 * another schema, has nothing to rewrite.
 */
readonly class RespellCanceledOrdersMigration implements MigrationInterface
{
	private const string ORDER_SCHEMA = 'commerce-order';

	/** The word the 3.7 betas stored. */
	private const string BETA_SPELLING = 'cancelled';

	public function __construct(
		private CommerceSettings $settings,
		private CollectionFetcher $collections,
		private OrderRepository $orders,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function id(): string
	{
		return 'respell-canceled-orders';
	}

	#[\Override]
	public function description(): string
	{
		return 'Store a canceled order\'s status with one L.';
	}

	#[\Override]
	public function run(): int
	{
		$collection = $this->collections->fetchCollection($this->settings->collection('orders'));
		if (!$collection instanceof CollectionData || $collection->schema !== self::ORDER_SCHEMA) {
			return 0;
		}

		$changed = 0;
		foreach ($this->orders->index() as $row) {
			if (($row['status'] ?? '') !== self::BETA_SPELLING) {
				continue;
			}

			$this->orders->withLock((string)$row['id'], static fn (OrderData $order): OrderData => $order->status() === self::BETA_SPELLING
				? $order->with(['status' => OrderStateMachine::CANCELED])
				: $order);
			$changed++;
		}

		if ($changed > 0) {
			$this->logger->info('Rewrote the status of canceled orders', ['orders' => $changed]);
		}

		return $changed;
	}
}
