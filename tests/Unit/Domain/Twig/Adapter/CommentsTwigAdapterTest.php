<?php

declare(strict_types=1);

use TotalCMS\Domain\Security\BotProtection;
use TotalCMS\Domain\Twig\Adapter\CommentsTwigAdapter;

/**
 * `cms.comments`: an object's comments in a site's own templates, and the
 * form a visitor or a member comments with.
 */
beforeEach(function (): void {
	bootEngagementSite();
	signOutOfEngagementSite();
});

function comments(): CommentsTwigAdapter
{
	return engagementService(CommentsTwigAdapter::class);
}

const NO_COMMENTS = ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 0, 'hasMore' => false];

test('the count of an object the template already holds, or of one named by its id', function (): void {
	seedComment('c1');
	seedComment('c2');
	seedComment('c3', ['status' => 'pending']);

	expect(comments()->count('products', ['id' => 'p1', 'comments' => ['total' => 42, 'latest' => '2026-09-05T14:02:11+00:00']]))->toBe(42)
		->and(comments()->count('products', 'p1'))->toBe(2)
		->and(comments()->count('products', 'p2'))->toBe(0);
});

test('the summary is the comment icon and the count, with the count in words for a screen reader', function (): void {
	seedComment('c1');

	$many = comments()->summary('products', ['id' => 'p1', 'comments' => ['total' => 42, 'latest' => '2026-09-05T14:02:11+00:00']]);
	$one  = comments()->summary('products', 'p1');
	$none = comments()->summary('products', 'p2');

	expect($many)->toContain('<span class="cms-comments-summary" role="img" aria-label="42 comments">')
		->toContain('<span class="cms-comments-icon" aria-hidden="true"></span> <span class="cms-comments-count">42</span>')
		->and($one)->toContain('aria-label="1 comment"')
		->and($none)->toContain('aria-label="0 comments"')
		->toContain('<span class="cms-comments-count">0</span>');
});

test('the list is a page of the approved comments, the newest first, with nobody\'s email', function (): void {
	seedComment('c2', ['created' => '2026-09-07T08:00:00+00:00', 'email' => 'second@example.com']);
	seedComment('c1', ['created' => '2026-09-05T08:00:00+00:00', 'email' => 'first@example.com']);
	seedComment('c3', ['status' => 'pending']);

	$page = comments()->list('products', 'p1', ['limit' => 1]);

	expect(array_diff_key($page, ['items' => 1]))->toBe(['total' => 2, 'page' => 1, 'pages' => 2, 'hasMore' => true])
		->and($page['items'][0])->toMatchArray(['id' => 'c2', 'name' => 'A Visitor', 'body' => 'Nice.', 'mine' => false])
		->and($page['items'][0])->not->toHaveKeys(['email', 'userId', 'userCollection'])
		->and(comments()->list('products', 'p1', ['limit' => 1, 'sort' => 'created:asc'])['items'][0]['id'])->toBe('c1');
});

test('a sort that is not offered gives an empty page, not an error', function (): void {
	seedComment('c1');

	expect(comments()->list('products', 'p1', ['sort' => 'value:desc']))->toBe(NO_COMMENTS);
});

test('the address of the list', function (): void {
	expect(comments()->listUrl('products', 'p1', ['template' => 'comments/item']))
		->toBe('/api/comments/product-comments/products/p1/list?page=1&limit=10&template=comments%2Fitem');
});

// --- the form ---------------------------------------------------------------

test('a visitor gets a form with a name, the bot fields and no token of a session', function (): void {
	$html = comments()->form('products', 'p1');

	expect($html)->toContain('<form')
		->and($html)->toContain('method="post"')
		->and($html)->toContain('action="/api/comments/product-comments/products/p1"')
		->and($html)->toContain('hx-post="/api/comments/product-comments/products/p1"')
		->and($html)->toContain('hx-target="closest .cms-comments-widget"')
		->and($html)->toContain('hx-swap="outerHTML"')
		->and($html)->toContain('name="name"')
		->and($html)->toContain('name="email"')
		->and($html)->toContain('name="website"')
		->and($html)->toContain('name="body"')
		->and($html)->toContain('name="' . BotProtection::HONEYPOT_FIELD . '"')
		->and($html)->toContain('name="' . BotProtection::TIMESTAMP_FIELD . '"')
		->and($html)->not->toContain('name="csrf_token"');
});

// `btn` and `button` are the names most CSS frameworks style a button by, so
// the form's button takes the site's own look with no CSS written for it.
test('the Post comment button carries the classes a framework styles buttons by', function (): void {
	expect(comments()->form('products', 'p1'))
		->toContain('<button type="submit" class="cms-comments-submit btn button">Post comment</button>');
});

test('the token in a visitor\'s form is one the comment route accepts', function (): void {
	$html = comments()->form('products', 'p1');

	expect(preg_match('/name="' . BotProtection::TIMESTAMP_FIELD . '" value="([^"]+)"/', $html, $m))->toBe(1);

	$body = [BotProtection::HONEYPOT_FIELD => '', BotProtection::TIMESTAMP_FIELD => html_entity_decode($m[1])];
	expect(engagementService(BotProtection::class)->check($body, 'product-comments', 'comment', time() + 10))->toBe('')
		->and(engagementService(BotProtection::class)->check($body, 'product-comments', 'create', time() + 10))->toBe(BotProtection::REASON_BAD_SIGNATURE);
});

test('a member gets a form with only the words to write', function (): void {
	signInMember();

	$html = comments()->form('products', 'p1');

	expect($html)->toContain('name="body"')
		->and($html)->toContain('name="csrf_token"')
		->and($html)->not->toContain('name="name"')
		->and($html)->not->toContain('name="email"')
		->and($html)->not->toContain(BotProtection::HONEYPOT_FIELD)
		->and($html)->not->toContain(BotProtection::TIMESTAMP_FIELD);
});

test('there is no form where nobody may comment', function (Closure $arrange): void {
	$arrange();

	expect(comments()->form('products', 'p1'))->toBe('');
})->with([
	'closed'                         => [fn () => engagementFieldSettings('comments', ['closed' => true])],
	'the object closed its thread'   => [function (): void {
		engagementFieldSettings('comments', ['closedProperty' => 'locked']);
		changeProduct('p1', ['locked' => true]);
	}],
	'sign-in required, and a visitor' => [fn () => engagementFieldSettings('comments', ['requireLogin' => true])],
	'sign-in required, and no grant' => [function (): void {
		engagementFieldSettings('comments', ['requireLogin' => true]);
		signInMember('viewer-user-test-com');
	}],
]);

test('there is no form on a draft', function (): void {
	expect(comments()->form('products', 'hidden'))->toBe('');
});

// --- the widget -------------------------------------------------------------

test('the widget is the comments and the form in one wrapper', function (): void {
	seedComment('c1', ['name' => 'Ada', 'body' => 'First comment.']);

	$html = comments()->widget('products', 'p1');

	expect($html)->toStartWith('<div class="cms-comments-widget"')
		->and($html)->toContain('First comment.')
		->and($html)->toContain('Ada')
		->and($html)->toContain('<form')
		->and(substr_count($html, 'class="cms-comments-widget"'))->toBe(1);
});

test('a closed thread still shows its comments', function (): void {
	engagementFieldSettings('comments', ['closed' => true]);
	seedComment('c1', ['body' => 'First comment.']);

	$html = comments()->widget('products', 'p1');

	expect($html)->toContain('First comment.')
		->and($html)->toContain('Comments are closed.')
		->and($html)->not->toContain('<form');
});

test('the widget offers more when there are more', function (): void {
	for ($i = 1; $i <= 12; ++$i) {
		seedComment("c{$i}", ['created' => sprintf('2026-09-%02dT08:00:00+00:00', $i), 'body' => "Comment {$i}."]);
	}

	$html = comments()->widget('products', 'p1');

	expect($html)->toContain('Comment 12.')
		->and($html)->toContain('Comment 3.')
		->and($html)->not->toContain('Comment 2.')
		->and(html_entity_decode($html))->toContain('hx-get="/api/comments/product-comments/products/p1/list?page=2&limit=10"');
});

test('the form stands where a new comment lands: above the newest first, below the oldest first', function (): void {
	seedComment('c1', ['created' => '2026-09-05T08:00:00+00:00', 'body' => 'An older comment.']);
	seedComment('c2', ['created' => '2026-09-07T08:00:00+00:00', 'body' => 'A newer comment.']);

	$newest = comments()->widget('products', 'p1');
	$oldest = comments()->widget('products', 'p1', ['sort' => 'created:asc']);

	expect(strpos($newest, '<form'))->toBeLessThan(strpos($newest, 'class="cms-comments-list"'))
		->and(strpos($newest, 'A newer comment.'))->toBeLessThan(strpos($newest, 'An older comment.'))
		->and(strpos($oldest, 'class="cms-comments-list"'))->toBeLessThan(strpos($oldest, '<form'))
		->and(strpos($oldest, 'An older comment.'))->toBeLessThan(strpos($oldest, 'A newer comment.'))
		// The form sends the order back, so the widget a comment returns keeps it.
		->and($oldest)->toContain('name="sort" value="created:asc"')
		->and(substr_count($newest, '<form'))->toBe(1)
		->and(substr_count($oldest, '<form'))->toBe(1);
});

// --- when there is nothing to show -----------------------------------------

test('a target with no usable comments field gives the empty value, and a warning in the Twig log', function (string $collection, array|string $object, array $options): void {
	$log = recordTwigLog();

	expect(comments()->count($collection, $object, $options))->toBe(0)
		->and(comments()->list($collection, $object, $options))->toBe(NO_COMMENTS)
		->and(comments()->form($collection, $object, $options))->toBe('')
		->and(comments()->widget($collection, $object, $options))->toBe('')
		->and(comments()->listUrl($collection, $object, $options))->toBe('')
		->and(comments()->summary($collection, $object, $options))->toBe('')
		->and($log->count())->toBe(6)
		->and($log[0])->toStartWith('warning: cms.comments.count: ');
})->with([
	'a collection with no comments field' => ['product-comments', 'c1', []],
	'no such collection'                  => ['nowhere', 'p1', []],
	'no such object'                      => ['products', 'gone', []],
	'a property that is not comments'     => ['products', 'p1', ['property' => 'rating']],
]);

test('on an edition without ratings every helper is empty, and the log says why once', function (): void {
	seedComment('c1');
	withoutRatingsEdition();
	$log = recordTwigLog();

	expect(comments()->count('products', 'p1'))->toBe(0)
		->and(comments()->list('products', 'p1'))->toBe(NO_COMMENTS)
		->and(comments()->form('products', 'p1'))->toBe('')
		->and(comments()->widget('products', 'p1'))->toBe('')
		->and($log->getArrayCopy())->toBe(['notice: cms.comments.count: this edition does not include Ratings, Reviews & Comments, so the rating and comments helpers give nothing.']);
});
