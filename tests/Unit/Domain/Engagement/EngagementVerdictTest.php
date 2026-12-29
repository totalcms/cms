<?php

declare(strict_types=1);

use TotalCMS\Domain\Engagement\Data\EngagementVerdict;

/*
 * What the listeners of a guard event decide about a review or comment that
 * is about to be written. It starts as "go ahead"; any listener may refuse.
 */

test('a verdict starts as not denied', function (): void {
	expect(new EngagementVerdict('Your review was not accepted.')->denied())->toBeFalse();
});

test('deny refuses with the listener\'s message', function (): void {
	$verdict = new EngagementVerdict('Your review was not accepted.');
	$verdict->deny('Only customers who bought this can review it.');

	expect($verdict->denied())->toBeTrue()
		->and($verdict->message())->toBe('Only customers who bought this can review it.');
});

test('deny with no message uses the default', function (string $message): void {
	$verdict = new EngagementVerdict('Your comment was not accepted.');
	$verdict->deny($message);

	expect($verdict->denied())->toBeTrue()
		->and($verdict->message())->toBe('Your comment was not accepted.');
})->with(['', '   ']);

test('the first deny wins', function (): void {
	$verdict = new EngagementVerdict('Your review was not accepted.');
	$verdict->deny('first');
	$verdict->deny('second');
	$verdict->deny();

	expect($verdict->message())->toBe('first');
});

test('each kind has its own default message', function (): void {
	expect(EngagementVerdict::forReview()->message())->toBe('Your review was not accepted.')
		->and(EngagementVerdict::forComment()->message())->toBe('Your comment was not accepted.');
});
