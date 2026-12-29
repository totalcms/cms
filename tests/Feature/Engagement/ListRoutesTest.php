<?php

declare(strict_types=1);

use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Service\EditionFeatureService;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\getJson;

/**
 * Anyone may read the approved reviews and comments of a published object,
 * a page at a time, and never the fields that say who wrote them.
 */
const REVIEWS_OF_P1  = '/api/ratings/product-reviews/products/p1/list';
const COMMENTS_OF_P1 = '/api/comments/product-comments/products/p1/list';

beforeEach(function (): void {
	bootEngagementSite();

	// Twelve approved reviews of p1, the newest last, three pending, one of p2.
	for ($i = 1; $i <= 12; ++$i) {
		seedReview(sprintf('r%02d', $i), [
			'user'    => "member-{$i}",
			'name'    => "Member {$i}",
			'value'   => ($i % 5) + 1,
			'title'   => "Title {$i}",
			'body'    => "Body {$i}",
			'created' => sprintf('2026-09-%02dT10:00:00+00:00', $i),
		]);
	}
	foreach (['p13', 'p14', 'p15'] as $n => $id) {
		seedReview($id, ['user' => "waiting-{$n}", 'status' => 'pending', 'body' => 'Not yet seen.', 'created' => '2026-10-01T10:00:00+00:00']);
	}
	seedReview('other', ['user' => 'member-1', 'target' => 'p2', 'body' => 'About something else.']);

	signOutOfEngagementSite();
});

/**
 * A site template for one item, under builder/templates/probe/. Twig keeps a
 * compiled template by name for the whole worker, so each test uses its own.
 */
function itemTemplate(string $name, string $twig): void
{
	$dir = cmsDataDir() . 'builder/templates/probe/';
	if (!is_dir($dir)) {
		mkdir($dir, 0755, true);
	}
	file_put_contents($dir . $name . '.twig', $twig);
}

test('a template outside the templates folder is refused', function (string $template): void {
	// A page template is not an item template: nothing outside builder/templates is rendered.
	$dir = cmsDataDir() . 'builder/pages/';
	if (!is_dir($dir)) {
		mkdir($dir, 0755, true);
	}
	file_put_contents($dir . 'probe-secret.twig', 'SECRET');

	$response = get(REVIEWS_OF_P1 . '?template=' . rawurlencode($template));

	expect($response->getStatusCode())->toBe(400)
		->and((string)$response->getBody())->not->toContain('SECRET');
})->with([
	'up from templates'      => ['../pages/probe-secret'],
	'after the prefix'       => ['templates/../pages/probe-secret'],
	'from inside a folder'   => ['probe/../../pages/probe-secret'],
	'with backslashes'       => ['..\\pages\\probe-secret'],
]);

test('the first page of reviews, newest first, with the count of all of them', function (): void {
	$response = getJson(REVIEWS_OF_P1);

	$response->assertOk();
	$json = responseJson($response);
	expect(array_column($json['items'], 'id'))->toBe(['r12', 'r11', 'r10', 'r09', 'r08', 'r07', 'r06', 'r05', 'r04', 'r03'])
		->and(array_diff_key($json, ['items' => 1]))->toBe(['total' => 12, 'page' => 1, 'pages' => 2, 'hasMore' => true]);
});

test('the last page', function (): void {
	$json = responseJson(getJson(REVIEWS_OF_P1 . '?page=2'));

	expect(array_column($json['items'], 'id'))->toBe(['r02', 'r01'])
		->and(array_diff_key($json, ['items' => 1]))->toBe(['total' => 12, 'page' => 2, 'pages' => 2, 'hasMore' => false]);
});

test('a page past the end is empty', function (): void {
	$json = responseJson(getJson(REVIEWS_OF_P1 . '?page=9'));

	expect($json['items'])->toBe([])
		->and($json['total'])->toBe(12)
		->and($json['hasMore'])->toBeFalse();
});

test('an item carries its text and nothing about who wrote it', function (): void {
	$item = responseJson(getJson(REVIEWS_OF_P1 . '?limit=1'))['items'][0];

	expect($item)->toMatchArray(['id' => 'r12', 'name' => 'Member 12', 'value' => 3, 'title' => 'Title 12', 'body' => 'Body 12', 'status' => 'approved', 'mine' => false])
		->and($item)->not->toHaveKeys(['userId', 'userCollection', 'email']);
});

test('pending reviews and reviews of other objects are never listed', function (): void {
	$ids = array_column(responseJson(getJson(REVIEWS_OF_P1 . '?limit=50'))['items'], 'id');

	expect($ids)->toHaveCount(12)
		->and(array_intersect($ids, ['p13', 'p14', 'p15', 'other']))->toBe([]);
});

test('the page size is capped at 50', function (int|string $asked, int $got): void {
	for ($i = 13; $i <= 60; ++$i) {
		seedReview("x{$i}", ['user' => "more-{$i}"]);
	}

	$json = responseJson(getJson(REVIEWS_OF_P1 . "?limit={$asked}"));

	expect($json['items'])->toHaveCount($got)
		->and($json['total'])->toBe(60);
})->with([
	'far too many' => [500, 50],
	'nonsense'     => ['lots', 10],
	'zero'         => [0, 10],
	'negative'     => [-5, 10],
]);

test('reviews sort by date or by stars', function (string $sort, array $first): void {
	$ids = array_column(responseJson(getJson(REVIEWS_OF_P1 . "?limit=3&sort={$sort}"))['items'], 'id');

	expect($ids)->toBe($first);
})->with([
	'oldest first' => ['created:asc', ['r01', 'r02', 'r03']],
	'no direction' => ['created', ['r01', 'r02', 'r03']],
	'best first'   => ['value:desc', ['r04', 'r09', 'r03']],
	'worst first'  => ['value:asc', ['r05', 'r10', 'r01']],
]);

test('any other sort is refused', function (string $sort): void {
	$response = getJson(REVIEWS_OF_P1 . '?sort=' . rawurlencode($sort));

	expect($response->getStatusCode())->toBe(400)
		->and(responseJson($response)['error']['message'] ?? '')->toBe('Unsupported sort.');
})->with(['userId', 'userId:desc', 'email:asc', 'created:sideways', 'created:desc,userId:asc', 'body']);

test('reviews narrow to one rating, and the count is of those', function (): void {
	$fives = responseJson(getJson(REVIEWS_OF_P1 . '?value=5'));
	$all   = responseJson(getJson(REVIEWS_OF_P1 . '?value='));

	expect(array_column($fives['items'], 'id'))->toBe(['r09', 'r04'])
		->and($fives['total'])->toBe(2)
		->and(array_unique(array_column($fives['items'], 'value')))->toBe([5])
		// What the "all" choice of a filter form sends.
		->and($all['total'])->toBe(12);
});

test('the More button of a narrowed list keeps the rating', function (): void {
	itemTemplate('narrowed', '<li>{{ object.name|e }}</li>');

	$html = (string)get(REVIEWS_OF_P1 . '?template=probe/narrowed&limit=2&value=2')->getBody();

	expect($html)->toContain('<li>Member 11</li><li>Member 6</li>')
		->and(html_entity_decode($html))->toContain('hx-get="/api/ratings/product-reviews/products/p1/list?page=2&limit=2&template=probe%2Fnarrowed&value=2"');
});

test('a rating that is not on the scale is refused', function (string $value): void {
	$response = getJson(REVIEWS_OF_P1 . '?value=' . rawurlencode($value));

	expect($response->getStatusCode())->toBe(400)
		->and(responseJson($response)['error']['message'] ?? '')->toBe('Unsupported value.');
})->with(['0', '6', '-1', '4.5', 'five', '5 OR 1']);

test('comments have no rating to narrow to', function (): void {
	expect(getJson(COMMENTS_OF_P1 . '?value=3')->getStatusCode())->toBe(400);
});

test('a list does not tell which ids a collection that takes no comments holds', function (): void {
	$there = getJson('/api/comments/product-comments/auth/admin-user-test-com/list');
	$gone  = getJson('/api/comments/product-comments/auth/nobody/list');

	expect($there->getStatusCode())->toBe(403)
		->and($gone->getStatusCode())->toBe(403)
		->and((string)$gone->getBody())->toBe((string)$there->getBody());
});

test('comments list newest first, oldest first when asked, and cannot sort by stars', function (): void {
	seedComment('c2', ['created' => '2026-09-07T08:00:00+00:00', 'email' => 'second@example.com']);
	seedComment('c1', ['created' => '2026-09-05T08:00:00+00:00', 'email' => 'first@example.com', 'userCollection' => 'auth', 'userId' => 'somebody']);
	seedComment('c3', ['created' => '2026-09-09T08:00:00+00:00', 'status' => 'pending']);

	$json = responseJson(getJson(COMMENTS_OF_P1));

	expect(array_column($json['items'], 'id'))->toBe(['c2', 'c1'])
		->and(array_column(responseJson(getJson(COMMENTS_OF_P1 . '?sort=created:asc'))['items'], 'id'))->toBe(['c1', 'c2'])
		->and($json['items'][0])->toMatchArray(['name' => 'A Visitor', 'body' => 'Nice.', 'mine' => false])
		->and($json['items'][0])->not->toHaveKeys(['userId', 'userCollection', 'email'])
		->and(getJson(COMMENTS_OF_P1 . '?sort=value:desc')->getStatusCode())->toBe(400);
});

test('a signed-in member sees which review is theirs', function (): void {
	seedReview('own', ['user' => 'editor-user-test-com', 'created' => '2026-11-01T10:00:00+00:00']);
	signInMember();

	$items = responseJson(getJson(REVIEWS_OF_P1 . '?limit=2'))['items'];

	expect(array_column($items, 'mine', 'id'))->toBe(['own' => true, 'r12' => false]);
});

test('what cannot be listed', function (string $url, int $status, string $message): void {
	$response = getJson($url);

	expect($response->getStatusCode())->toBe($status)
		->and(responseJson($response)['error']['message'] ?? '')->toBe($message);
})->with([
	'no such reviews collection'    => ['/api/ratings/nope/products/p1/list', 404, 'Reviews collection not found.'],
	'comments asked for as reviews' => ['/api/ratings/product-comments/products/p1/list', 404, 'Reviews collection not found.'],
	'reviews asked for as comments' => ['/api/comments/product-reviews/products/p1/list', 404, 'Comments collection not found.'],
	'a draft'                       => ['/api/ratings/product-reviews/products/hidden/list', 404, 'Not found.'],
	'no such object'                => ['/api/ratings/product-reviews/products/gone/list', 404, 'Not found.'],
	'reviews the object does not use' => ['/api/ratings/other-reviews/products/p1/list', 403, 'This object does not take reviews here.'],
]);

test('with a template, each item is rendered and a More button follows', function (): void {
	itemTemplate('review', '<li class="probe">{{ object.name|e }}: {{ object.value }}</li>');

	$response = get(REVIEWS_OF_P1 . '?template=probe/review&limit=2&sort=created:asc&buttonLabel=Older');
	$html     = (string)$response->getBody();

	$response->assertOk();
	expect($response->getHeaderLine('Content-Type'))->toContain('text/html')
		->and($html)->toContain('<li class="probe">Member 1: 2</li><li class="probe">Member 2: 3</li>')
		->and($html)->toContain('hx-swap="outerHTML"')
		->and($html)->toContain('>Older</button>')
		->and(html_entity_decode($html))->toContain('hx-get="/api/ratings/product-reviews/products/p1/list?page=2&limit=2&sort=created%3Aasc&template=probe%2Freview&buttonLabel=Older"');
});

test('the last page has no More button', function (): void {
	itemTemplate('name-only', '<li class="probe">{{ object.name|e }}</li>');

	$html = (string)get(REVIEWS_OF_P1 . '?template=probe/name-only&limit=10&page=2')->getBody();

	expect($html)->toContain('<li class="probe">Member 2</li>')
		->and($html)->not->toContain('<button');
});

test('a template is never given the private fields', function (): void {
	seedComment('c1', ['email' => 'private@example.com', 'userCollection' => 'auth', 'userId' => 'private-user-id']);
	itemTemplate('comment', '<li>[{{ object.email }}][{{ object.userId }}][{{ object.userCollection }}][{{ object.name|e }}]</li>');

	$html = (string)get(COMMENTS_OF_P1 . '?template=probe/comment')->getBody();

	expect($html)->toContain('<li>[][][][A Visitor]</li>')
		->and($html)->not->toContain('private@example.com')
		->and($html)->not->toContain('private-user-id');
});

test('an HTMX request with no template gets the default items', function (): void {
	$response = get(REVIEWS_OF_P1 . '?limit=2', ['HX-Request' => 'true']);
	$html     = (string)$response->getBody();

	$response->assertOk();
	expect($html)->toContain('cms-review')
		->and($html)->toContain('Title 12')
		->and($html)->toContain('Body 12');
});

// The default items are core's own template, not one of the site's: the
// button asks for the next page the same way, with no template to name.
test('the More button after the default items names no template', function (string $list): void {
	foreach (['one', 'two', 'three'] as $id) {
		seedComment("more-{$id}");
	}

	$html = html_entity_decode((string)get($list . '?limit=2', ['HX-Request' => 'true'])->assertOk()->getBody());

	expect($html)->toContain('class="cms-engagement-more"')
		->toMatch('~hx-get="[^"]*/list\?page=2&limit=2"~')
		->not->toContain('template=');
})->with(['reviews' => [REVIEWS_OF_P1], 'comments' => [COMMENTS_OF_P1]]);

test('the More button label cannot carry markup', function (): void {
	itemTemplate('empty', '<li></li>');

	$html = (string)get(REVIEWS_OF_P1 . '?template=probe/empty&limit=2&buttonLabel=' . rawurlencode('<script>alert(1)</script>') . '&buttonClass=' . rawurlencode('x" onclick="alert(1)'))->getBody();

	expect($html)->toContain('<li></li><li></li><button')
		->and($html)->not->toContain('<script>')
		->and($html)->not->toContain('" onclick="');
});

test('on an edition without ratings the lists answer 403', function (): void {
	$editions = $this->createStub(EditionFeatureService::class);
	$editions->method('can')->willReturnCallback(static fn (EditionFeature $feature): bool => $feature !== EditionFeature::RATINGS);
	test()->keptApp->getContainer()->set(EditionFeatureService::class, $editions);

	expect(getJson(REVIEWS_OF_P1)->getStatusCode())->toBe(403)
		->and(getJson(COMMENTS_OF_P1)->getStatusCode())->toBe(403);
});
