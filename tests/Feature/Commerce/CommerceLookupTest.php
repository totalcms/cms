<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Service\CollectionFormatConverter;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Commerce\Cart\Repository\CartRepository;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Order\Service\OrderQuery;
use TotalCMS\Domain\Commerce\Payment\Repository\TransactionLedger;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Commerce\Subscription\Data\SubscriptionData;
use TotalCMS\Domain\Commerce\Subscription\Repository\SubscriptionRepository;
use TotalCMS\Domain\Commerce\Subscription\Service\SubscriptionQuery;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Money\Money;
use TotalCMS\Domain\Object\Exception\UniqueValueException;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabases;

/*
 * The store finds its records by asking the collection's table, not by
 * reading every row. These pin what a translation of "scan the index" into
 * "ask the table" could get wrong: case, order, and a table that is not
 * built yet.
 */

beforeEach(function (): void {
	bootCommerceStore();
	$this->c      = $this->app->getContainer();
	$this->orders = $this->c->get(OrderRepository::class);
	$this->c->get(ActorContext::class)->set(Actor::anonymous());

	// A paid order with a download nobody has delivered (or with none), written as the store writes it.
	$this->paidOrder = function (array $fields, bool $download = true): string {
		$order = $this->orders->create(commerceDraft(), 'fake');
		$this->orders->withLock($order->id(), static fn (OrderData $o): OrderData => $o->with($fields + [
			'paymentStatus'     => 'paid',
			'fulfillmentStatus' => 'unfulfilled',
			'lines'             => array_map(static fn (array $line): array => ['type' => $download ? 'digital' : 'physical'] + $line, $o->lines()),
		]));

		return $order->id();
	};

	// A subscription as the store keeps it, written as the store writes it.
	$this->subscription = function (string $id, array $fields): void {
		$collection = $this->c->get(CommerceSettings::class)->collection('subscriptions');
		$data       = $fields + ['id' => $id, 'status' => SubscriptionData::ACTIVE, 'provider' => 'fake', 'created' => date(DATE_ATOM)];
		$this->c->get(ActorContext::class)->runAs(Actor::system(), fn () => $this->c->get(ObjectSaver::class)->saveObject($collection, $data));
	};
});

it('finds an order by its payment reference exactly, case and all', function (): void {
	$order = $this->orders->create(commerceDraft(), 'fake');
	$this->orders->withLock($order->id(), fn (OrderData $o): OrderData => $o->with(['providerPaymentRef' => 'pi_ABC']));

	expect($this->orders->findByPaymentRef('fake', 'pi_abc'))->toBeNull();
	expect($this->orders->findByPaymentRef('fake', 'pi_AB'))->toBeNull();
	expect($this->orders->findByPaymentRef('fake', 'pi_ABC')?->id())->toBe($order->id());
});

it('finds an order made before the table was ever built', function (): void {
	// A store whose orders are still JSON files (one set up before orders
	// were kept in SQLite), in the state right after the update: object
	// files, and no table yet.
	$this->c->get(CollectionFormatConverter::class)->convert('orders', 'json');
	$order = $this->orders->create(commerceDraft(), 'fake');
	$this->orders->withLock($order->id(), fn (OrderData $o): OrderData => $o->with(['providerPaymentRef' => 'pi_old']));
	expect(glob(collectionPath('orders') . '*.json'))->toHaveCount(1);
	CollectionDatabases::resetAll();
	array_map(unlink(...), glob(indexPath('orders') . '*') ?: []);
	$this->c->get(IndexRepository::class)->forgetIndex('orders');

	expect($this->orders->findByPaymentRef('fake', 'pi_old')?->id())->toBe($order->id());
	expect($this->orders->pendingForCart('none'))->toBe([]);
});

it('lists a customer\'s orders newest first, and no one else\'s', function (): void {
	$make = function (string $customer): OrderData {
		$order = $this->orders->create(commerceDraft(), 'fake');

		return $this->orders->withLock($order->id(), fn (OrderData $o): OrderData => $o->with(['customerCollection' => 'members', 'customerId' => $customer]));
	};
	$first  = $make('ann');
	$other  = $make('bob');
	$second = $make('ann');

	$found = array_map(fn (OrderData $o): string => $o->id(), $this->orders->forCustomer('members', 'ann'));

	expect($found)->toBe([$second->id(), $first->id()]);
	expect($this->orders->forCustomer('auth', 'ann'))->toBe([]);
	expect($this->orders->forCustomer('members', 'Ann'))->toBe([]);
	expect($other->id())->not->toBeIn($found);
});

it('finds a subscription by its provider reference exactly, case and all', function (): void {
	$subs = $this->c->get(SubscriptionRepository::class);
	($this->subscription)('sub-a', ['providerSubscriptionRef' => 'sub_ABC']);
	($this->subscription)('sub-b', ['providerSubscriptionRef' => 'sub_XYZ']);

	expect($subs->findByProviderRef('fake', 'sub_abc'))->toBeNull();
	expect($subs->findByProviderRef('fake', 'sub_AB'))->toBeNull();
	expect($subs->findByProviderRef('stripe', 'sub_ABC'))->toBeNull();
	expect($subs->findByProviderRef('fake', 'sub_ABC')?->id())->toBe('sub-a');
});

it('lists a customer\'s subscriptions newest first, and no one else\'s', function (): void {
	$subs = $this->c->get(SubscriptionRepository::class);
	$mine = ['customerCollection' => 'members', 'customerId' => 'ann'];
	($this->subscription)('sub-old', $mine + ['created' => '2026-01-01T00:00:00+00:00']);
	($this->subscription)('sub-bob', ['customerCollection' => 'members', 'customerId' => 'bob']);
	($this->subscription)('sub-new', $mine + ['created' => '2026-06-01T00:00:00+00:00']);
	($this->subscription)('sub-ended', $mine + ['status' => SubscriptionData::CANCELED, 'created' => '2026-03-01T00:00:00+00:00']);
	$ids = static fn (array $found): array => array_map(static fn (SubscriptionData $s): string => $s->id(), $found);

	expect($ids($subs->forCustomer('members', 'ann')))->toBe(['sub-new', 'sub-ended', 'sub-old']);
	expect($ids($subs->liveForCustomer('members', 'ann')))->toBe(['sub-new', 'sub-old']);
	expect($subs->forCustomer('auth', 'ann'))->toBe([]);
	expect($subs->forCustomer('members', 'Ann'))->toBe([]);
});

it('counts the orders and subscriptions marked as needing someone', function (): void {
	$subs = $this->c->get(SubscriptionRepository::class);
	expect($this->orders->countFlagged())->toBe(0)->and($subs->countFlagged())->toBe(0);

	$this->orders->create(commerceDraft(), 'fake');
	$marked = $this->orders->create(commerceDraft(), 'fake');
	$this->orders->withLock($marked->id(), fn (OrderData $o): OrderData => $o->with(['needsAttention' => 'oversold']));
	($this->subscription)('sub-fine', []);
	($this->subscription)('sub-marked', ['needsAttention' => 'amount_mismatch']);

	expect($this->orders->countFlagged())->toBe(1)
		->and($subs->countFlagged())->toBe(1)
		->and($this->c->get(OrderQuery::class)->attentionCount())->toBe(1)
		->and($this->c->get(SubscriptionQuery::class)->attentionCount())->toBe(1);
});

it('picks the paid orders with a download not delivered yet, by the clock and newest first', function (): void {
	$now  = time();
	$at   = static fn (int $time, string $zone): string => (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone($zone))->format(DATE_ATOM);
	$make = fn (array $fields): string => ($this->paidOrder)($fields);
	// Paid 1000 seconds ago, written in a zone whose text reads as later than the moment asked about.
	$old      = $make(['paidAt' => $at($now - 1000, '+14:00')]);
	// Paid 100 seconds ago, written in a zone whose text reads as much earlier.
	$make(['paidAt' => $at($now - 100, '-12:00')]);
	$partial  = $make(['paidAt' => $at($now - 5000, 'UTC'), 'fulfillmentStatus' => 'partial']);
	$make(['paidAt' => $at($now - 5000, 'UTC'), 'fulfillmentStatus' => 'fulfilled']);
	$make(['paidAt' => $at($now - 5000, 'UTC'), 'needsAttention' => 'oversold']);
	$make(['paidAt' => '', 'paymentStatus' => 'pending']);
	$newest   = $make(['paidAt' => $at($now - 2000, 'UTC')]);

	$ids = fn (int $limit): array => array_column($this->orders->paidUndelivered($now - 900, $limit), 'id');

	expect($ids(10))->toBe([$newest, $partial, $old])
		->and($ids(2))->toBe([$newest, $partial]);
});

// A store that ships parcels has hundreds of paid orders waiting at any
// moment. None of them is opened to learn it has no download.
it('leaves out a paid order that is only waiting to be shipped, and one whose downloads all went out', function (): void {
	$paid     = ['paidAt' => date(DATE_ATOM, time() - 5000)];
	$parcel   = ($this->paidOrder)($paid, download: false);
	$waiting  = ($this->paidOrder)($paid);
	$sent     = ($this->paidOrder)($paid + ['fulfillmentStatus' => 'partial']);
	$this->orders->withLock($sent, static fn (OrderData $o): OrderData => $o->with(['lines' => array_map(static fn (array $line): array => ['fulfillmentStatus' => 'fulfilled'] + $line, $o->lines())]));
	$stored   = fn (string $id): mixed => $this->c->get(IndexRepository::class)->database('orders')->get($id)['downloadsDelivered'] ?? null;

	expect(array_column($this->orders->paidUndelivered(time() - 900, 10), 'id'))->toBe([$waiting])
		->and($stored($parcel))->toBeTrue()
		->and($stored($waiting))->toBeFalse()
		->and($stored($sent))->toBeTrue();
});

// An order written before orders said whether their downloads went out, or
// by anything but the store, has not said. It is opened, as every one was.
it('still picks an order that does not say whether its downloads were delivered', function (): void {
	$parcel = ($this->paidOrder)(['paidAt' => date(DATE_ATOM, time() - 5000)], download: false);
	$unsaid = array_diff_key($this->orders->find($parcel)->toArray(), ['downloadsDelivered' => true]);
	$this->c->get(ActorContext::class)->runAs(Actor::system(), fn () => $this->c->get(ObjectUpdater::class)->updateObject('orders', $parcel, $unsaid));

	expect(array_column($this->orders->paidUndelivered(time() - 900, 10), 'id'))->toBe([$parcel])
		->and($this->c->get(OrderQuery::class)->attentionCount())->toBe(0);
});

it('lists the orders that hold a payment made since a moment, by the clock', function (): void {
	$now  = time();
	$at   = static fn (int $time, string $zone): string => (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone($zone))->format(DATE_ATOM);
	$make = function (string $status, string $paidAt): string {
		$order = $this->orders->create(commerceDraft(), 'fake');
		$this->orders->withLock($order->id(), fn (OrderData $o): OrderData => $o->with(['paymentStatus' => $status, 'paidAt' => $paidAt]));

		return $order->id();
	};
	$since    = $now - 86400;
	$paid     = $make('paid', $at($since + 60, '-12:00'));
	$disputed = $make('disputed', $at($now - 10, 'UTC'));
	$part     = $make('partially_refunded', $at($now - 20, '+14:00'));
	$make('paid', $at($since - 60, '+14:00'));
	$make('refunded', $at($now - 30, 'UTC'));
	$make('pending', '');

	$found = array_column($this->orders->paidSince($since), 'id');
	sort($found);
	$expected = [$paid, $disputed, $part];
	sort($expected);

	expect($found)->toBe($expected);
});

it('lists the orders of a subscription newest first, up to a limit, and the orders waiting to be paid', function (): void {
	$make = function (array $fields): string {
		$order = $this->orders->create(commerceDraft(), 'fake');
		$this->orders->withLock($order->id(), fn (OrderData $o): OrderData => $o->with($fields));

		return $order->id();
	};
	$first  = $make(['subscriptionId' => 'sub-a', 'paymentStatus' => 'paid']);
	$other  = $make(['subscriptionId' => 'sub-b']);
	$second = $make(['subscriptionId' => 'sub-a']);
	$plain  = $make([]);
	$ids    = static fn (array $orders): array => array_map(static fn (OrderData $o): string => $o->id(), $orders);

	expect($ids($this->orders->forSubscription('sub-a', 10)))->toBe([$second, $first])
		->and($ids($this->orders->forSubscription('sub-a', 1)))->toBe([$second])
		->and($this->orders->forSubscription('SUB-A', 10))->toBe([])
		// An order that belongs to no subscription is never "the orders of ''".
		->and($this->orders->forSubscription('', 10))->toBe([]);

	$pending = $ids($this->orders->pending());
	sort($pending);
	$expected = [$other, $second, $plain];
	sort($expected);
	expect($pending)->toBe($expected);
});

it('records the same provider event once, and lists an order\'s ledger lines oldest first', function (): void {
	$ledger = $this->c->get(TransactionLedger::class);
	$one    = commerceOrder(changes: ['id' => 'order-1']);
	$two    = commerceOrder(changes: ['id' => 'order-2']);

	$first  = $ledger->record($one, 'payment', 'succeeded', Money::of(1000, 'USD'), 'ref_1', 'evt_1', 'webhook', []);
	$again  = $ledger->record($one, 'payment', 'succeeded', Money::of(1000, 'USD'), 'ref_1', 'evt_1', 'webhook', []);
	$refund = $ledger->record($one, 'refund', 'succeeded', Money::of(500, 'USD'), 'ref_2', 'evt_2', 'webhook', []);
	// The same event id for another order, and for another type, is another line.
	$ledger->record($two, 'payment', 'succeeded', Money::of(700, 'USD'), 'ref_3', 'evt_1', 'webhook', []);
	$typed = $ledger->record($one, 'refund', 'succeeded', Money::of(100, 'USD'), 'ref_4', 'evt_1', 'webhook', []);

	expect($again)->toBe($first);
	expect(array_column($ledger->forOrder('order-1'), 'id'))->toBe([$first, $refund, $typed]);
	expect($ledger->forOrder('ORDER-1'))->toBe([]);
});

it('returns the most recently updated active cart of a customer', function (): void {
	$carts = $this->c->get(CartRepository::class);
	$old   = $carts->save(null, ['customerCollection' => 'members', 'customerId' => 'ann', 'status' => 'active', 'items' => []]);
	sleep(1); // `updated` is to the second
	$new   = $carts->save(null, ['customerCollection' => 'members', 'customerId' => 'ann', 'status' => 'active', 'items' => []]);
	sleep(1);
	// A newer cart that is no longer active does not count. (A new cart is
	// always stored as active, so it is made first and then moved on.)
	$done = $carts->save(null, ['customerCollection' => 'members', 'customerId' => 'ann', 'status' => 'active', 'items' => []]);
	$carts->save($done, ['status' => 'ordered']);

	expect($carts->activeFor('members', 'ann')['id'])->toBe($new);
	expect($old)->not->toBe($new);
	expect($carts->activeFor('members', 'bob'))->toBeNull();
});

it('rejects a duplicate of a unique value that is only in an object file, with no row yet', function (): void {
	$this->c->get(SchemaSaver::class)->saveSchema([
		'id'         => 'uniquelookup',
		'type'       => 'object',
		'properties' => [
			'id'  => ['type' => 'string', 'field' => 'id'],
			'sku' => ['type' => 'string', 'field' => 'text', 'unique' => true, 'label' => 'SKU'],
		],
		'index' => ['id'],
	]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'uniquelookups', 'name' => 'Unique', 'schema' => 'uniquelookup']);
	// Written by hand: a file with no row and no table, as after the update.
	file_put_contents(collectionPath('uniquelookups') . 'old.json', (string)json_encode(['id' => 'old', 'sku' => 'A-1']));
	$saver = $this->c->get(ObjectSaver::class);

	expect(fn () => $saver->saveObject('uniquelookups', ['id' => 'new', 'sku' => 'A-1']))->toThrow(UniqueValueException::class);

	// The same object saving its own value again is not a duplicate.
	$saver->saveObject('uniquelookups', ['id' => 'other', 'sku' => 'B-2']);
	$this->c->get(ObjectUpdater::class)->updateObject('uniquelookups', 'other', ['id' => 'other', 'sku' => 'B-2']);
	expect($this->c->get(IndexRepository::class)->database('uniquelookups')->ids())->toBe(['old', 'other']);
});
