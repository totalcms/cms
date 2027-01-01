<?php

declare(strict_types=1);

use TotalCMS\Domain\Engagement\Data\EngagementFlash;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Twig\Adapter\RatingTwigAdapter;

/**
 * `cms.rating`: an object's rating in a site's own templates, and the form
 * a member rates it with. Nothing here throws into a page.
 */
beforeEach(function (): void {
	bootEngagementSite();
	signOutOfEngagementSite();
});

function rating(): RatingTwigAdapter
{
	return engagementService(RatingTwigAdapter::class);
}

const EMPTY_PAGE = ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 0, 'hasMore' => false];

// --- the numbers ------------------------------------------------------------

test('the numbers of an object the template already holds', function (): void {
	$product = ['id' => 'p1', 'rating' => ['max' => 5, 'total' => 12, 'sum' => 53, 'average' => 4.42, 'counts' => [0, 1, 1, 2, 8]]];

	expect(rating()->average('products', $product))->toBe(4.42)
		->and(rating()->count('products', $product))->toBe(12)
		->and(rating()->histogram('products', $product))->toBe([0, 1, 1, 2, 8]);
});

test('the numbers of an object named by its id', function (): void {
	seedReview('r1', ['value' => 5, 'user' => 'a']);
	seedReview('r2', ['value' => 4, 'user' => 'b']);
	seedReview('r3', ['value' => 1, 'user' => 'c', 'status' => 'pending']);

	expect(rating()->average('products', 'p1'))->toBe(4.5)
		->and(rating()->count('products', 'p1'))->toBe(2)
		->and(rating()->histogram('products', 'p1'))->toBe([0, 0, 0, 1, 1]);
});

test('an object nobody has rated', function (): void {
	expect(rating()->average('products', 'p2'))->toBe(0.0)
		->and(rating()->count('products', 'p2'))->toBe(0)
		->and(rating()->histogram('products', 'p2'))->toBe([0, 0, 0, 0, 0]);
});

test('a scale too long for a histogram has none', function (): void {
	engagementFieldSettings('rating', ['max' => 20]);

	expect(rating()->histogram('products', 'p1'))->toBe([]);
});

// --- the breakdown ----------------------------------------------------------

test('the breakdown is a row per rating, the highest first, with its share and its count', function (): void {
	$product = ['id' => 'p1', 'rating' => ['max' => 5, 'total' => 12, 'sum' => 53, 'average' => 4.42, 'counts' => [0, 1, 1, 2, 8]]];

	$html = rating()->breakdown('products', $product);

	expect($html)->toContain('<div class="cms-rating-breakdown">')
		->and(substr_count($html, 'class="cms-rating-breakdown-row'))->toBe(5)
		->and($html)->toContain('aria-label="5 of 5: 8 reviews"')
		->and($html)->toContain('aria-label="2 of 5: 1 review"')
		->and($html)->toContain('style="width: 66.7%"')
		->and($html)->toContain('<span class="cms-rating-breakdown-count" aria-hidden="true">8</span>')
		->and($html)->toContain('cms-rating-breakdown-row cms-rating-breakdown-empty" role="img" aria-label="1 of 5: 0 reviews"')
		->and(strpos($html, '5 of 5'))->toBeLessThan(strpos($html, '1 of 5'))
		// An overview only: nothing to press until the page names its list.
		->and($html)->not->toContain('<form')
		->and($html)->not->toContain('<input');
});

test('with the page\'s list named, the breakdown is a filter that fetches the list for one rating', function (): void {
	$product = ['id' => 'p1', 'rating' => ['max' => 5, 'total' => 12, 'sum' => 53, 'average' => 4.42, 'counts' => [0, 1, 1, 2, 8]]];

	$html = rating()->breakdown('products', $product, ['target' => '#review-list', 'template' => 'reviews/item', 'limit' => 5, 'sort' => 'created:desc']);

	expect($html)->toContain('<form class="cms-rating-breakdown cms-rating-filter" role="group" aria-label="Filter reviews by rating"')
		->and($html)->toContain('hx-get="/api/ratings/product-reviews/products/p1/list" hx-trigger="change" hx-target="#review-list" hx-swap="innerHTML"')
		->and($html)->toContain('<input type="hidden" name="template" value="reviews/item">')
		->and($html)->toContain('<input type="hidden" name="limit" value="5">')
		->and($html)->toContain('<input type="hidden" name="sort" value="created:desc">')
		->and($html)->toContain('<input type="radio" name="value" value="5" aria-label="5 of 5: 8 reviews">')
		// A rating nobody gave has nothing to list.
		->and($html)->toContain('<input type="radio" name="value" value="1" aria-label="1 of 5: 0 reviews" disabled>')
		->and($html)->toContain('<input type="radio" name="value" value="" checked> <span>All reviews</span>')
		->and(rating()->breakdown('products', $product, ['target' => '#review-list', 'allLabel' => 'Show all']))->toContain('<span>Show all</span>');
});

test('the selector of the list cannot carry markup', function (): void {
	$product = ['id' => 'p1', 'rating' => ['max' => 5, 'total' => 1, 'sum' => 5, 'average' => 5.0, 'counts' => [0, 0, 0, 0, 1]]];

	$html = rating()->breakdown('products', $product, ['target' => '"><script>alert(1)</script>']);

	expect($html)->not->toContain('<script>')
		->and($html)->toContain('hx-target="&quot;&gt;&lt;script&gt;');
});

test('there is no breakdown where there is nothing to break down', function (): void {
	// Nobody rated it; a scale too long to keep a count per value; a like.
	expect(rating()->breakdown('products', 'p2'))->toBe('')
		->and(rating()->breakdown('products', ['id' => 'p1', 'rating' => ['max' => 20, 'total' => 3, 'sum' => 40, 'average' => 13.33]]))->toBe('')
		->and(rating()->breakdown('products', ['id' => 'p1', 'rating' => ['max' => 1, 'total' => 4, 'sum' => 4, 'average' => 1.0, 'counts' => [4]]]))->toBe('');

	seedReview('r1', ['value' => 5, 'user' => 'a']);
	expect(rating()->breakdown('products', 'p1'))->toContain('5 of 5: 1 review');
});

test('the reviews of one rating', function (): void {
	seedReview('r1', ['value' => 5, 'user' => 'a']);
	seedReview('r2', ['value' => 4, 'user' => 'b']);
	seedReview('r3', ['value' => 5, 'user' => 'c']);

	$page = rating()->reviews('products', 'p1', ['value' => 5]);

	expect($page['total'])->toBe(2)
		->and(array_unique(array_column($page['items'], 'value')))->toBe([5])
		->and(html_entity_decode(rating()->reviewsUrl('products', 'p1', ['value' => 5, 'page' => 2])))->toContain('&value=5');
});

// --- the summary ------------------------------------------------------------

test('the summary shows the stars, the average and the count', function (): void {
	seedReview('r1', ['value' => 5, 'user' => 'a']);
	seedReview('r2', ['value' => 4, 'user' => 'b']);

	$html = rating()->summary('products', 'p1');

	expect($html)->toContain('cms-rating-summary')
		->and($html)->toContain('4.5')
		->and($html)->toContain('(2)')
		->and($html)->toContain('aria-label="4.5 of 5"');
});

test('the summary of an object nobody rated says so, with no numbers', function (): void {
	$html = rating()->summary('products', 'p2');

	expect($html)->toContain('cms-rating-summary')
		->and($html)->toContain('<span class="cms-rating-none">No reviews yet</span>')
		->and($html)->toContain('cms-rating-stars')
		->and($html)->not->toContain('cms-rating-average')
		->and($html)->not->toContain('(0)')
		->and($html)->not->toContain('aria-label="0 of 5"');
});

test('likes are counted from zero: a heart and 0', function (): void {
	bootEngagementSite();
	$html = rating()->summary('articles', 'a1', ['property' => 'likes']);

	expect($html)->toContain('cms-rating-likes')
		->and($html)->toContain('<span class="cms-rating-count">0</span>')
		->and($html)->not->toContain('No reviews yet');
});

// --- the form ---------------------------------------------------------------

test('there is no form for someone who is not signed in', function (): void {
	expect(rating()->form('products', 'p1'))->toBe('');
});

test('there is no form for a member whose groups do not let them review', function (): void {
	signInMember('viewer-user-test-com');

	expect(rating()->form('products', 'p1'))->toBe('');
});

test('there is no form on a draft', function (): void {
	signInMember();

	expect(rating()->form('products', 'hidden'))->toBe('');
});

test('a member gets a form that works with and without HTMX', function (): void {
	signInMember();

	$html = rating()->form('products', 'p1');

	expect($html)->toContain('<form')
		->and($html)->toContain('method="post"')
		->and($html)->toContain('action="/api/ratings/product-reviews/products/p1"')
		->and($html)->toContain('hx-put="/api/ratings/product-reviews/products/p1"')
		->and($html)->toContain('hx-target="closest .cms-rating-widget"')
		->and($html)->toContain('hx-swap="outerHTML"')
		->and($html)->toContain('name="_METHOD" value="PUT"')
		->and($html)->toContain('name="csrf_token"')
		->and($html)->toContain('name="title"')
		->and($html)->toContain('name="body"')
		->and($html)->toContain('cms-rating-widget');
});

test('the form follows the scale', function (int $max, int $radios, int $numbers): void {
	engagementFieldSettings('rating', ['max' => $max]);
	signInMember();

	$html = rating()->form('products', 'p1');

	expect(substr_count($html, 'type="radio"'))->toBe($radios)
		->and(substr_count($html, 'type="number"'))->toBe($numbers);
})->with([
	'two'     => [2, 2, 0],
	'five'    => [5, 5, 0],
	'ten'     => [10, 10, 0],
	'eleven'  => [11, 0, 1],
	'twenty'  => [20, 0, 1],
]);

test('a long scale is a number field with its limits', function (): void {
	engagementFieldSettings('rating', ['max' => 20]);
	signInMember();

	$html = rating()->form('products', 'p1');

	expect($html)->toContain('min="1"')
		->and($html)->toContain('max="20"');
});

test('each star says what it is', function (): void {
	signInMember();

	$html = rating()->form('products', 'p1');

	expect($html)->toContain('aria-label="1 of 5"')
		->and($html)->toContain('aria-label="5 of 5"');
});

test('a scale of one is a like button', function (): void {
	engagementFieldSettings('rating', ['max' => 1]);
	signInMember();

	$html = rating()->form('products', 'p1');

	// One control: the icon and the count. Its word is its name, not its text.
	expect(substr_count($html, '<button'))->toBe(1)
		->and($html)->toContain('class="cms-rating-like" aria-pressed="false" aria-label="Like (0 likes)" title="Like">')
		->and($html)->toContain('<span class="cms-rating-count">0</span></button>')
		->and($html)->not->toContain('Liked')
		->and($html)->toContain('name="value" value="1"')
		->and($html)->not->toContain('type="radio"')
		->and($html)->not->toContain('name="title"');
});

test('a like that was given is taken back with the same button', function (): void {
	engagementFieldSettings('rating', ['max' => 1]);
	seedMemberReview(['value' => 1]);
	signInMember();

	$html = rating()->form('products', 'p1');

	expect(substr_count($html, '<button'))->toBe(1)
		->and($html)->toContain('class="cms-rating-like cms-rating-liked" aria-pressed="true" aria-label="Liked (1 like)" title="Liked">')
		->and($html)->toContain('<span class="cms-rating-count">1</span></button>')
		->and($html)->not->toContain('disabled')
		->and($html)->toContain('name="_METHOD" value="DELETE"');
});

test('a like that cannot be taken back is the same button, filled and switched off', function (): void {
	engagementFieldSettings('rating', ['max' => 1, 'allowChange' => false]);
	seedMemberReview(['value' => 1]);
	signInMember();

	$html = rating()->form('products', 'p1');

	expect($html)->toContain('class="cms-rating-like cms-rating-liked" aria-pressed="true" aria-label="Liked (1 like)" title="Liked" disabled>')
		->and($html)->not->toContain('cms-rating-given');
});

test('the form can ask for the stars alone', function (): void {
	signInMember();

	$html = rating()->form('products', 'p1', ['valueOnly' => true]);

	expect($html)->toContain('type="radio"')
		->and($html)->not->toContain('name="title"')
		->and($html)->not->toContain('name="body"');
});

test('a member who has reviewed sees their review in the form, and can remove it', function (): void {
	seedMemberReview(['value' => 4, 'title' => 'My <b>title</b>', 'body' => 'My words.']);
	signInMember();

	$html = rating()->form('products', 'p1');

	expect($html)->toContain('value="4" checked')
		->and($html)->toContain('My &lt;b&gt;title&lt;/b&gt;')
		->and($html)->toContain('My words.')
		->and($html)->toContain('name="_METHOD" value="DELETE"')
		->and($html)->toContain('Remove my review');
});

test('the form of a member who has reviewed is folded under the rating they gave', function (): void {
	seedMemberReview(['value' => 4, 'title' => 'Mine', 'body' => 'My words.']);
	signInMember();

	$html = rating()->form('products', 'p1', ['editLabel' => 'Change my review']);

	expect($html)->toContain('<details class="cms-rating-mine">')
		->and($html)->toMatch('~<summary>\s*<span class="cms-rating-mine-value"><span class="cms-rating-mine-label">Your rating</span> <span class="cms-rating-stars" role="img" aria-label="4 of 5" style="--cms-rating: 4; --cms-rating-max: 5"></span></span>\s*<span class="cms-rating-edit">Change my review</span>\s*</summary>~')
		// Both forms are inside it, and the page's words ride in them.
		->and($html)->toMatch('~</summary>.*<form class="cms-rating-form".*<form class="cms-rating-remove".*</details>~s')
		->and(substr_count($html, 'name="editLabel" value="Change my review"'))->toBe(2)
		->and(rating()->form('products', 'p1'))->toContain('<span class="cms-rating-edit">Edit your review</span>');
});

test('a first review, and a form of stars alone, are not folded', function (): void {
	signInMember();
	expect(rating()->form('products', 'p1'))->toContain('<form')->not->toContain('<details');

	seedMemberReview(['value' => 4]);

	expect(rating()->form('products', 'p1', ['valueOnly' => true]))->toContain('value="4" checked')->not->toContain('<details')
		->and(rating()->form('products', 'p1'))->toContain('<details class="cms-rating-mine">');
});

test('on a scale too long for stars, the fold says the rating in words', function (): void {
	engagementFieldSettings('rating', ['max' => 20]);
	seedMemberReview(['value' => 14]);
	signInMember();

	expect(rating()->form('products', 'p1'))->toContain('<span class="cms-rating-mine-value">You rated this 14 of 20.</span>');
});

test('where reviews cannot be changed, a member who has reviewed gets no form', function (): void {
	engagementFieldSettings('rating', ['allowChange' => false]);
	seedMemberReview(['value' => 4]);
	signInMember();

	$html = rating()->form('products', 'p1');

	expect($html)->not->toContain('<form')
		->and($html)->toContain('You rated this 4 of 5.');
});

test('a member whose review waits for a moderator is told so', function (): void {
	seedMemberReview(['value' => 4, 'body' => 'Words.', 'status' => 'pending']);
	signInMember();

	$html = rating()->form('products', 'p1');

	// Beside the stars they gave, where it shows without opening the form,
	// and beside the stars to pick once the form is open and that line is gone.
	expect($html)->toMatch('~</span></span>\s*<span class="cms-rating-pending" role="status">Your review is waiting for approval\.</span>\s*<span class="cms-rating-edit">~')
		->and($html)->toMatch('~</span>\s*<span class="cms-rating-pending" role="status">Your review is waiting for approval\.</span>\s*</fieldset>~')
		->and(substr_count($html, 'waiting for approval'))->toBe(2)
		->and($html)->not->toContain('cms-engagement-notice');
});

test('in a form of stars alone, a waiting review says so beside the stars to pick', function (): void {
	seedMemberReview(['value' => 4, 'status' => 'pending']);
	signInMember();

	expect(rating()->form('products', 'p1', ['valueOnly' => true]))
		->toMatch('~</span>\s*<span class="cms-rating-pending" role="status">Your review is waiting for approval\.</span>\s*</fieldset>~');
});

test('where a review cannot be changed, a waiting one says so beside the rating given', function (): void {
	engagementFieldSettings('rating', ['allowChange' => false]);
	seedMemberReview(['value' => 4, 'body' => 'Words.', 'status' => 'pending']);
	signInMember();

	expect(rating()->form('products', 'p1'))
		->toContain('You rated this 4 of 5. <span class="cms-rating-pending" role="status">Your review is waiting for approval.</span>');
});

test('a member with no waiting review is told nothing', function (): void {
	seedMemberReview(['value' => 4, 'body' => 'Words.']);
	signInMember();

	expect(rating()->form('products', 'p1'))->not->toContain('cms-rating-pending');
});

// --- the member's own review ------------------------------------------------

test('mine is the member\'s own review as the public sees it', function (): void {
	seedMemberReview(['value' => 4, 'status' => 'pending']);
	signInMember();

	$mine = rating()->mine('products', 'p1');

	expect($mine)->toMatchArray(['value' => 4, 'status' => 'pending', 'mine' => true])
		->and($mine)->not->toHaveKeys(['userId', 'userCollection', 'email']);
});

test('mine is null for a visitor, and for a member with no review', function (): void {
	seedReview('theirs', ['user' => 'editor-user-test-com']);

	expect(rating()->mine('products', 'p1'))->toBeNull();

	signInMember('blogger-user-test-com');
	expect(rating()->mine('products', 'p2'))->toBeNull();
});

// --- the reviews ------------------------------------------------------------

test('reviews are a page of the approved ones', function (): void {
	seedReview('r1', ['user' => 'a', 'created' => '2026-09-01T10:00:00+00:00', 'body' => 'First.']);
	seedReview('r2', ['user' => 'b', 'created' => '2026-09-02T10:00:00+00:00', 'body' => 'Second.']);
	seedReview('r3', ['user' => 'c', 'status' => 'pending']);

	$page = rating()->reviews('products', 'p1', ['limit' => 1]);

	expect(array_diff_key($page, ['items' => 1]))->toBe(['total' => 2, 'page' => 1, 'pages' => 2, 'hasMore' => true])
		->and($page['items'][0])->toMatchArray(['id' => 'r2', 'body' => 'Second.', 'mine' => false])
		->and($page['items'][0])->not->toHaveKeys(['userId', 'userCollection', 'email']);
});

test('a sort that is not offered gives an empty page, not an error', function (): void {
	seedReview('r1');
	$log = recordTwigLog();

	expect(rating()->reviews('products', 'p1', ['sort' => 'userId']))->toBe(EMPTY_PAGE)
		->and($log->getArrayCopy())->toBe(['warning: cms.rating.reviews: Unsupported sort.']);
});

test('the address of the list, for a template of the site\'s own', function (): void {
	expect(rating()->reviewsUrl('products', 'p1', ['template' => 'reviews/item', 'limit' => 10]))
		->toBe('/api/ratings/product-reviews/products/p1/list?page=1&limit=10&template=reviews%2Fitem')
		->and(rating()->reviewsUrl('products', ['id' => 'p2'], ['page' => 3, 'sort' => 'value:desc']))
		->toBe('/api/ratings/product-reviews/products/p2/list?page=3&limit=10&sort=value%3Adesc');
});

// --- the widget -------------------------------------------------------------

test('the widget is the summary and the form in one wrapper', function (): void {
	seedReview('r1', ['value' => 5, 'user' => 'a']);
	signInMember();

	$html = rating()->widget('products', 'p1');

	expect($html)->toStartWith('<div class="cms-rating-widget"')
		->and($html)->toContain('cms-rating-summary')
		->and($html)->toContain('<form')
		->and(substr_count($html, 'class="cms-rating-widget"'))->toBe(1);
});

test('the Submit button carries the classes a framework styles buttons by', function (): void {
	signInMember();

	expect(rating()->form('products', 'p1'))
		->toContain('<button type="submit" class="cms-rating-submit btn button">Submit</button>');
});

test('a visitor gets the widget with no form', function (): void {
	$html = rating()->widget('products', 'p1');

	expect($html)->toContain('cms-rating-summary')
		->and($html)->not->toContain('<form');
});

test('what a plain form was told is shown once, on the widget it was for', function (): void {
	$flash = engagementService(PhpSession::class)->getFlash();
	$flash->add(EngagementFlash::error(EngagementKind::Review, 'products', 'p1'), 'Rating must be a whole number from 1 to 5.');

	expect(rating()->widget('products', 'p2'))->not->toContain('Rating must be')
		->and(rating()->widget('products', 'p1'))->toContain('Rating must be a whole number from 1 to 5.')
		->and(rating()->widget('products', 'p1'))->not->toContain('Rating must be');
});

// --- when there is nothing to show -----------------------------------------

test('a target with no usable rating field gives the empty value, and a warning in the Twig log', function (string $collection, array|string $object, array $options): void {
	$log = recordTwigLog();
	signInMember();

	expect(rating()->summary($collection, $object, $options))->toBe('')
		->and(rating()->average($collection, $object, $options))->toBe(0.0)
		->and(rating()->count($collection, $object, $options))->toBe(0)
		->and(rating()->histogram($collection, $object, $options))->toBe([])
		->and(rating()->mine($collection, $object, $options))->toBeNull()
		->and(rating()->form($collection, $object, $options))->toBe('')
		->and(rating()->widget($collection, $object, $options))->toBe('')
		->and(rating()->reviews($collection, $object, $options))->toBe(EMPTY_PAGE)
		->and(rating()->reviewsUrl($collection, $object, $options))->toBe('')
		->and(rating()->breakdown($collection, $object, $options))->toBe('')
		->and($log->count())->toBe(10)
		->and($log[0])->toStartWith('warning: cms.rating.summary: ');
})->with([
	'a collection with no rating field' => ['product-reviews', 'r1', []],
	'no such collection'                => ['nowhere', 'p1', []],
	'no such object'                    => ['products', 'gone', []],
	'an object with no id'              => ['products', ['title' => 'No id'], []],
	'a property that is not a rating'   => ['products', 'p1', ['property' => 'title']],
	'a property that does not exist'    => ['products', 'p1', ['property' => 'stars']],
]);

test('a draft has no rating to show, and that is not worth a warning', function (): void {
	$log = recordTwigLog();
	signInMember();

	expect(rating()->summary('products', 'hidden'))->toBe('')
		->and(rating()->count('products', 'hidden'))->toBe(0)
		->and(rating()->widget('products', 'hidden'))->toBe('')
		->and($log->count())->toBe(0);
});

test('a rating field that names no reviews collection gives the empty value', function (): void {
	engagementFieldSettings('rating', ['reviews' => 'nothing-here']);
	$log = recordTwigLog();

	expect(rating()->summary('products', 'p1'))->toBe('')
		->and($log->count())->toBe(1);
});

test('on an edition without ratings every helper is empty, and the log says why once', function (): void {
	seedReview('r1');
	withoutRatingsEdition();
	$log = recordTwigLog();
	signInMember();

	expect(rating()->summary('products', 'p1'))->toBe('')
		->and(rating()->average('products', 'p1'))->toBe(0.0)
		->and(rating()->count('products', 'p1'))->toBe(0)
		->and(rating()->form('products', 'p1'))->toBe('')
		->and(rating()->widget('products', 'p1'))->toBe('')
		->and(rating()->reviews('products', 'p1'))->toBe(EMPTY_PAGE)
		->and($log->getArrayCopy())->toBe(['notice: cms.rating.summary: this edition does not include Ratings, Reviews & Comments, so the rating and comments helpers give nothing.']);
});

test('a property picks the rating field', function (): void {
	seedReview('r1', ['value' => 5]);

	expect(rating()->count('products', 'p1', ['property' => 'rating']))->toBe(1);
});
