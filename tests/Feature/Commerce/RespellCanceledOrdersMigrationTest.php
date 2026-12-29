<?php

declare(strict_types=1);

use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Order\Service\OrderCanceler;
use TotalCMS\Domain\Migration\Migration\RespellCanceledOrdersMigration;

/**
 * A canceled order's status has one L. The 3.7 betas stored two, and an order
 * they wrote is rewritten once, so it still answers a filter on the status.
 */
describe('with a store', function (): void {
	beforeEach(function (): void {
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_destroy();
		}
		bootCommerceStore();
		$this->c      = $this->app->getContainer();
		$this->orders = $this->c->get(OrderRepository::class);

		/** An order nobody paid for, given up, and stored the way a beta stored it when $beta. */
		$this->givenUp = function (bool $beta): OrderData {
			$order = $this->orders->create(commerceDraft(['mug' => 1]), 'fake');
			$this->c->get(OrderCanceler::class)->cancel($order->id());

			return $beta
				? $this->orders->withLock($order->id(), static fn (OrderData $o): OrderData => $o->with(['status' => 'cancelled']))
				: $this->orders->find($order->id());
		};
		$this->indexed = fn (string $id): string => (string)(array_column($this->orders->index(), 'status', 'id')[$id] ?? '');
	});

	it('writes a canceled order with one L today', function (): void {
		$order = ($this->givenUp)(false);

		expect($order->status())->toBe('canceled')
			->and(($this->indexed)($order->id()))->toBe('canceled');
	});

	it('rewrites the orders a beta stored, on disk and in the index, and no others', function (): void {
		$old  = ($this->givenUp)(true);
		$new  = ($this->givenUp)(false);
		$open = $this->orders->create(commerceDraft(['mug' => 1]), 'fake');
		expect(($this->indexed)($old->id()))->toBe('cancelled');

		$changed = $this->c->get(RespellCanceledOrdersMigration::class)->run();

		expect($changed)->toBe(1)
			->and($this->orders->find($old->id())->status())->toBe('canceled')
			->and(($this->indexed)($old->id()))->toBe('canceled')
			->and($this->orders->find($old->id())->paymentStatus())->toBe($old->paymentStatus())
			->and($this->orders->find($new->id())->toArray())->toBe($new->toArray())
			->and($this->orders->find($open->id())->status())->toBe('open');
	});

	it('finds nothing to do the second time', function (): void {
		($this->givenUp)(true);
		$migration = $this->c->get(RespellCanceledOrdersMigration::class);

		expect($migration->run())->toBe(1)->and($migration->run())->toBe(0);
	});
});

it('does nothing on a site without the store', function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());

	expect($this->app->getContainer()->get(RespellCanceledOrdersMigration::class)->run())->toBe(0);
});
