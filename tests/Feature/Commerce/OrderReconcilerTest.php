<?php

declare(strict_types=1);

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\CLI\Command\Commerce\CommerceReconcileCommand;
use TotalCMS\Domain\Automation\Service\AutomationRegistry;
use TotalCMS\Domain\Automation\Service\AutomationRunner;
use TotalCMS\Domain\Automation\Service\AutomationRunReader;
use TotalCMS\Domain\Automation\Service\AutomationStateStore;
use TotalCMS\Domain\Automation\Service\AutomationTicker;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Payment\Data\PaymentEvent;
use TotalCMS\Domain\Commerce\Payment\Data\PaymentEventType;
use TotalCMS\Domain\Commerce\Payment\Repository\TransactionLedger;
use TotalCMS\Domain\Commerce\Payment\Service\OrderReconcileAutomation;
use TotalCMS\Domain\Commerce\Payment\Service\OrderReconciler;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentEventProcessor;
use TotalCMS\Domain\Commerce\Store\Data\CommerceGateStatus;
use TotalCMS\Domain\Commerce\Store\Service\CommerceGate;
use TotalCMS\Support\Config;
use TotalCMS\TotalCMS;

/*
 * A store learns that an order was paid from the provider's webhook. When
 * the webhook never arrives (a wrong address, a firewall, a server that was
 * down) the buyer has paid and the order still says it is waiting.
 *
 * `tcms commerce:reconcile` asks the provider about each order that has
 * waited a while and records what it answers, through the same steps a
 * webhook's event takes.
 */

beforeEach(function (): void {
	bootCommerceStore();
	$this->c      = $this->app->getContainer();
	$this->orders = $this->c->get(OrderRepository::class);

	// An order that started a checkout $minutes ago.
	$this->waiting = function (int $minutes, string $sessionRef = 'sess_1'): OrderData {
		$order = $this->orders->create(commerceDraft(['mug' => 2]), 'fake');

		return $this->orders->withLock($order->id(), static fn (OrderData $fresh): OrderData => $fresh->with([
			'providerSessionRef' => $sessionRef,
			'created'            => date(DATE_ATOM, time() - $minutes * 60),
		]));
	};
	$this->fresh = fn (OrderData $order): OrderData => $this->orders->find($order->id());
	$this->types = fn (OrderData $order): array => array_map(static fn (array $line): string => $line['type'] . ':' . $line['status'], $this->c->get(TransactionLedger::class)->forOrder($order->id()));
	$this->run   = fn (int $minutes = 10, bool $dryRun = false): array => $this->c->get(OrderReconciler::class)->run($minutes, $dryRun);

	// What the provider answers about a checkout: nothing, unless a test says.
	$this->asked               = [];
	$this->answers             = [];
	$this->fakeProvider->fetch = function (string $sessionRef): ?PaymentEvent {
		$this->asked[] = $sessionRef;

		return ($this->answers[$sessionRef] ?? null)?->__invoke();
	};
});

test('an order the provider says was paid is paid, with all a paid order gets', function (): void {
	$order                   = ($this->waiting)(30);
	$this->answers['sess_1'] = fn (): PaymentEvent => commercePaidEvent($order->id(), $order->grandTotal(), 'session-sess_1-paid');

	$report = ($this->run)();
	$now    = ($this->fresh)($order);

	expect($this->asked)->toBe(['sess_1'])
		->and($now->paymentStatus())->toBe('paid')
		->and($now->paidAt())->not->toBe('')
		->and($now->hasFlag('receiptQueued'))->toBeTrue()
		->and(($this->types)($order))->toContain('payment:succeeded')
		->and($report)->toBe([['number' => $order->number(), 'id' => $order->id(), 'result' => 'paid']]);
});

test('the ledger says the payment was found by asking, not by a webhook', function (): void {
	$order                   = ($this->waiting)(30);
	$this->answers['sess_1'] = fn (): PaymentEvent => commercePaidEvent($order->id(), $order->grandTotal(), 'session-sess_1-paid');
	($this->run)();

	$payment = array_values(array_filter($this->c->get(TransactionLedger::class)->forOrder($order->id()), static fn (array $line): bool => $line['type'] === 'payment'));

	expect($payment[0]['actor'] ?? null)->toBe('reconcile:fake');
});

test('an order whose checkout ran out at the provider is given up on', function (): void {
	$order                   = ($this->waiting)(30);
	$this->answers['sess_1'] = fn (): PaymentEvent => commercePaymentEvent(PaymentEventType::Expired, $order->id(), $order->grandTotal(), 'session-sess_1-expired');

	$report = ($this->run)();

	expect(($this->fresh)($order)->paymentStatus())->toBe('expired')
		->and(($this->fresh)($order)->status())->toBe('canceled')
		->and($report[0]['result'])->toBe('expired');
});

// The provider was asked about this order's own checkout, so its answer is
// about this order, whatever order the answer names or fails to name.
test('an answer that names no order is still this order\'s', function (): void {
	$order                   = ($this->waiting)(30);
	$this->answers['sess_1'] = fn (): PaymentEvent => commercePaymentEvent(PaymentEventType::Expired, '', 0, 'order-sess_1-expired');

	$report = ($this->run)();

	expect(($this->fresh)($order)->paymentStatus())->toBe('expired')
		->and($report[0]['result'])->toBe('expired');
});

test('an answer that names another order does not touch that one', function (): void {
	$order                   = ($this->waiting)(30);
	$other                   = ($this->waiting)(1, 'sess_other');
	$this->answers['sess_1'] = fn (): PaymentEvent => commercePaidEvent($other->id(), $order->grandTotal(), 'session-sess_1-paid');

	($this->run)();

	expect(($this->fresh)($order)->paymentStatus())->toBe('paid')
		->and(($this->fresh)($other)->paymentStatus())->toBe('pending');
});

test('an order the provider has nothing to say about goes on waiting', function (): void {
	$order = ($this->waiting)(30);

	$report = ($this->run)();

	expect(($this->fresh)($order)->paymentStatus())->toBe('pending')
		->and($report[0]['result'])->toBe('waiting');
});

test('an order that only just started is left alone: its webhook may be on its way', function (): void {
	$order = ($this->waiting)(3);

	expect(($this->run)())->toBe([])
		->and($this->asked)->toBe([])
		->and(($this->fresh)($order)->paymentStatus())->toBe('pending');
});

test('how long an order must have waited can be said', function (): void {
	($this->waiting)(3);

	expect(($this->run)(2))->toHaveCount(1)
		->and($this->asked)->toBe(['sess_1']);
});

test('only orders that are waiting are asked about', function (): void {
	$paid = ($this->waiting)(30);
	$this->c->get(PaymentEventProcessor::class)->process(commercePaidEvent($paid->id(), $paid->grandTotal(), 'evt_paid'));

	expect(($this->run)())->toBe([])
		->and($this->asked)->toBe([]);
});

test('a payment of the wrong amount is held for a person, as a webhook\'s would be', function (): void {
	$order                   = ($this->waiting)(30);
	$this->answers['sess_1'] = fn (): PaymentEvent => commercePaidEvent($order->id(), $order->grandTotal() - 100, 'session-sess_1-paid');

	$report = ($this->run)();

	expect(($this->fresh)($order)->paymentStatus())->toBe('review')
		->and($report[0]['result'])->toBe('review');
});

test('running it twice changes nothing the second time', function (): void {
	$order                   = ($this->waiting)(30);
	$this->answers['sess_1'] = fn (): PaymentEvent => commercePaidEvent($order->id(), $order->grandTotal(), 'session-sess_1-paid');
	($this->run)();

	expect(($this->run)())->toBe([])
		->and(array_count_values(($this->types)($order))['payment:succeeded'])->toBe(1);
});

test('one order that cannot be recorded does not stop the rest', function (): void {
	$first                   = ($this->waiting)(40, 'sess_a');
	$second                  = ($this->waiting)(30, 'sess_b');
	$this->answers['sess_a'] = static fn (): PaymentEvent => throw new RuntimeException('the provider is down');
	$this->answers['sess_b'] = fn (): PaymentEvent => commercePaidEvent($second->id(), $second->grandTotal(), 'session-sess_b-paid');

	$report = ($this->run)();

	expect(array_column($report, 'result', 'id'))->toBe([$first->id() => 'error', $second->id() => 'paid'])
		->and(($this->fresh)($first)->paymentStatus())->toBe('pending');
});

describe('an order with no checkout at the provider', function (): void {
	// The request that started it died before the provider's answer was
	// saved. Nobody was sent anywhere to pay, so nothing can pay it.
	test('waits while it is younger than the store keeps a pending order', function (): void {
		$order = ($this->waiting)(60, '');

		$report = ($this->run)();

		expect($this->asked)->toBe([])
			->and(($this->fresh)($order)->paymentStatus())->toBe('pending')
			->and($report[0]['result'])->toBe('waiting');
	});

	test('is given up on once it is older', function (): void {
		$config                                   = $this->c->get(Config::class);
		$config->commerce['pendingOrderTtlHours'] = 2;
		$order                                    = ($this->waiting)(3 * 60, '');

		$report = ($this->run)();

		expect(($this->fresh)($order)->paymentStatus())->toBe('expired')
			->and($report[0]['result'])->toBe('expired');
	});
});

test('a dry run asks the provider and says what it found, and changes nothing', function (): void {
	$order                   = ($this->waiting)(30);
	$this->answers['sess_1'] = fn (): PaymentEvent => commercePaidEvent($order->id(), $order->grandTotal(), 'session-sess_1-paid');

	$report = ($this->run)(10, true);

	expect($report[0]['result'])->toBe('paid')
		->and(($this->fresh)($order)->paymentStatus())->toBe('pending')
		->and(($this->types)($order))->not->toContain('payment:succeeded');
});

describe('tcms commerce:reconcile', function (): void {
	beforeEach(function (): void {
		$totalcms = $this->createStub(TotalCMS::class);
		$totalcms->method('container')->willReturn($this->c);

		$app = new Application();
		$app->addCommand(new CommerceReconcileCommand($totalcms));
		$this->command = new CommandTester($app->find('commerce:reconcile'));

		$this->order             = ($this->waiting)(30);
		$this->answers['sess_1'] = fn (): PaymentEvent => commercePaidEvent($this->order->id(), $this->order->grandTotal(), 'session-sess_1-paid');
	});

	test('records what the provider says and prints it as JSON', function (): void {
		$code = $this->command->execute(['--json' => true]);

		expect($code)->toBe(0)
			->and(json_decode($this->command->getDisplay(), true))->toBe([
				'dryRun' => false,
				'orders' => [['number' => $this->order->number(), 'id' => $this->order->id(), 'result' => 'paid']],
			])
			->and(($this->fresh)($this->order)->paymentStatus())->toBe('paid');
	});

	test('says in plain words what it did', function (): void {
		$this->command->execute([]);

		expect($this->command->getDisplay())->toContain("Order {$this->order->number()}", 'paid');
	});

	test('--dry-run changes nothing and says so', function (): void {
		$this->command->execute(['--dry-run' => true]);

		expect(($this->fresh)($this->order)->paymentStatus())->toBe('pending')
			->and($this->command->getDisplay())->toContain('Dry run');
	});

	test('--minutes says how long an order must have waited', function (): void {
		$this->command->execute(['--minutes' => '45']);

		expect($this->command->getDisplay())->toContain('Nothing to do')
			->and(($this->fresh)($this->order)->paymentStatus())->toBe('pending');
	});

	test('with nothing waiting it says so', function (): void {
		$this->command->execute([]);
		$this->command->execute([]);

		expect($this->command->getDisplay())->toContain('Nothing to do');
	});

	test('an order that could not be checked makes the command fail, so a cron job reports it', function (): void {
		$this->answers['sess_1'] = static fn (): PaymentEvent => throw new RuntimeException('the provider is down');

		expect($this->command->execute([]))->toBe(1);
	});

	test('refuses on a site without Commerce', function (): void {
		bootCommerceStore(false);
		$totalcms = $this->createStub(TotalCMS::class);
		$totalcms->method('container')->willReturn($this->app->getContainer());
		$app = new Application();
		$app->addCommand(new CommerceReconcileCommand($totalcms));
		$command = new CommandTester($app->find('commerce:reconcile'));

		expect($command->execute([]))->toBe(1)
			->and($command->getDisplay())->toContain('Commerce requires');
	});
});

/*
 * A store with no cron line of its own: core registers an automation that
 * asks about waiting orders every quarter of an hour, on the automations
 * cron job (the command or its cron URL).
 */
describe('the store\'s automation', function (): void {
	beforeEach(function (): void {
		$this->config           = $this->c->get(Config::class);
		$this->config->commerce = ['enabled' => true] + $this->config->commerce;

		$this->built      = 0;
		$this->automation = fn (CommerceGateStatus $status = CommerceGateStatus::Allowed): OrderReconcileAutomation => new OrderReconcileAutomation(
			$this->config,
			static function () use ($status): CommerceGate {
				$gate = test()->createStub(CommerceGate::class);
				$gate->method('status')->willReturn($status);

				return $gate;
			},
			function (): OrderReconciler {
				++$this->built;

				return $this->c->get(OrderReconciler::class);
			},
		);

		// The registry is built once, with the settings of that moment: the
		// store's automation is put in as the container makes it.
		$this->key = AutomationRegistry::CORE . ':' . OrderReconcileAutomation::ID;
		$this->c->get(AutomationRegistry::class)->registerCore($this->c->get(OrderReconcileAutomation::class)->definition());
	});

	test('a store has it, every quarter of an hour, and a site with Commerce switched off does not', function (): void {
		$definition = ($this->automation)()->definition();

		expect($definition->id)->toBe('commerce-reconcile')
			->and($definition->triggers)->toBe([['type' => 'schedule', 'cron' => '*/15 * * * *']]);

		$this->config->commerce = ['enabled' => false] + $this->config->commerce;

		expect(($this->automation)()->definition())->toBeNull();
	});

	test('the automations cron job runs it, and the run says what it settled', function (): void {
		$paid                    = ($this->waiting)(30);
		$quiet                   = ($this->waiting)(30, 'sess_2');
		$this->answers['sess_1'] = fn (): PaymentEvent => commercePaidEvent($paid->id(), $paid->grandTotal(), 'session-sess_1-paid');

		$tick = $this->c->get(AutomationTicker::class)->tick();
		$run  = $this->c->get(AutomationRunReader::class)->latestPerAutomation()[$this->key];

		expect($tick['fired'])->toBe([$this->key])
			->and(($this->fresh)($paid)->paymentStatus())->toBe('paid')
			->and(($this->fresh)($quiet)->paymentStatus())->toBe('pending')
			->and($run['status'])->toBe('success')
			->and($run['return'])->toBe(['asked' => 2, 'errors' => 0, 'settled' => [['number' => $paid->number(), 'id' => $paid->id(), 'result' => 'paid']]]);
	});

	test('runs once in a quarter of an hour, however often the cron job comes by', function (): void {
		($this->waiting)(30);
		$ticker = $this->c->get(AutomationTicker::class);
		$ticker->tick();
		$ticker->tick();

		expect($this->asked)->toBe(['sess_1']);

		$this->c->get(AutomationStateStore::class)->recordFire($this->key, '0', date('c', time() - 16 * 60));
		$ticker->tick();

		expect($this->asked)->toBe(['sess_1', 'sess_1']);
	});

	test('Run now on the Automations page runs it at once', function (): void {
		$paid                    = ($this->waiting)(30);
		$this->answers['sess_1'] = fn (): PaymentEvent => commercePaidEvent($paid->id(), $paid->grandTotal(), 'session-sess_1-paid');

		$record = $this->c->get(AutomationRunner::class)->run($this->key, ['type' => 'manual'], []);

		expect($record->status)->toBe('success')
			->and(($this->fresh)($paid)->paymentStatus())->toBe('paid');
	});

	test('a license without Commerce: the run says why, asks nothing and builds nothing', function (): void {
		($this->waiting)(30);

		expect(($this->automation)(CommerceGateStatus::NeedsEntitlement)->run())->toBe(['skipped' => CommerceGateStatus::NeedsEntitlement->refusal()])
			->and($this->asked)->toBe([])
			->and($this->built)->toBe(0);
	});

	test('a provider that is down is counted in the run, which does not fail', function (): void {
		($this->waiting)(30);
		$this->answers['sess_1'] = static fn (): PaymentEvent => throw new RuntimeException('the provider is down');

		expect(($this->automation)()->run())->toBe(['asked' => 1, 'errors' => 1, 'settled' => []]);
	});
});

// A run inside a web request has only so long.
test('a run with a time to stop by asks about nothing once that time has come', function (): void {
	($this->waiting)(30);
	($this->waiting)(30, 'sess_2');

	expect($this->c->get(OrderReconciler::class)->run(10, false, time() - 1))->toBe([])
		->and($this->asked)->toBe([])
		->and($this->c->get(OrderReconciler::class)->run(10, false, time() + 60))->toHaveCount(2);
});
