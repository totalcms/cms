<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Order\Repository;

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Commerce\Exception\CommerceException;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Data\OrderDraft;
use TotalCMS\Domain\Commerce\Order\Service\OrderNumberer;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Index\Data\RowQuery;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Domain\Storage\Sqlite\Condition;

/**
 * Where orders are kept.
 *
 * An order is always read from its file, never from a cache: it is a record
 * of money, and a webhook in another process may have changed it a moment
 * ago. It is written as the store itself, and changed only under a lock on
 * that order ({@see withLock()}).
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one method per way the
 * store finds its orders: each is a question asked of the orders table, and
 * the table's columns are named nowhere else
 */
final readonly class OrderRepository
{
	public function __construct(
		private CommerceSettings $settings,
		private ObjectFetcher $objects,
		private ObjectSaver $saver,
		private ObjectUpdater $updater,
		private IndexReader $index,
		private FileLock $lock,
		private ActorContext $actors,
		private OrderNumberer $numberer,
	) {
	}

	/**
	 * Store a draft as a new order: pending, unpaid, with its number and the
	 * secret that signs its links.
	 */
	public function create(OrderDraft $draft, string $provider, string $subscriptionId = ''): OrderData
	{
		$totals = $draft->totals;
		$lines  = [];
		foreach ($draft->lines as $lineId => $line) {
			$lines[$lineId] = $line->toArray() + ['fulfillmentStatus' => 'unfulfilled', 'fulfillmentNote' => '', 'downloads' => [], 'refundedQty' => 0];
		}

		$now  = date(DATE_ATOM);
		$data = [
			'id'                   => bin2hex(random_bytes(16)),
			'number'               => $this->numberer->next(),
			'kind'                 => OrderData::KIND_CHECKOUT,
			'status'               => 'open',
			'paymentStatus'        => 'pending',
			'fulfillmentStatus'    => 'unfulfilled',
			'needsAttention'       => '',
			'currency'             => $draft->currency,
			'email'                => $draft->email,
			'customerCollection'   => $draft->customerCollection,
			'customerId'           => $draft->customerId,
			'locale'               => $draft->locale,
			'subscriptionId'       => $subscriptionId,
			'lines'                => $lines,
			'subtotal'             => $totals->subtotal,
			'discountTotal'        => $totals->discountTotal,
			'shippingTotal'        => $totals->shippingTotal,
			'taxTotal'             => $totals->taxTotal,
			'grandTotal'           => $totals->grandTotal,
			'refundedTotal'        => 0,
			'taxMode'              => $totals->taxMode,
			'taxLines'             => $totals->taxLines,
			'shippingLine'         => $totals->shippingLine ?? [],
			'discountCode'         => $totals->discountLine['code'] ?? '',
			'discountLine'         => $totals->discountLine ?? [],
			'shippingAddress'      => $draft->shippingAddress?->toArray() ?? [],
			'billingAddress'       => $draft->billingAddress?->toArray() ?? [],
			'provider'             => $provider,
			'providerSessionRef'   => '',
			'providerPaymentRef'   => '',
			'providerClientSecret' => '',
			'attributes'           => $draft->attributes,
			'metadata'             => $draft->metadata,
			'flags'                => [],
			'accessToken'          => bin2hex(random_bytes(32)),
			'created'              => $now,
			'updated'              => $now,
		];

		$orders = $this->collection();
		$data   = self::stored($data);
		$this->actors->runAs(Actor::system(), fn (): ObjectData => $this->saver->saveObject($orders, $data));

		return $this->find($data['id']) ?? new OrderData($data);
	}

	/**
	 * The order for one period of a subscription. Its id is worked out from
	 * the provider's invoice, so the same invoice is always the same order.
	 *
	 * @param array<string,mixed> $fields what the subscription says of it: lines, totals, the subscriber
	 */
	public function createRenewal(string $id, array $fields): OrderData
	{
		$now  = date(DATE_ATOM);
		$data = $fields + [
			'id'                   => $id,
			'number'               => $this->numberer->next(),
			'kind'                 => OrderData::KIND_RENEWAL,
			'status'               => 'open',
			'paymentStatus'        => 'pending',
			'fulfillmentStatus'    => 'unfulfilled',
			'needsAttention'       => '',
			'refundedTotal'        => 0,
			'shippingTotal'        => 0,
			'shippingLine'         => [],
			'shippingAddress'      => [],
			'discountLine'         => [],
			'providerPaymentRef'   => '',
			'providerClientSecret' => '',
			'flags'                => [],
			'accessToken'          => bin2hex(random_bytes(32)),
			'created'              => $now,
			'updated'              => $now,
		];

		$orders = $this->collection();
		$data   = self::stored($data);
		$this->actors->runAs(Actor::system(), fn (): ObjectData => $this->saver->saveObject($orders, $data));

		return $this->find($id) ?? new OrderData($data);
	}

	public function exists(string $id): bool
	{
		return $id !== '' && $this->objects->existsObject($this->collection(), $id);
	}

	public function find(string $id): ?OrderData
	{
		return $this->exists($id) ? new OrderData($this->objects->fetchObjectFromDisk($this->collection(), $id)->toArray()) : null;
	}

	/**
	 * Change an order. $fn is given the order as it is on disk at that
	 * moment and returns the order to save; nothing else can change it
	 * until $fn is done.
	 *
	 * @param callable(OrderData): OrderData $fn
	 *
	 * @throws CommerceException when there is no such order
	 */
	public function withLock(string $id, callable $fn): OrderData
	{
		if (!$this->exists($id)) {
			throw CommerceException::orderNotFound();
		}

		return $this->lock->withRecordLock($this->collection(), $id, function () use ($id, $fn): OrderData {
			$order   = $this->find($id) ?? throw CommerceException::orderNotFound();
			$changed = $fn($order);

			// Nothing to write when nothing changed: a save rebuilds the index and tells every listener.
			return $changed->toArray() === $order->toArray() ? $order : $this->save($changed);
		});
	}

	/**
	 * Write an order. Only for a caller already inside {@see withLock()} for
	 * it: outside the lock, this can undo what another process just wrote.
	 */
	public function save(OrderData $order): OrderData
	{
		$orders = $this->collection();
		$data   = self::stored(['updated' => date(DATE_ATOM)] + $order->toArray());
		$this->actors->runAs(Actor::system(), fn (): ObjectData => $this->updater->updateObject($orders, $order->id(), $data));

		return new OrderData($data);
	}

	/**
	 * An order's data as it is written: with the one thing the orders table
	 * is asked that no single value of the order says. Every write of an
	 * order goes through here, so the copy is as new as the lines it is
	 * worked out from.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	private static function stored(array $data): array
	{
		return ['downloadsDelivered' => (new OrderData($data))->downloadsDelivered()] + $data;
	}

	/**
	 * The orders that are waiting to be paid.
	 *
	 * @return list<OrderData>
	 */
	public function pending(): array
	{
		$found = [];
		foreach ($this->ids(RowQuery::all()->where('paymentStatus', 'pending')) as $id) {
			$order = $this->find($id);
			// The table is a way to find candidates; the order itself is the answer.
			if ($order instanceof OrderData && $order->paymentStatus() === 'pending') {
				$found[] = $order;
			}
		}

		return $found;
	}

	/**
	 * The orders a cart started that are still waiting to be paid.
	 *
	 * @return list<OrderData>
	 */
	public function pendingForCart(string $cartKey): array
	{
		if ($cartKey === '') {
			return [];
		}

		return array_values(array_filter($this->pending(), static fn (OrderData $order): bool => $order->cartKey() === $cartKey));
	}

	/**
	 * The orders paid, or held, for a subscription, newest first.
	 *
	 * @return list<OrderData>
	 */
	public function forSubscription(string $subscriptionId, int $limit): array
	{
		if ($subscriptionId === '') {
			return [];
		}

		$found = [];
		foreach ($this->ids(RowQuery::all()->where('subscriptionId', $subscriptionId)->orderBy('number', true)->limit(max(1, $limit))) as $id) {
			$order = $this->find($id);
			if ($order instanceof OrderData && $order->subscriptionId() === $subscriptionId) {
				$found[] = $order;
			}
		}

		return $found;
	}

	/**
	 * How many orders are marked as needing someone. Counted by the table:
	 * no order is read.
	 */
	public function countFlagged(): int
	{
		// Text after '': a row with no value is not one.
		return $this->index->find($this->collection(), RowQuery::all()->where('needsAttention', '', '>')->limit(0))->total;
	}

	/**
	 * What the index holds about the newest orders that are paid, were paid
	 * at or before a moment, are not yet delivered in full, may have a
	 * download waiting, and are not marked as needing someone.
	 *
	 * "May have": an order says its downloads are delivered from the first
	 * time this version writes it. One written before that, or by anything
	 * but the store, does not say, and is returned for its lines to be read.
	 * An order with nothing but a parcel to send says so, and is left out:
	 * a store can have hundreds of those at any moment.
	 *
	 * @param int $paidBy a Unix time
	 *
	 * @return list<array<string,mixed>> newest first, $limit at most
	 */
	public function paidUndelivered(int $paidBy, int $limit): array
	{
		return $this->index->find(
			$this->collection(),
			RowQuery::all()
				->where('paymentStatus', 'paid')
				->where('fulfillmentStatus', ['unfulfilled', 'partial'], 'in')
				->whereCondition(Condition::time('paidAt', '<=', $paidBy))
				// Not "is false": a row with no value has not said.
				->where('downloadsDelivered', true, '!=')
				// A row with no value is unmarked too, which a comparison with '' cannot say.
				->matching(['needsAttention'], static fn (array $row): bool => ($row['needsAttention'] ?? '') === '')
				->orderBy('number', true)
				->limit(max(1, $limit)),
		)->rows;
	}

	/**
	 * What the index holds about the orders that hold a payment made at or
	 * after a moment: paid, partly refunded or disputed.
	 *
	 * @param int $since a Unix time
	 *
	 * @return list<array<string,mixed>>
	 */
	public function paidSince(int $since): array
	{
		return $this->index->find(
			$this->collection(),
			RowQuery::all()->where('paymentStatus', OrderData::HOLDS_PAYMENT, 'in')->whereCondition(Condition::time('paidAt', '>=', $since)),
		)->rows;
	}

	/**
	 * One page of the orders that match, newest first, and how many match
	 * in all. The table answers it: only the page's ids come back.
	 *
	 * @param array<string,string> $holding   property => the value an order must hold exactly
	 * @param int|null             $placedFrom a Unix time: placed at or after it
	 * @param int|null             $placedBefore a Unix time: placed before it
	 * @param string               $needle    lower case; part of the order's number or of its email
	 * @param list<string>|null    $flaggedOr only orders marked as needing someone, and these ids; null for any order
	 *
	 * @return array{ids: list<string>, total: int}
	 */
	public function search(array $holding, ?int $placedFrom, ?int $placedBefore, string $needle, ?array $flaggedOr, int $limit, int $offset): array
	{
		$query = RowQuery::all();
		foreach ($holding as $property => $value) {
			$query = $query->where($property, $value);
		}
		if ($placedFrom !== null) {
			$query = $query->whereCondition(Condition::time('created', '>=', $placedFrom));
		}
		if ($placedBefore !== null) {
			$query = $query->whereCondition(Condition::time('created', '<', $placedBefore));
		}
		if ($flaggedOr !== null) {
			$also  = array_flip($flaggedOr);
			$query = $query->matching(['id', 'needsAttention'], static fn (array $row): bool => ($row['needsAttention'] ?? '') !== '' || isset($also[(string)($row['id'] ?? '')]));
		}
		if ($needle !== '') {
			// Part of a number or of an email, in any case: more than a comparison says.
			$query = $query->matching(['number', 'email'], static fn (array $row): bool => str_contains(is_numeric($row['number'] ?? null) ? (string)(int)$row['number'] : '0', $needle)
				|| (is_string($row['email'] ?? null) && str_contains(mb_strtolower($row['email']), $needle)));
		}

		$found = $this->index->find($this->collection(), $query->orderBy('number', true)->limit(max(1, $limit), max(0, $offset)));

		return ['ids' => self::idsOf($found->rows), 'total' => $found->total];
	}

	/**
	 * A customer's orders, newest first.
	 *
	 * @return list<OrderData>
	 */
	public function forCustomer(string $collection, string $customerId, int $limit = 20): array
	{
		if ($customerId === '') {
			return [];
		}

		$found = [];
		foreach ($this->ids(RowQuery::all()->where('customerId', $customerId)) as $id) {
			$order = $this->find($id);
			// Two auth collections may share a user id: the collection is checked on the order.
			if ($order instanceof OrderData && $order->customerId() === $customerId && $order->customerCollection() === $collection) {
				$found[] = $order;
			}
		}
		usort($found, static fn (OrderData $a, OrderData $b): int => $b->number() <=> $a->number());

		return array_slice($found, 0, max(1, $limit));
	}

	/**
	 * The order a payment was for, when the provider's event names the
	 * payment and not the order (a refund or dispute of a renewal).
	 */
	public function findByPaymentRef(string $provider, string $providerPaymentRef): ?OrderData
	{
		if ($providerPaymentRef === '') {
			return null;
		}

		foreach ($this->ids(RowQuery::all()->where('providerPaymentRef', $providerPaymentRef)) as $id) {
			$order = $this->find($id);
			if ($order instanceof OrderData && $order->provider() === $provider && $order->providerPaymentRef() === $providerPaymentRef) {
				return $order;
			}
		}

		return null;
	}

	/**
	 * The ids of the orders a lookup matches. One indexed query on the
	 * collection's table, however many orders there are.
	 *
	 * @return list<string>
	 */
	private function ids(RowQuery $query): array
	{
		return self::idsOf($this->index->find($this->collection(), $query)->rows);
	}

	/**
	 * @param list<array<string,mixed>> $rows
	 *
	 * @return list<string>
	 */
	private static function idsOf(array $rows): array
	{
		$ids = [];
		foreach ($rows as $row) {
			if (is_string($row['id'] ?? null)) {
				$ids[] = $row['id'];
			}
		}

		return $ids;
	}

	/**
	 * What the index holds about every order: its number, email, statuses,
	 * total and dates, all of it in memory at once. Not for a page a person
	 * opens: {@see search()} asks the table for the part it needs.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function index(): array
	{
		$rows = [];
		foreach ($this->index->fetchIndex($this->collection())->objects as $row) {
			if (is_string($row['id'] ?? null)) {
				$rows[] = $row;
			}
		}

		return $rows;
	}

	private function collection(): string
	{
		return $this->settings->collection('orders');
	}
}
