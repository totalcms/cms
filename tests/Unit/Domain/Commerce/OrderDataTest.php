<?php

declare(strict_types=1);

use TotalCMS\Domain\Commerce\Order\Data\OrderData;

// The two questions the rest of the store asks about an order's payment.
// They differ on purpose, and only for an order in dispute: the store still
// holds its money, so its buyer keeps the group they bought, but downloads
// stop until the dispute is settled.

it('says whether the store holds money for the order, and whether it is paid with no dispute', function (string $payment, bool $holds, bool $undisputed): void {
	$order = new OrderData(['id' => 'o1', 'paymentStatus' => $payment]);

	expect($order->holdsPayment())->toBe($holds)
		->and($order->paidUndisputed())->toBe($undisputed)
		->and(in_array($payment, OrderData::HOLDS_PAYMENT, true))->toBe($holds);
})->with([
	['pending', false, false],
	['failed', false, false],
	['expired', false, false],
	['review', false, false],
	['paid', true, true],
	['partially_refunded', true, true],
	['disputed', true, false],
	['refunded', false, false],
]);

it('was given up when its status says canceled, whatever the payment status reads', function (string $payment, string $status, bool $givenUp): void {
	expect(commerceOrder(3998, $payment, ['status' => $status])->wasGivenUp())->toBe($givenUp);
})->with([
	'canceled before anyone paid'        => ['expired', 'canceled', true],
	'refunded while held for review'     => ['refunded', 'canceled', true],
	'paid late, waiting for staff'       => ['review', 'canceled', true],
	'still waiting to be paid'           => ['pending', 'open', false],
	'paid'                               => ['paid', 'open', false],
	'paid, delivered and then refunded'  => ['refunded', 'completed', false],
]);

