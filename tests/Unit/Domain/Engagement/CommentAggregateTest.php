<?php

declare(strict_types=1);

use TotalCMS\Domain\Engagement\Data\CommentAggregate;

/*
 * The numbers stored on a commented object: how many approved comments, and
 * when the newest one was written.
 */

test('counts the comments and keeps the newest date', function (): void {
	$a = CommentAggregate::fromItems([
		['created' => '2026-09-05T14:02:11+00:00'],
		['created' => '2026-09-07T08:00:00+00:00'],
		['created' => '2026-09-06T23:59:59+00:00'],
	]);

	expect($a->toArray())->toBe(['total' => 3, 'latest' => '2026-09-07T08:00:00+00:00']);
});

test('the newest date is by time, not by text', function (): void {
	$a = CommentAggregate::fromItems([
		['created' => '2026-09-05T10:00:00+02:00'],
		['created' => '2026-09-05T09:00:00+00:00'],
	]);

	expect($a->latest)->toBe('2026-09-05T09:00:00+00:00');
});

test('no comments', function (): void {
	expect(CommentAggregate::fromItems([])->toArray())->toBe(['total' => 0, 'latest' => '']);
});

test('a comment with no date still counts', function (): void {
	expect(CommentAggregate::fromItems([['id' => 'c1'], ['created' => 'not a date']])->toArray())->toBe(['total' => 2, 'latest' => '']);
});

test('fromArray reads a stored aggregate back', function (): void {
	$a = CommentAggregate::fromArray(['total' => 42, 'latest' => '2026-09-05T14:02:11+00:00']);

	expect($a->total)->toBe(42)
		->and($a->equals(CommentAggregate::fromArray(['total' => '42', 'latest' => '2026-09-05T14:02:11+00:00'])))->toBeTrue()
		->and($a->equals(CommentAggregate::fromArray([])))->toBeFalse();
});
