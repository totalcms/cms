<?php

declare(strict_types=1);

use TotalCMS\Domain\Property\Data\PropertyData;
use TotalCMS\Domain\Property\Data\RatingData;

/*
 * The `rating` property of a rated object: the aggregate the site keeps from
 * the approved reviews.
 */

test('a stored aggregate is normalized', function (): void {
	$rating = new RatingData(['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4]);

	expect($rating)->toBeInstanceOf(PropertyData::class)
		->and($rating->transform())->toBe(['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4.0]);
});

test('the histogram is kept', function (): void {
	$stored = ['max' => 5, 'total' => 2, 'sum' => 9, 'average' => 4.5, 'counts' => [0, 0, 0, 1, 1]];

	expect(new RatingData($stored)->transform())->toBe($stored);
});

test('it prints as the average with two decimals', function (): void {
	expect((string)new RatingData(['max' => 5, 'total' => 3, 'sum' => 13, 'average' => 4.33]))->toBe('4.33')
		->and((string)new RatingData(['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4]))->toBe('4.00')
		->and((string)new RatingData())->toBe('0.00');
});

test('nothing stored stays nothing', function (): void {
	expect(new RatingData()->transform())->toBe([])
		->and(new RatingData([], ['max' => 5])->transform())->toBe([]);
});

test('a missing max comes from the field settings', function (): void {
	expect(new RatingData(['total' => 1, 'sum' => 4, 'average' => 4.0], ['max' => 5])->transform()['max'])->toBe(5);
});

test('a value that is not an aggregate is dropped', function (mixed $value): void {
	expect(new RatingData($value, ['max' => 5])->transform())->toBe([]);
})->with([5, 'five', true, null]);

test('a JSON string from a form is read', function (): void {
	expect(new RatingData('{"max":5,"total":1,"sum":4,"average":4}')->transform())->toBe(['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4.0]);
});

test('the settings are kept', function (): void {
	expect(new RatingData([], ['max' => 5, 'reviews' => 'product-reviews'])->settings)->toBe(['max' => 5, 'reviews' => 'product-reviews']);
});
