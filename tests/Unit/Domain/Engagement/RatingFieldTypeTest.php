<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\TotalForm;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Data\RatingFieldType;
use TotalCMS\Domain\Schema\Data\SchemaData;

/**
 * Three fields are kept from a reviews collection. They differ only in what
 * a member gives: a like is one tap, a rating is a value on a scale, and a
 * review is that value with a title and words.
 */
test('only a review takes a title and words', function (): void {
	expect(RatingFieldType::Like->takesWords())->toBeFalse()
		->and(RatingFieldType::Rating->takesWords())->toBeFalse()
		->and(RatingFieldType::Reviews->takesWords())->toBeTrue();
});

test('a like is on a scale of one, whatever its settings say', function (mixed $max): void {
	expect(RatingFieldType::Like->scale($max))->toBe(1);
})->with(['nothing set' => [null], 'five' => [5], 'text' => ['10'], 'nonsense' => ['many']]);

test('a rating and a review take their scale from the settings', function (RatingFieldType $type): void {
	expect($type->scale(5))->toBe(5)
		->and($type->scale('10'))->toBe(10)
		->and($type->scale(null))->toBeNull()
		->and($type->scale(0))->toBeNull();
})->with([RatingFieldType::Rating, RatingFieldType::Reviews]);

test('all three fields keep their numbers from reviews', function (string $field): void {
	expect(EngagementKind::ofField($field))->toBe(EngagementKind::Review)
		->and(EngagementKind::Review->fieldTypes())->toContain($field);
})->with(['like', 'rating', 'reviews']);

test('a comments field is the only one kept from comments', function (): void {
	expect(EngagementKind::Comment->fieldTypes())->toBe(['comments'])
		->and(EngagementKind::ofField('comments'))->toBe(EngagementKind::Comment)
		->and(EngagementKind::ofField('text'))->toBeNull();
});

// The property is the same for all three: the aggregate in rating.json. So
// the admin offers each as a field, stores each as a `rating` property, and
// lets nobody but the site write any of them.
test('each field is offered in the admin and stored as a rating property', function (string $field): void {
	expect(TotalForm::FIELDS)->toContain($field)
		->and(TotalForm::FIELD_DEFAULT_TYPE[$field] ?? null)->toBe('rating')
		->and(TotalForm::isKnownFieldType($field))->toBeTrue()
		->and(SchemaData::SERVER_OWNED_FIELDS)->toContain($field);
})->with(['like', 'rating', 'reviews']);
