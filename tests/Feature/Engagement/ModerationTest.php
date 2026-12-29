<?php

declare(strict_types=1);

use TotalCMS\Domain\Engagement\Service\ReviewId;

use function TotalCMS\Slim\Pest\patchJson;
use function TotalCMS\Slim\Pest\putJson;

/**
 * On a moderated rating field, a review with words waits for a moderator;
 * stars alone never do. Only approved reviews are counted.
 */
const MODERATED_P1 = '/api/ratings/product-reviews/products/p1';

beforeEach(function (): void {
	bootEngagementSite();
	engagementFieldSettings('rating', ['moderate' => true]);
	signInMember();
	$this->id = ReviewId::derive('products', 'p1', 'auth', 'editor-user-test-com');
});

test('a review with words waits for approval and is not counted', function (array $text): void {
	$json = responseJson(putJson(MODERATED_P1, ['value' => 4] + $text));

	expect(storedObject('product-reviews', $this->id)['status'])->toBe('pending')
		->and($json['review']['status'])->toBe('pending')
		->and($json['aggregate']['total'])->toBe(0)
		->and(productRating('p1')['total'] ?? 0)->toBe(0);
})->with([
	'a title' => [['title' => 'Solid']],
	'a body'  => [['body' => 'Does the job.']],
	'both'    => [['title' => 'Solid', 'body' => 'Does the job.']],
]);

test('stars alone are approved at once', function (): void {
	putJson(MODERATED_P1, ['value' => 4, 'title' => '  ', 'body' => ''])->assertOk();

	expect(storedObject('product-reviews', $this->id)['status'])->toBe('approved')
		->and(productRating('p1')['total'])->toBe(1);
});

test('a moderator approves through the generic API, and the review is counted', function (): void {
	putJson(MODERATED_P1, ['value' => 4, 'body' => 'Does the job.'])->assertOk();
	signInAs(test()->keptApp, 'admin-user-test-com', 'auth');

	patchJson("/api/collections/product-reviews/{$this->id}", ['status' => 'approved'])->assertOk();

	expect(productRating('p1'))->toEqual(['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4.0, 'counts' => [0, 0, 0, 1, 0]]);
});

test('changing the words of an approved review sends it back', function (): void {
	putJson(MODERATED_P1, ['value' => 4, 'body' => 'Does the job.'])->assertOk();
	asTheSite(fn () => seedEngagementStatus('product-reviews', $this->id, 'approved'));
	expect(productRating('p1')['total'])->toBe(1);

	putJson(MODERATED_P1, ['value' => 4, 'body' => 'Does the job, mostly.'])->assertOk();

	expect(storedObject('product-reviews', $this->id)['status'])->toBe('pending')
		->and(productRating('p1')['total'])->toBe(0);
});

test('changing only the stars of an approved review keeps it approved', function (): void {
	putJson(MODERATED_P1, ['value' => 4, 'body' => 'Does the job.'])->assertOk();
	asTheSite(fn () => seedEngagementStatus('product-reviews', $this->id, 'approved'));

	putJson(MODERATED_P1, ['value' => 2])->assertOk();
	putJson(MODERATED_P1, ['value' => 3, 'body' => 'Does the job.'])->assertOk();

	expect(storedObject('product-reviews', $this->id)['status'])->toBe('approved')
		->and(productRating('p1'))->toEqual(['max' => 5, 'total' => 1, 'sum' => 3, 'average' => 3.0, 'counts' => [0, 0, 1, 0, 0]]);
});

test('changing only the stars of a pending review keeps it pending', function (): void {
	putJson(MODERATED_P1, ['value' => 4, 'body' => 'Does the job.'])->assertOk();

	putJson(MODERATED_P1, ['value' => 1])->assertOk();

	expect(storedObject('product-reviews', $this->id))->toMatchArray(['status' => 'pending', 'value' => 1]);
});

test('taking the words out of a pending review approves it', function (): void {
	putJson(MODERATED_P1, ['value' => 4, 'body' => 'Does the job.'])->assertOk();

	putJson(MODERATED_P1, ['value' => 4, 'body' => ''])->assertOk();

	expect(storedObject('product-reviews', $this->id)['status'])->toBe('approved')
		->and(productRating('p1')['total'])->toBe(1);
});

test('without moderation, a review a moderator hid stays hidden when its author edits it', function (): void {
	engagementFieldSettings('rating', ['moderate' => false]);
	putJson(MODERATED_P1, ['value' => 4, 'body' => 'Rude words.'])->assertOk();
	expect(storedObject('product-reviews', $this->id)['status'])->toBe('approved');
	asTheSite(fn () => seedEngagementStatus('product-reviews', $this->id, 'pending'));

	putJson(MODERATED_P1, ['value' => 5, 'body' => 'Ruder words.'])->assertOk();

	expect(storedObject('product-reviews', $this->id)['status'])->toBe('pending')
		->and(productRating('p1')['total'])->toBe(0);
});

// --- holding low ratings ----------------------------------------------------

describe('with moderateBelow, a low rating waits whatever it says', function (): void {
	beforeEach(function (): void {
		engagementFieldSettings('rating', ['moderate' => false, 'moderateBelow' => 3]);
	});

	test('a rating under the line waits and is not counted', function (array $review): void {
		$json = responseJson(putJson(MODERATED_P1, $review));

		expect(storedObject('product-reviews', $this->id)['status'])->toBe('pending')
			->and($json['review']['status'])->toBe('pending')
			->and(productRating('p1')['total'] ?? 0)->toBe(0);
	})->with([
		'one star, no words' => [['value' => 1]],
		'two stars, words'   => [['value' => 2, 'body' => 'Arrived broken.']],
	]);

	test('a rating on or over the line is approved at once, words and all', function (int $value): void {
		putJson(MODERATED_P1, ['value' => $value, 'body' => 'Does the job.'])->assertOk();

		expect(storedObject('product-reviews', $this->id)['status'])->toBe('approved')
			->and(productRating('p1')['total'])->toBe(1);
	})->with([3, 5]);

	test('raising a held rating over the line approves it', function (): void {
		putJson(MODERATED_P1, ['value' => 2, 'body' => 'Arrived broken.'])->assertOk();

		putJson(MODERATED_P1, ['value' => 4, 'body' => 'Arrived broken.'])->assertOk();

		expect(storedObject('product-reviews', $this->id)['status'])->toBe('approved')
			->and(productRating('p1')['total'])->toBe(1);
	});

	test('lowering an approved rating under the line sends it back', function (): void {
		putJson(MODERATED_P1, ['value' => 5])->assertOk();
		expect(productRating('p1')['total'])->toBe(1);

		putJson(MODERATED_P1, ['value' => 1])->assertOk();

		expect(storedObject('product-reviews', $this->id)['status'])->toBe('pending')
			->and(productRating('p1')['total'])->toBe(0);
	});

	test('a low review a moderator approved stays approved until its author changes it', function (): void {
		putJson(MODERATED_P1, ['value' => 2, 'body' => 'Arrived broken.'])->assertOk();
		asTheSite(fn () => seedEngagementStatus('product-reviews', $this->id, 'approved'));

		putJson(MODERATED_P1, ['value' => 2, 'body' => 'Arrived broken.'])->assertOk();
		expect(storedObject('product-reviews', $this->id)['status'])->toBe('approved');

		putJson(MODERATED_P1, ['value' => 2, 'body' => 'Arrived broken, and nobody answers.'])->assertOk();

		expect(storedObject('product-reviews', $this->id)['status'])->toBe('pending')
			->and(productRating('p1')['total'])->toBe(0);
	});

	test('a review a moderator hid for another reason stays hidden', function (): void {
		putJson(MODERATED_P1, ['value' => 5, 'body' => 'Rude words.'])->assertOk();
		asTheSite(fn () => seedEngagementStatus('product-reviews', $this->id, 'pending'));

		putJson(MODERATED_P1, ['value' => 4, 'body' => 'Rude words.'])->assertOk();

		expect(storedObject('product-reviews', $this->id)['status'])->toBe('pending');
	});

	test('where words are moderated too, raising the rating does not let unread words through', function (): void {
		engagementFieldSettings('rating', ['moderate' => true, 'moderateBelow' => 3]);
		putJson(MODERATED_P1, ['value' => 1, 'body' => 'Arrived broken.'])->assertOk();

		putJson(MODERATED_P1, ['value' => 5, 'body' => 'Arrived broken.'])->assertOk();
		expect(storedObject('product-reviews', $this->id)['status'])->toBe('pending');

		putJson(MODERATED_P1, ['value' => 5, 'body' => ''])->assertOk();
		expect(storedObject('product-reviews', $this->id)['status'])->toBe('approved');
	});

	test('a line of 1 or less, or one that is not a number, holds nothing', function (mixed $below): void {
		engagementFieldSettings('rating', ['moderateBelow' => $below]);

		putJson(MODERATED_P1, ['value' => 1])->assertOk();

		expect(storedObject('product-reviews', $this->id)['status'])->toBe('approved');
	})->with([0, 1, -2, 'low', true, null]);
});
