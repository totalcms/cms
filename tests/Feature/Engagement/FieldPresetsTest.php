<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Service\EngagementTargetResolver;
use TotalCMS\Domain\Engagement\Service\ReviewId;
use TotalCMS\Domain\Twig\Service\TwigEngine;

use function TotalCMS\Slim\Pest\putJson;

/**
 * Like, Rating and Reviews are three names for one engine, as Price is a
 * number field with its settings made. The field says what a member gives:
 * a like is one tap, a rating is a value, a review is a value with words.
 * `articles` has a like (`likes`) and a rating (`stars`); `products` has a
 * review (`rating`).
 */
const LIKE_A1  = '/api/ratings/article-likes/articles/a1';
const STARS_A1 = '/api/ratings/article-stars/articles/a1';

beforeEach(function (): void {
	bootEngagementSite();
	signInMember();
});

/** What the member's like or rating of a1 holds in $collection, or null. */
function engagementOnA1(string $collection): ?array
{
	return storedObject($collection, ReviewId::derive('articles', 'a1', 'auth', 'editor-user-test-com'));
}

function presetPage(string $twig): string
{
	return engagementService(TwigEngine::class)->renderString($twig);
}

function presetError(mixed $response): string
{
	return (string)(responseJson($response)['error']['message'] ?? '');
}

// ─── Like ────────────────────────────────────────────────────────────────

test('a like field needs no max: its scale is one', function (): void {
	$target = engagementService(EngagementTargetResolver::class)->forProperty(EngagementKind::Review, 'articles', 'a1', 'likes');

	expect($target->max())->toBe(1)
		->and($target->takesWords())->toBeFalse();
});

test('a member likes an object', function (): void {
	$response = putJson(LIKE_A1, ['value' => 1]);

	$response->assertOk();
	expect(responseJson($response)['aggregate'])->toMatchArray(['max' => 1, 'total' => 1, 'sum' => 1])
		->and(storedObject('articles', 'a1')['likes'])->toMatchArray(['max' => 1, 'total' => 1])
		->and(engagementOnA1('article-likes'))->toMatchArray(['value' => 1, 'title' => '', 'body' => '', 'status' => 'approved']);
});

test('a like is one or nothing', function (): void {
	$response = putJson(LIKE_A1, ['value' => 2]);

	expect($response->getStatusCode())->toBe(422)
		->and(presetError($response))->toBe('Rating must be a whole number from 1 to 1.')
		->and(engagementOnA1('article-likes'))->toBeNull();
});

test('a like takes no title or words', function (array $words): void {
	$response = putJson(LIKE_A1, ['value' => 1] + $words);

	expect($response->getStatusCode())->toBe(422)
		->and(presetError($response))->toBe('No title or text is taken here.')
		->and(engagementOnA1('article-likes'))->toBeNull();
})->with(['a title' => [['title' => 'Nice']], 'words' => [['body' => 'I liked it.']]]);

test('the like widget is one button holding the count, with no fields to write in', function (): void {
	putJson(LIKE_A1, ['value' => 1])->assertOk();

	$html = presetPage("{{ cms.rating.widget('articles', 'a1', {property: 'likes'}) }}");

	expect(substr_count($html, '<button'))->toBe(1)
		->and(substr_count($html, 'cms-rating-count'))->toBe(1)
		->and($html)->toContain('cms-rating-like cms-rating-liked')
		->toContain('<span class="cms-rating-count">1</span></button>')
		->not->toContain('cms-rating-summary')
		->not->toContain('name="title"')
		->not->toContain('name="body"');
});

// ─── Rating ──────────────────────────────────────────────────────────────

test('a member rates an object on the field\'s scale', function (): void {
	$response = putJson(STARS_A1, ['value' => 4]);

	$response->assertOk();
	expect(responseJson($response)['aggregate'])->toMatchArray(['max' => 5, 'total' => 1, 'sum' => 4])
		->and(storedObject('articles', 'a1')['stars'])->toMatchArray(['max' => 5, 'total' => 1, 'average' => 4])
		->and(engagementOnA1('article-stars'))->toMatchArray(['value' => 4, 'title' => '', 'body' => '']);
});

test('a rating takes no title or words', function (array $words): void {
	$response = putJson(STARS_A1, ['value' => 4] + $words);

	expect($response->getStatusCode())->toBe(422)
		->and(presetError($response))->toBe('No title or text is taken here.')
		->and(engagementOnA1('article-stars'))->toBeNull();
})->with(['a title' => [['title' => 'Solid']], 'words' => [['body' => 'Does the job.']]]);

test('a rating has nothing to read, so a low one is not held for a moderator', function (): void {
	engagementService(CollectionSaver::class)->patchCollection('articles', [
		'properties' => ['stars' => ['field' => 'rating', 'settings' => ['max' => 5, 'reviews' => 'article-stars', 'moderateBelow' => 3]]],
	]);

	putJson(STARS_A1, ['value' => 1])->assertOk();

	expect(engagementOnA1('article-stars')['status'])->toBe('approved')
		->and(storedObject('articles', 'a1')['stars']['total'])->toBe(1);
});

test('empty words with a rating are nothing to refuse', function (): void {
	putJson(STARS_A1, ['value' => 3, 'title' => '', 'body' => '  '])->assertOk();

	expect(engagementOnA1('article-stars'))->toMatchArray(['value' => 3, 'title' => '', 'body' => '']);
});

test('a rating is never held for a moderator, since it has no words', function (): void {
	putJson(STARS_A1, ['value' => 5])->assertOk();

	expect(engagementOnA1('article-stars')['status'])->toBe('approved');
});

// A property that was a reviews field once: the words its reviews hold stay
// until their author rates again.
test('rating again drops the words an older review holds', function (): void {
	$id = ReviewId::derive('articles', 'a1', 'auth', 'editor-user-test-com');
	seedEngagement('article-stars', [
		'id' => $id, 'targetCollection' => 'articles', 'targetId' => 'a1', 'userCollection' => 'auth', 'userId' => 'editor-user-test-com',
		'name' => 'Editor', 'value' => 2, 'title' => 'Old title', 'body' => 'Old words.', 'status' => 'approved',
	]);

	putJson(STARS_A1, ['value' => 5])->assertOk();

	expect(engagementOnA1('article-stars'))->toMatchArray(['value' => 5, 'title' => '', 'body' => '', 'status' => 'approved']);
});

test('the rating widget has the stars and no fields to write in', function (): void {
	$html = presetPage("{{ cms.rating.widget('articles', 'a1', {property: 'stars'}) }}");

	expect($html)->toContain('cms-rating-widget')
		->toContain('name="value"')
		->not->toContain('name="title"')
		->not->toContain('name="body"');
});

// ─── Reviews ─────────────────────────────────────────────────────────────

test('a review takes a title and words', function (): void {
	putJson('/api/ratings/product-reviews/products/p1', ['value' => 4, 'title' => 'Solid', 'body' => 'Does the job.'])->assertOk();

	expect(memberReview())->toMatchArray(['value' => 4, 'title' => 'Solid', 'body' => 'Does the job.']);
});

test('the review widget has the fields to write in', function (): void {
	$html = presetPage("{{ cms.rating.widget('products', 'p1') }}");

	expect($html)->toContain('name="value"')
		->toContain('name="title"')
		->toContain('name="body"');
});

// ─── Each field keeps its own numbers ────────────────────────────────────

test('a like and a rating on one object are counted apart', function (): void {
	putJson(LIKE_A1, ['value' => 1])->assertOk();
	putJson(STARS_A1, ['value' => 2])->assertOk();

	$article = storedObject('articles', 'a1');

	expect($article['likes'])->toMatchArray(['max' => 1, 'total' => 1, 'sum' => 1])
		->and($article['stars'])->toMatchArray(['max' => 5, 'total' => 1, 'sum' => 2])
		->and(presetPage("{{ cms.rating.count('articles', 'a1', {property: 'likes'}) }}|{{ cms.rating.average('articles', 'a1', {property: 'stars'}) }}"))->toBe('1|2');
});
