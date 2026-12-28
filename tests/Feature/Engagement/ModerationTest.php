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
	asTheSite(fn () => seedResponseStatus('product-reviews', $this->id, 'approved'));
	expect(productRating('p1')['total'])->toBe(1);

	putJson(MODERATED_P1, ['value' => 4, 'body' => 'Does the job, mostly.'])->assertOk();

	expect(storedObject('product-reviews', $this->id)['status'])->toBe('pending')
		->and(productRating('p1')['total'])->toBe(0);
});

test('changing only the stars of an approved review keeps it approved', function (): void {
	putJson(MODERATED_P1, ['value' => 4, 'body' => 'Does the job.'])->assertOk();
	asTheSite(fn () => seedResponseStatus('product-reviews', $this->id, 'approved'));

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
	asTheSite(fn () => seedResponseStatus('product-reviews', $this->id, 'pending'));

	putJson(MODERATED_P1, ['value' => 5, 'body' => 'Ruder words.'])->assertOk();

	expect(storedObject('product-reviews', $this->id)['status'])->toBe('pending')
		->and(productRating('p1')['total'])->toBe(0);
});
