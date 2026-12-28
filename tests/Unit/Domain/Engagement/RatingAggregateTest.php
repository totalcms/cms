<?php

declare(strict_types=1);

use TotalCMS\Domain\Engagement\Data\RatingAggregate;

/*
 * The numbers stored on a rated object: how many approved reviews, their sum,
 * the average to two places and, for a scale of up to ten, how many gave each
 * value.
 */

test('fromValues builds sum, rounded average and histogram', function (): void {
	$a = RatingAggregate::fromValues(5, [5, 4, 4, 3]);

	expect($a->toArray())->toBe(['max' => 5, 'total' => 4, 'sum' => 16, 'average' => 4.0, 'counts' => [0, 0, 1, 2, 1]]);
});

test('average rounds to two places', function (): void {
	expect(RatingAggregate::fromValues(5, [5, 4, 4])->average)->toBe(4.33);
});

test('no counts above max 10', function (): void {
	expect(RatingAggregate::fromValues(100, [70])->toArray())->toBe(['max' => 100, 'total' => 1, 'sum' => 70, 'average' => 70.0]);
});

test('max 10 still has counts', function (): void {
	expect(RatingAggregate::fromValues(10, [10])->counts)->toHaveCount(10);
});

test('max 1 is a like counter', function (): void {
	expect(RatingAggregate::fromValues(1, [1, 1])->toArray()['counts'])->toBe([2]);
});

test('clamps values above max', function (): void {
	$a = RatingAggregate::fromValues(5, [10, 1]);

	expect($a->sum)->toBe(6)->and($a->counts)->toHaveCount(5)->and($a->counts[4])->toBe(1)->and($a->counts[0])->toBe(1);
});

test('clamps values below 1', function (): void {
	$a = RatingAggregate::fromValues(5, [0, -3]);

	expect($a->sum)->toBe(2)->and($a->counts[0])->toBe(2);
});

test('empty aggregate', function (): void {
	expect(RatingAggregate::empty(5)->toArray())->toBe(['max' => 5, 'total' => 0, 'sum' => 0, 'average' => 0.0, 'counts' => [0, 0, 0, 0, 0]])
		->and(RatingAggregate::fromValues(5, [])->equals(RatingAggregate::empty(5)))->toBeTrue();
});

test('fromArray reads a stored aggregate back', function (): void {
	$stored = ['max' => 5, 'total' => 4, 'sum' => 16, 'average' => 4, 'counts' => [0, 0, 1, 2, 1]];

	expect(RatingAggregate::fromArray($stored, 5)->equals(RatingAggregate::fromValues(5, [5, 4, 4, 3])))->toBeTrue();
});

test('a stored aggregate with nothing in it is the empty one for the field max', function (): void {
	expect(RatingAggregate::fromArray([], 5)->equals(RatingAggregate::empty(5)))->toBeTrue();
});

test('a stored aggregate on another scale is not equal', function (): void {
	$onTen = RatingAggregate::fromArray(['max' => 10, 'total' => 1, 'sum' => 4, 'average' => 4.0], 5);

	expect($onTen->max)->toBe(10)
		->and($onTen->equals(RatingAggregate::fromValues(5, [4])))->toBeFalse();
});

test('a different histogram is not equal', function (): void {
	expect(RatingAggregate::fromValues(5, [1, 5])->equals(RatingAggregate::fromValues(5, [3, 3])))->toBeFalse();
});

test('junk in a stored aggregate does not throw', function (): void {
	$a = RatingAggregate::fromArray(['max' => 'five', 'total' => '2', 'sum' => null, 'average' => 'x', 'counts' => 'no'], 5);

	expect($a->max)->toBe(5)->and($a->total)->toBe(2)->and($a->sum)->toBe(0)->and($a->counts)->toBeNull();
});

test('a stored aggregate never has a scale below 1', function (): void {
	expect(RatingAggregate::fromArray(['total' => 1, 'sum' => 1, 'average' => 1.0], 0)->max)->toBe(1);
});
