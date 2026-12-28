<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\FormField\RatingField;
use TotalCMS\Domain\Admin\TotalForm;

/**
 * The rating field in the admin is a card to read, not a control: the site
 * keeps the numbers from the approved reviews, so the form shows them and
 * links to the reviews of this object. A hidden input carries the stored
 * value so the form sends back what it was given.
 */
const RATING_STORED   = ['max' => 5, 'total' => 128, 'sum' => 566, 'average' => 4.42, 'counts' => [2, 5, 14, 23, 84]];
const RATING_SETTINGS = ['max' => 5, 'reviews' => 'product-reviews'];

beforeEach(function (): void {
	// A form stub: the object being edited, or a new one when $id is ''.
	$this->form = function (string $id = 'p1'): TotalForm {
		$form             = $this->createStub(TotalForm::class);
		$form->id         = $id;
		$form->collection = 'products';
		$form->method('isEditMode')->willReturn($id !== '');
		$form->method('baseApi')->willReturn('/base');
		// A stub answers t() with '', not with the English default the real form falls back to.
		$form->method('t')->willReturnCallback(
			fn (string $key, string $default = '', array $params = []): string => $default !== '' ? $default : $key
		);

		return $form;
	};

	$this->card = fn (mixed $value = RATING_STORED, array $settings = RATING_SETTINGS, string $id = 'p1'): string
		=> (new RatingField(form: ($this->form)($id), name: 'rating', label: 'Rating', value: $value, settings: $settings))->build();
});

it('shows the average and the number of reviews', function (): void {
	expect(($this->card)())->toContain('4.42 from 128 reviews');
});

it('draws the stars for the average on the scale', function (): void {
	expect(($this->card)())
		->toContain('class="engagement-stars"')
		->toContain('--rating: 4.42; --rating-max: 5')
		->toContain('aria-label="4.42 of 5"');
});

it('draws one histogram bar per value of the scale, the highest first', function (): void {
	$html = ($this->card)();

	expect(substr_count($html, 'class="engagement-bar"'))->toBe(5);

	preg_match_all('~<li class="engagement-bar-row">.*?<span class="engagement-bar-label">(\d+)</span>.*?<span class="engagement-bar-count">(\d+)</span>~s', $html, $rows);
	expect($rows[1])->toBe(['5', '4', '3', '2', '1'])
		->and($rows[2])->toBe(['84', '23', '14', '5', '2']);
});

it('sizes each bar by its share of the reviews', function (): void {
	// 84 of 128 is 65.6%; a value nobody chose has an empty bar.
	expect(($this->card)())->toContain('--share: 65.6%')
		->and(($this->card)(['max' => 5, 'total' => 1, 'sum' => 5, 'average' => 5, 'counts' => [0, 0, 0, 0, 1]]))
		->toContain('--share: 0%')
		->toContain('--share: 100%');
});

it('links to the reviews of this object', function (): void {
	expect(($this->card)())->toContain('<a class="engagement-link" href="/base/admin/collections/product-reviews?include=targetCollection%3Aproducts%2CtargetId%3Ap1">View reviews</a>');
});

it('carries the stored value in a hidden input, so the form sends back what it was given', function (): void {
	$html = ($this->card)();

	expect($html)->toContain('type="hidden"')->toContain('name="rating"')
		->toContain('value="' . htmlspecialchars((string)json_encode(RATING_STORED), ENT_QUOTES, 'UTF-8') . '"');
});

it('says one review in the singular', function (): void {
	expect(($this->card)(['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4, 'counts' => [0, 0, 0, 1, 0]]))
		->toContain('4 from 1 review<');
});

it('says so when nothing is rated yet, and still links to the reviews waiting', function (): void {
	$html = ($this->card)('');

	expect($html)->toContain('No reviews yet')
		->toContain('href="/base/admin/collections/product-reviews?include=targetCollection%3Aproducts%2CtargetId%3Ap1"')
		->not->toContain('engagement-bar')
		->not->toContain('engagement-stars');
});

it('says the field is not set up when the collection names no reviews collection', function (): void {
	$html = ($this->card)(RATING_STORED, ['max' => 5]);

	expect($html)->toContain('Ratings are not set up for this collection')
		->not->toContain('engagement-link')
		->not->toContain('engagement-stars');
});

it('says the field is not set up when the scale is missing', function (): void {
	expect(($this->card)(RATING_STORED, ['reviews' => 'product-reviews']))
		->toContain('Ratings are not set up for this collection');
});

it('has no link and no numbers on a new object, even when the form was filled from a copy', function (): void {
	$html = ($this->card)(RATING_STORED, RATING_SETTINGS, '');

	expect($html)->toContain('No reviews yet')
		->not->toContain('engagement-link')
		->not->toContain('4.42')
		->not->toContain('&quot;total&quot;');
});

it('counts likes on a scale of one, with no stars and no bars', function (): void {
	$html = ($this->card)(['max' => 1, 'total' => 12, 'sum' => 12, 'average' => 1, 'counts' => [12]], ['max' => 1, 'reviews' => 'product-reviews']);

	expect($html)->toContain('12 likes')
		->toContain('View reviews')
		->not->toContain('engagement-stars')
		->not->toContain('engagement-bar');
});

it('says one like in the singular', function (): void {
	expect(($this->card)(['max' => 1, 'total' => 1, 'sum' => 1, 'average' => 1, 'counts' => [1]], ['max' => 1, 'reviews' => 'product-reviews']))
		->toContain('1 like<');
});

it('writes the scale beside the average above ten, with no stars and no bars', function (): void {
	$html = ($this->card)(['max' => 20, 'total' => 3, 'sum' => 44, 'average' => 14.67], ['max' => 20, 'reviews' => 'product-reviews']);

	expect($html)->toContain('14.67 of 20 from 3 reviews')
		->not->toContain('engagement-stars')
		->not->toContain('engagement-bar');
});

it('reads a value that arrives as JSON text', function (): void {
	expect(($this->card)((string)json_encode(RATING_STORED)))->toContain('4.42 from 128 reviews');
});

it('keeps its label and help text', function (): void {
	$html = (new RatingField(form: ($this->form)(), name: 'rating', label: 'Rating', help: 'Kept from the reviews', value: RATING_STORED, settings: RATING_SETTINGS))->build();

	expect($html)->toContain('Rating')->toContain('Kept from the reviews')
		->toContain('data-type="rating"')
		->toContain('rating-field');
});

it('is a field type the admin knows, listed under Engagement Fields', function (): void {
	expect(TotalForm::isKnownFieldType('rating'))->toBeTrue()
		->and(TotalForm::isKnownFieldType('comments'))->toBeTrue()
		->and(TotalForm::FIELDS)->toContain('rating', 'comments')
		->and(TotalForm::getFieldsByType()['Engagement Fields'] ?? null)->toBe(['comments', 'like', 'rating', 'reviews']);
});

// ─── The same card under its two other names ─────────────────────────────

it('counts likes for a like field, which has no max to set', function (): void {
	$field = new TotalCMS\Domain\Admin\FormField\LikeField(form: ($this->form)(), name: 'likes', label: 'Likes', value: ['max' => 1, 'total' => 12, 'sum' => 12, 'average' => 1, 'counts' => [12]], settings: ['reviews' => 'post-likes']);
	$html  = $field->build();

	expect($html)->toContain('12 likes')
		->toContain('like-field')
		->not->toContain('not set up')
		->not->toContain('class="engagement-stars"');
});

it('keeps a like on a scale of one whatever max its settings carry', function (): void {
	$field = new TotalCMS\Domain\Admin\FormField\LikeField(form: ($this->form)(), name: 'likes', label: 'Likes', value: ['max' => 1, 'total' => 2, 'sum' => 2, 'average' => 1], settings: ['max' => 5, 'reviews' => 'post-likes']);

	expect($field->build())->toContain('2 likes')->not->toContain('class="engagement-stars"');
});

it('shows a reviews field as the rating card', function (): void {
	$field = new TotalCMS\Domain\Admin\FormField\ReviewsField(form: ($this->form)(), name: 'reviews', label: 'Reviews', value: RATING_STORED, settings: RATING_SETTINGS);

	expect($field->build())->toContain('4.42 from 128 reviews')
		->toContain('reviews-field')
		->toContain('class="engagement-stars"');
});

it('speaks of likes, not reviews, on a like field', function (): void {
	$like = fn (mixed $value, array $settings): string => (new TotalCMS\Domain\Admin\FormField\LikeField(form: ($this->form)(), name: 'likes', label: 'Likes', value: $value, settings: $settings))->build();

	expect($like([], ['reviews' => 'post-likes']))->toContain('No likes yet')->toContain('>View likes</a>')->not->toContain('reviews yet')
		->and($like([], []))->toContain('Likes are not set up for this collection');
});

