<?php

declare(strict_types=1);

use TotalCMS\Domain\Twig\Service\TwigEngine;

use function TotalCMS\Slim\Pest\get;

/**
 * Ratings and comments in the admin: the cards on an object's form, the
 * cells of the collection tables, and the links a moderator follows from an
 * object to its reviews and to the ones still waiting.
 */
beforeEach(function (): void {
	bootEngagementSite();
});

/** The rows of a collection's admin table, as the table asks for them. */
function adminTableRows(string $collection, string $filter = '', string $include = ''): string
{
	$query = ['format' => 'table', '_collection' => $collection, 'limit' => '50']
		+ ($filter === '' ? [] : ['filter' => $filter])
		+ ($include === '' ? [] : ['include' => $include]);

	return (string)get("/api/collections/{$collection}/query?" . http_build_query($query))->assertOk()->getBody();
}

/** One row of those rows, by the id of its object. */
function adminTableRow(string $rows, string $id): string
{
	preg_match('~<tr data-object-id="' . preg_quote($id, '~') . '">.*?</tr>~s', $rows, $row);

	return $row[0] ?? '';
}

describe('table cells', function (): void {
	it('shows a rating as stars, the average and the number of reviews', function (): void {
		seedReview('r1', ['value' => 5]);
		seedReview('r2', ['value' => 4, 'user' => 'editor-user-test-com']);

		$row = adminTableRow(adminTableRows('products'), 'p1');

		expect($row)->toContain('class="engagement-stars"')
			->toContain('--rating: 4.5; --rating-max: 5')
			->toContain('aria-label="4.5 of 5"')
			->toContain('<span class="engagement-average">4.5</span>')
			->toContain('<span class="engagement-count">(2)</span>');
	});

	it('shows the number of comments', function (): void {
		seedComment('c1');
		seedComment('c2');
		seedComment('c3');
		seedComment('c4', ['status' => 'pending']);

		expect(adminTableRow(adminTableRows('products'), 'p1'))
			->toMatch('~<td class="comments-data">\s*3\s*</td>~');
	});

	it('leaves the cells of an object nobody rated or commented on empty', function (): void {
		seedReview('r1', ['value' => 5]);

		$row = adminTableRow(adminTableRows('products'), 'p2');

		expect($row)->not->toBe('')
			->not->toContain('engagement-stars')
			->toMatch('~<td class="rating-data">\s*</td>~')
			->toMatch('~<td class="comments-data">\s*</td>~');
	});

	it('shows a review\'s own value as that many stars', function (): void {
		seedReview('r1', ['value' => 4]);

		expect(adminTableRow(adminTableRows('product-reviews'), 'r1'))
			->toContain('class="engagement-stars"')
			->toContain('--rating: 4; --rating-max: 4')
			->toContain('aria-label="4"');
	});

	it('keeps the stars when the value cell is drawn again after an inline edit', function (): void {
		seedReview('r1', ['value' => 3]);

		expect((string)get('/admin/collections/product-reviews/r1/cell/value')->assertOk()->getBody())
			->toContain('--rating: 3; --rating-max: 3');
	});

	it('draws no stars for a number in a collection that holds no reviews', function (): void {
		seedComment('c1');

		expect(adminTableRows('product-comments'))->toContain('c1')->not->toContain('engagement-stars');
	});
});

// Like and reviews are the rating property under two other field names: the
// table and the form show them as they show a rating.
describe('a like field in the admin', function (): void {
	beforeEach(function (): void {
		seedEngagement('article-likes', [
			'id' => 'l1', 'targetCollection' => 'articles', 'targetId' => 'a1', 'userCollection' => 'auth',
			'userId' => 'blogger-user-test-com', 'name' => 'A Member', 'value' => 1, 'status' => 'approved',
		]);
	});

	it('shows the likes in the table as a heart and the count, with no stars', function (): void {
		$row = adminTableRow(adminTableRows('articles'), 'a1');

		expect($row)->toContain('<span class="engagement-likes">&#9829; 1</span>')
			->not->toContain('engagement-stars');
	});

	it('shows the like card on the object form, with a link to the likes of this object', function (): void {
		$html = (string)get('/admin/collections/articles/a1')->assertOk()->getBody();

		expect($html)->toContain('data-type="like"')
			->toContain('1 like')
			->toContain('/admin/collections/article-likes?include=targetCollection%3Aarticles%2CtargetId%3Aa1">View likes</a>')
			->toContain('data-type="rating"')
			->toContain('No reviews yet');
	});
});

describe('finding the reviews of an object', function (): void {
	it('lists only the reviews of the object the link names, not those that only mention its id', function (): void {
		seedReview('on-first', ['target' => 'p1']);
		seedReview('on-second', ['target' => 'p2', 'title' => 'Better than p1', 'user' => 'a']);
		seedReview('on-tenth', ['target' => 'p10', 'user' => 'b']);

		$rows = adminTableRows('product-reviews', include: 'targetCollection:products,targetId:p1');

		expect($rows)->toContain('data-object-id="on-first"')
			->not->toContain('data-object-id="on-second"')
			->not->toContain('data-object-id="on-tenth"');
	});

	it('lists only the reviews waiting, not those that only say the word', function (): void {
		seedReview('waiting', ['status' => 'pending', 'title' => 'Hm']);
		seedReview('shown', ['title' => 'Still pending delivery', 'user' => 'a']);

		$rows = adminTableRows('product-reviews', include: 'status:pending');

		expect($rows)->toContain('data-object-id="waiting"')
			->not->toContain('data-object-id="shown"');
	});

	it('keeps to the object while a word is typed in the filter box', function (): void {
		seedReview('great-first', ['target' => 'p1', 'title' => 'Great']);
		seedReview('great-second', ['target' => 'p2', 'title' => 'Great', 'user' => 'a']);
		seedReview('poor-first', ['target' => 'p1', 'title' => 'Poor', 'user' => 'b']);

		$rows = adminTableRows('product-reviews', 'great', 'targetCollection:products,targetId:p1');

		expect($rows)->toContain('data-object-id="great-first"')
			->not->toContain('data-object-id="great-second"')
			->not->toContain('data-object-id="poor-first"');
	});

	it('opens the table on what the page address names, and offers the way back to all of it', function (): void {
		seedReview('r1');

		$html = (string)get('/admin/collections/product-reviews?include=' . rawurlencode('status:pending'))->assertOk()->getBody();

		expect($html)->toMatch('~<tbody id="table-body-product-reviews"\s+hx-get="[^"]*[?&]include=status%3Apending[&"]~')
			->toMatch('~<table class="admin-table"[^>]*\sdata-include="status:pending"~')
			->not->toMatch('~<input type="search" name="filter"[^>]*\svalue=~')
			->toContain('href="collections/product-reviews">Show all</a>')
			// One button at a time: with both, the header pushes the page's title out.
			->not->toContain('>Pending</a>');
	});

	it('writes what the address names as text, never as markup', function (): void {
		seedReview('r1');

		$html = (string)get('/admin/collections/product-reviews?include=' . rawurlencode('"><script>alert(1)</script>'))->assertOk()->getBody();

		expect($html)->not->toContain('<script>alert(1)</script>')
			->toContain('data-include="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"');
	});

	it('opens the table already filtered when the page address carries a filter', function (): void {
		seedReview('r1');

		$html = (string)get('/admin/collections/product-reviews?filter=pending')->assertOk()->getBody();

		expect($html)->toMatch('~<input type="search" name="filter"[^>]*\svalue="pending"~')
			->toMatch('~<tbody id="table-body-product-reviews"\s+hx-get="[^"]*[?&]filter=pending[&"]~');
	});

	it('opens the table unfiltered when the address carries none', function (): void {
		seedReview('r1');

		$html = (string)get('/admin/collections/product-reviews')->assertOk()->getBody();

		expect($html)->toContain('<input type="search" name="filter"')
			->not->toMatch('~<input type="search" name="filter"[^>]*\svalue=~')
			->not->toMatch('~<tbody id="table-body-product-reviews"\s+hx-get="[^"]*[?&]filter=~')
			->not->toContain('data-include=')
			->not->toContain('>Show all</a>');
	});

	it('writes a filter from the address as text, never as markup', function (): void {
		seedReview('r1');

		$html = (string)get('/admin/collections/product-reviews?filter=' . rawurlencode('"><script>alert(1)</script>'))->assertOk()->getBody();

		expect($html)->not->toContain('<script>alert(1)</script>')
			->toContain('value="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"');
	});
});

describe('the Pending link', function (): void {
	it('is on the page of a collection of reviews', function (): void {
		expect((string)get('/admin/collections/product-reviews')->assertOk()->getBody())
			->toContain('href="collections/product-reviews?include=status%3Apending"');
	});

	it('is on the page of a collection of comments', function (): void {
		expect((string)get('/admin/collections/product-comments')->assertOk()->getBody())
			->toContain('href="collections/product-comments?include=status%3Apending"');
	});

	it('is not on the page of any other collection', function (): void {
		expect((string)get('/admin/collections/products')->assertOk()->getBody())
			->not->toContain('include=status');
	});
});

describe('the object form', function (): void {
	it('shows the rating card with a link to the reviews of this object', function (): void {
		seedReview('r1', ['value' => 5]);
		seedReview('r2', ['value' => 4, 'user' => 'editor-user-test-com']);

		$html = (string)get('/admin/collections/products/p1')->assertOk()->getBody();

		// The products' `rating` property is a reviews field: the rating card.
		expect($html)->toContain('data-type="reviews"')
			->toContain('4.5 from 2 reviews')
			->toContain('/admin/collections/product-reviews?include=targetCollection%3Aproducts%2CtargetId%3Ap1">View reviews</a>');
	});

	it('shows the comments card with a link to the comments of this object', function (): void {
		seedComment('c1', ['created' => '2026-09-05T14:02:11+00:00']);

		$html = (string)get('/admin/collections/products/p1')->assertOk()->getBody();

		expect($html)->toContain('data-type="comments"')
			->toContain('1 comment, latest 5 Sep 2026')
			->toContain('/admin/collections/product-comments?include=targetCollection%3Aproducts%2CtargetId%3Ap1">View comments</a>');
	});

	it('shows empty cards with no link on the form of a new object', function (): void {
		$html = (string)get('/admin/collections/products/add')->assertOk()->getBody();

		expect($html)->toContain('No reviews yet')->toContain('No comments yet')
			->not->toContain('engagement-link');
	});
});

describe('a form a page of the site builds', function (): void {
	it('has no card for the reviews and comments, which lead into the admin', function (string $who): void {
		seedReview('r1', ['value' => 5]);
		if ($who === 'a visitor') {
			signOutOfEngagementSite();
		} else {
			signInMember();
		}

		$html = engagementService(TwigEngine::class)->renderString("{{ cms.form.builder('products', {id: 'p1'}) }}");

		// The form is there, with the fields this visitor may fill in.
		expect($html)->toContain('<form')->toContain('--grid-area: title;')
			->not->toContain('engagement-card')
			->not->toContain('/admin/collections/product-reviews')
			->not->toContain('View reviews');
	})->with(['a visitor', 'a member']);
});
