<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TotalCMS\Domain\Engagement\Data\EngagementVerdict;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Payload\EngagementWritePayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;

/*
 * `ratings.before_write` and `comments.before_write`: the question put to
 * extensions before a review or comment is written. A listener answers by
 * denying the verdict it is handed.
 */

function reviewWritePayload(EngagementVerdict $verdict, string $operation = 'save'): EngagementWritePayload
{
	return new EngagementWritePayload(
		operation: $operation,
		collection: 'product-reviews',
		targetCollection: 'products',
		targetId: 'pro-pack',
		userCollection: 'members',
		userId: 'jo',
		data: ['value' => 4, 'title' => 'Good', 'body' => 'Works'],
		existing: null,
		verdict: $verdict,
	);
}

test('the payload has exactly the documented keys', function (): void {
	$verdict = EngagementVerdict::forReview();

	expect(reviewWritePayload($verdict)->toArray())->toBe([
		'operation'        => 'save',
		'collection'       => 'product-reviews',
		'targetCollection' => 'products',
		'targetId'         => 'pro-pack',
		'userCollection'   => 'members',
		'userId'           => 'jo',
		'data'             => ['value' => 4, 'title' => 'Good', 'body' => 'Works'],
		'existing'         => null,
		'verdict'          => $verdict,
	]);
});

test('the stored object travels on an update or delete', function (): void {
	$payload = new EngagementWritePayload('delete', 'product-reviews', 'products', 'pro-pack', 'members', 'jo', [], ['id' => 'r1', 'value' => 4], EngagementVerdict::forReview());

	expect($payload->toArray()['existing'])->toBe(['id' => 'r1', 'value' => 4])
		->and($payload->toArray()['operation'])->toBe('delete');
});

test('a listener that denies is heard by the code that asked', function (): void {
	$events = new EventDispatcher(new NullLogger());
	$events->listen(CoreEvent::RATINGS_BEFORE_WRITE, static function (array $p): void {
		if ($p['operation'] === 'save' && $p['userId'] === 'jo') {
			$p['verdict']->deny('x');
		}
	});

	$verdict = EngagementVerdict::forReview();
	$events->dispatch(CoreEvent::RATINGS_BEFORE_WRITE, reviewWritePayload($verdict));

	expect($verdict->denied())->toBeTrue()
		->and($verdict->message())->toBe('x');
});

test('with no listener the write goes ahead', function (): void {
	$verdict = EngagementVerdict::forComment();
	new EventDispatcher(new NullLogger())->dispatch(CoreEvent::COMMENTS_BEFORE_WRITE, reviewWritePayload($verdict, 'create'));

	expect($verdict->denied())->toBeFalse();
});

test('a listener that throws does not deny', function (): void {
	// The dispatcher logs and skips it: listener authors are told to catch
	// their own failures and deny.
	$events = new EventDispatcher(new NullLogger());
	$events->listen(CoreEvent::RATINGS_BEFORE_WRITE, static fn (array $p) => throw new RuntimeException('boom'));
	$events->listen(CoreEvent::RATINGS_BEFORE_WRITE, static fn (array $p) => null);

	$verdict = EngagementVerdict::forReview();
	$events->dispatch(CoreEvent::RATINGS_BEFORE_WRITE, reviewWritePayload($verdict));

	expect($verdict->denied())->toBeFalse();
});

test('the guard events are named, and are not ordinary events', function (): void {
	expect(CoreEvent::RATINGS_BEFORE_WRITE)->toBe('ratings.before_write')
		->and(CoreEvent::COMMENTS_BEFORE_WRITE)->toBe('comments.before_write')
		->and(CoreEvent::GUARD)->toBe(['ratings.before_write', 'comments.before_write'])
		->and(array_intersect(CoreEvent::ALL, CoreEvent::GUARD))->toBe([])
		->and(array_column(CoreEvent::options(), 'value'))->not->toContain('ratings.before_write', 'comments.before_write');
});
