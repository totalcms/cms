<?php

declare(strict_types=1);

use TotalCMS\Domain\Session\Service\Flash;

// Flash messages live under one key of the session's own values, so they
// travel with the session and a page shows each one once.

test('a message added is kept in the session values under _flash', function (): void {
	$values = [];
	$flash  = new Flash($values);

	$flash->add('error', 'No such user');
	$flash->add('error', 'Try again');

	expect($values)->toBe(['_flash' => ['error' => ['No such user', 'Try again']]])
		->and($flash->has('error'))->toBeTrue()
		->and($flash->has('notice'))->toBeFalse();
});

test('reading a key gives its messages once', function (): void {
	$values = [];
	$flash  = new Flash($values);
	$flash->add('error', 'No such user');
	$flash->add('notice', 'Saved');

	expect($flash->get('error'))->toBe(['No such user'])
		->and($flash->get('error'))->toBe([])
		->and($flash->has('notice'))->toBeTrue();
});

test('reading everything gives every key once', function (): void {
	$values = ['cart' => [1]];
	$flash  = new Flash($values);
	$flash->set('notice', ['Saved', 'Sent']);
	$flash->add('error', 'No such user');

	expect($flash->all())->toBe(['notice' => ['Saved', 'Sent'], 'error' => ['No such user']])
		->and($flash->all())->toBe([])
		->and($values)->toBe(['cart' => [1]]);
});

test('clear removes the messages and nothing else', function (): void {
	$values = ['cart' => [1]];
	$flash  = new Flash($values);
	$flash->add('error', 'No such user');

	$flash->clear();

	expect($values)->toBe(['cart' => [1]]);
});

test('messages another request left are read from the session values', function (): void {
	$values = ['_flash' => ['notice' => ['Saved']]];

	expect((new Flash($values))->get('notice'))->toBe(['Saved']);
});

test('a _flash value that is not a list of messages reads as none', function (): void {
	$values = ['_flash' => 'broken'];
	$flash  = new Flash($values);

	expect($flash->has('notice'))->toBeFalse()
		->and($flash->all())->toBe([]);
});
