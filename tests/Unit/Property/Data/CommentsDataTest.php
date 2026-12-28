<?php

declare(strict_types=1);

use TotalCMS\Domain\Property\Data\CommentsData;
use TotalCMS\Domain\Property\Data\PropertyData;

/*
 * The `comments` property of a commented object: the count the site keeps
 * from the approved comments.
 */

test('a stored aggregate is normalized', function (): void {
	$comments = new CommentsData(['total' => '42', 'latest' => '2026-09-05T14:02:11+00:00', 'extra' => 1]);

	expect($comments)->toBeInstanceOf(PropertyData::class)
		->and($comments->transform())->toBe(['total' => 42, 'latest' => '2026-09-05T14:02:11+00:00']);
});

test('it prints as the count', function (): void {
	expect((string)new CommentsData(['total' => 42, 'latest' => '']))->toBe('42')
		->and((string)new CommentsData())->toBe('0');
});

test('nothing stored stays nothing', function (): void {
	expect(new CommentsData()->transform())->toBe([]);
});

test('a value that is not an aggregate is dropped', function (mixed $value): void {
	expect(new CommentsData($value)->transform())->toBe([]);
})->with([5, 'five', true, null]);

test('a JSON string from a form is read', function (): void {
	expect(new CommentsData('{"total":2,"latest":""}')->transform())->toBe(['total' => 2, 'latest' => '']);
});
