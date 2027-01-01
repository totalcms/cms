<?php

declare(strict_types=1);

use TotalCMS\Domain\ApiKey\Service\ApiKeyCreator;
use TotalCMS\Domain\Engagement\Data\EngagementFlash;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Service\ReviewId;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Support\Config;

use function TotalCMS\Slim\Pest\deleteJson;
use function TotalCMS\Slim\Pest\flushHeaders;
use function TotalCMS\Slim\Pest\getJson;
use function TotalCMS\Slim\Pest\post;
use function TotalCMS\Slim\Pest\putJson;

/**
 * A signed-in member rates and reviews an object through /api/ratings: one
 * review per member per object, kept under an id only the server derives.
 */
const RATE_P1 = '/api/ratings/product-reviews/products/p1';

beforeEach(function (): void {
	bootEngagementSite();
	signInMember();
});

/** How many reviews the reviews collection holds. */
function reviewCount(): int
{
	return count(glob(cmsDataDir() . 'product-reviews/r*.json') ?: []);
}

function errorOf(mixed $response): string
{
	return (string)(responseJson($response)['error']['message'] ?? '');
}

test('a member rates an object', function (): void {
	$response = putJson(RATE_P1, ['value' => 4, 'title' => 'Solid', 'body' => 'Does the job.']);

	$response->assertOk();
	expect(memberReview())->toMatchArray([
		'targetCollection' => 'products',
		'targetId'         => 'p1',
		'userCollection'   => 'auth',
		'userId'           => 'editor-user-test-com',
		'name'             => 'Editor Test User',
		'value'            => 4,
		'title'            => 'Solid',
		'body'             => 'Does the job.',
		'status'           => 'approved',
	]);
});

test('the answer is the public review and the fresh aggregate', function (): void {
	seedReview('r1', ['value' => 2, 'user' => 'somebody-else']);

	$json = responseJson(putJson(RATE_P1, ['value' => 4, 'title' => 'Solid']));

	expect($json['review'])->toMatchArray(['name' => 'Editor Test User', 'value' => 4, 'title' => 'Solid', 'body' => '', 'status' => 'approved', 'mine' => true])
		->and($json['review'])->not->toHaveKeys(['userId', 'userCollection', 'email'])
		->and($json['aggregate'])->toEqual(['max' => 5, 'total' => 2, 'sum' => 6, 'average' => 3.0, 'counts' => [0, 1, 0, 1, 0]]);
});

test('one review per member, and forged fields are ignored', function (): void {
	putJson(RATE_P1, ['value' => 4, 'userId' => 'sam', 'userCollection' => 'members', 'status' => 'pending', 'targetId' => 'p2', 'name' => 'Forged', 'id' => 'mine'])->assertOk();
	putJson(RATE_P1, ['value' => 5])->assertOk();

	expect(reviewCount())->toBe(1)
		->and(memberReview())->toMatchArray(['value' => 5, 'userId' => 'editor-user-test-com', 'userCollection' => 'auth', 'targetId' => 'p1', 'name' => 'Editor Test User', 'status' => 'approved'])
		->and(productRating('p1')['total'])->toBe(1)
		->and(productRating('p2'))->toBe([]);
});

test('an update keeps the text it does not send, and takes the text it does', function (): void {
	putJson(RATE_P1, ['value' => 4, 'title' => 'Solid', 'body' => 'Does the job.'])->assertOk();

	putJson(RATE_P1, ['value' => 2])->assertOk();
	expect(memberReview())->toMatchArray(['value' => 2, 'title' => 'Solid', 'body' => 'Does the job.']);

	putJson(RATE_P1, ['value' => 2, 'title' => '', 'body' => '  Changed my mind.  '])->assertOk();
	expect(memberReview())->toMatchArray(['title' => '', 'body' => 'Changed my mind.']);
});

test('a number sent as text is taken', function (): void {
	putJson(RATE_P1, ['value' => '3'])->assertOk();

	expect(memberReview()['value'])->toBe(3);
});

test('a value that is not a whole number on the scale is refused', function (mixed $value): void {
	$response = putJson(RATE_P1, ['value' => $value]);

	expect($response->getStatusCode())->toBe(422)
		->and(errorOf($response))->toBe('Rating must be a whole number from 1 to 5.')
		->and(reviewCount())->toBe(0);
})->with([
	'above the scale'  => [6],
	'zero'             => [0],
	'negative'         => [-1],
	'a fraction'       => [4.5],
	'a fraction, text' => ['4.5'],
	'words'            => ['five'],
	'empty'            => [''],
	'a list'           => [[4]],
	'true'             => [true],
	'padded'           => [' 4'],
	'too long'         => ['00000000000000000004'],
]);

test('a review without a value is refused', function (): void {
	$response = putJson(RATE_P1, ['title' => 'No stars']);

	expect($response->getStatusCode())->toBe(422)
		->and(errorOf($response))->toBe('Rating must be a whole number from 1 to 5.');
});

test('text that is too long is refused', function (array $input, string $message): void {
	$response = putJson(RATE_P1, ['value' => 4] + $input);

	expect($response->getStatusCode())->toBe(422)
		->and(errorOf($response))->toBe($message)
		->and(reviewCount())->toBe(0);
})->with([
	'title' => [['title' => str_repeat('é', 201)], 'Title is too long.'],
	'body'  => [['body' => str_repeat('é', 10001)], 'Review is too long.'],
]);

test('text at the limit is taken, counted in characters', function (): void {
	putJson(RATE_P1, ['value' => 4, 'title' => str_repeat('é', 200), 'body' => str_repeat('é', 10000)])->assertOk();

	expect(mb_strlen(memberReview()['body']))->toBe(10000);
});

test('nobody signed in gets 401', function (): void {
	signOutOfEngagementSite();

	expect(putJson(RATE_P1, ['value' => 4])->getStatusCode())->toBe(401)
		->and(getJson(RATE_P1)->getStatusCode())->toBe(401)
		->and(deleteJson(RATE_P1)->getStatusCode())->toBe(401)
		->and(reviewCount())->toBe(0);
});

test('with sign-in switched off for the site, nobody can rate', function (): void {
	signOutOfEngagementSite();
	$config         = engagementService(Config::class);
	$auth           = $config->auth;
	$auth['enable'] = false;
	$config->auth   = $auth;

	$response = putJson(RATE_P1, ['value' => 4]);

	expect($response->getStatusCode())->toBe(401)
		->and(errorOf($response))->toBe('Sign in to review.')
		->and(reviewCount())->toBe(0);
});

test('on an edition without ratings nobody rates', function (): void {
	withoutRatingsEdition();

	expect(putJson(RATE_P1, ['value' => 5])->getStatusCode())->toBe(403)
		->and(getJson(RATE_P1)->getStatusCode())->toBe(403)
		->and(deleteJson(RATE_P1)->getStatusCode())->toBe(403)
		->and(reviewCount())->toBe(0);
});

test('an API key cannot rate', function (): void {
	signOutOfEngagementSite();
	flushHeaders();
	$key = engagementService(ApiKeyCreator::class)->createApiKey('probe', ['methods' => ['*'], 'paths' => ['*']]);

	$response = putJson(RATE_P1, ['value' => 4], ['X-API-Key' => $key->key]);

	expect($response->getStatusCode())->toBe(403)
		->and(reviewCount())->toBe(0);
});

test('a member whose groups do not let them create reviews is refused', function (): void {
	signInMember('viewer-user-test-com');

	$response = putJson(RATE_P1, ['value' => 4]);

	expect($response->getStatusCode())->toBe(403)
		->and(errorOf($response))->toBe('You may not review here.')
		->and(reviewCount())->toBe(0);
});

test('a collection that does not hold reviews is not found', function (string $engagement): void {
	$response = putJson("/api/ratings/{$engagement}/products/p1", ['value' => 4]);

	expect($response->getStatusCode())->toBe(404)
		->and(errorOf($response))->toBe('Reviews collection not found.');
})->with(['no-such-collection', 'product-comments', 'products']);

test('a reviews collection the object does not use is refused', function (): void {
	$response = putJson('/api/ratings/other-reviews/products/p1', ['value' => 4]);

	expect($response->getStatusCode())->toBe(403)
		->and(errorOf($response))->toBe('This object does not take reviews here.')
		->and(storedObject('other-reviews', ReviewId::derive('products', 'p1', 'auth', 'editor-user-test-com')))->toBeNull();
});

test('a draft and a missing object are not found', function (string $target): void {
	$response = putJson("/api/ratings/product-reviews/{$target}", ['value' => 4]);

	expect($response->getStatusCode())->toBe(404)
		->and(errorOf($response))->toBe('Not found.')
		->and(reviewCount())->toBe(0);
})->with(['products/hidden', 'products/no-such-product']);

// A collection that keeps no reviews here answers the same for every id, so
// the answer does not tell which ids it holds, or whether it exists.
test('a collection that takes no reviews here is refused, whether it exists or not', function (): void {
	$response = putJson('/api/ratings/product-reviews/no-such-collection/p1', ['value' => 4]);

	expect($response->getStatusCode())->toBe(403)
		->and(errorOf($response))->toBe('This object does not take reviews here.')
		->and(reviewCount())->toBe(0);
});

test('where reviews cannot be changed, the first one stands', function (): void {
	engagementFieldSettings('rating', ['allowChange' => false]);
	putJson(RATE_P1, ['value' => 4])->assertOk();

	$again  = putJson(RATE_P1, ['value' => 1]);
	$remove = deleteJson(RATE_P1);

	expect($again->getStatusCode())->toBe(403)
		->and(errorOf($again))->toBe('Reviews here cannot be changed.')
		->and($remove->getStatusCode())->toBe(403)
		->and(errorOf($remove))->toBe('Reviews here cannot be changed.')
		->and(memberReview()['value'])->toBe(4);
});

test('a listener can refuse a review, with its own words', function (): void {
	$seen = [];
	engagementService(EventDispatcher::class)->listen(CoreEvent::RATINGS_BEFORE_WRITE, static function (array $event) use (&$seen): void {
		$seen = $event;
		$event['verdict']->deny('Only customers who bought this can review it.');
	});

	$response = putJson(RATE_P1, ['value' => 4, 'title' => ' Nice ']);

	expect($response->getStatusCode())->toBe(403)
		->and(errorOf($response))->toBe('Only customers who bought this can review it.')
		->and(reviewCount())->toBe(0)
		->and($seen['actor']['userId'])->toBe('editor-user-test-com')
		->and(array_diff_key($seen, ['verdict' => 1, 'actor' => 1]))->toBe([
			'operation'        => 'save',
			'collection'       => 'product-reviews',
			'targetCollection' => 'products',
			'targetId'         => 'p1',
			'userCollection'   => 'auth',
			'userId'           => 'editor-user-test-com',
			'data'             => ['value' => 4, 'title' => 'Nice', 'body' => ''],
			'existing'         => null,
		]);
});

test('a refusal with no words gets the default ones', function (): void {
	engagementService(EventDispatcher::class)->listen(CoreEvent::RATINGS_BEFORE_WRITE, static fn (array $event) => $event['verdict']->deny());

	expect(errorOf(putJson(RATE_P1, ['value' => 4])))->toBe('Your review was not accepted.');
});

test('a listener can refuse the removal of a review', function (): void {
	putJson(RATE_P1, ['value' => 4])->assertOk();
	$seen = [];
	engagementService(EventDispatcher::class)->listen(CoreEvent::RATINGS_BEFORE_WRITE, static function (array $event) use (&$seen): void {
		$seen = $event;
		$event['verdict']->deny('Reviews of a purchase stay.');
	});

	$response = deleteJson(RATE_P1);

	expect($response->getStatusCode())->toBe(403)
		->and(errorOf($response))->toBe('Reviews of a purchase stay.')
		->and($seen['operation'])->toBe('delete')
		->and($seen['existing']['value'])->toBe(4)
		->and(memberReview())->not->toBeNull();
});

test('a member reads their own review', function (): void {
	putJson(RATE_P1, ['value' => 4, 'body' => 'Fine.'])->assertOk();

	$response = getJson(RATE_P1);

	$response->assertOk();
	expect(responseJson($response)['review'])->toMatchArray(['value' => 4, 'body' => 'Fine.', 'mine' => true])
		->and(responseJson($response)['review'])->not->toHaveKeys(['userId', 'userCollection']);
});

test('a member with no review reads 404', function (): void {
	seedReview('r1', ['user' => 'somebody-else']);

	$response = getJson(RATE_P1);

	expect($response->getStatusCode())->toBe(404)
		->and(errorOf($response))->toBe('No review.');
});

test('a member removes their review', function (): void {
	seedReview('r1', ['value' => 2, 'user' => 'somebody-else']);
	putJson(RATE_P1, ['value' => 4])->assertOk();

	$response = deleteJson(RATE_P1);

	$response->assertOk();
	expect(responseJson($response))->toEqual(['deleted' => true, 'aggregate' => ['max' => 5, 'total' => 1, 'sum' => 2, 'average' => 2.0, 'counts' => [0, 1, 0, 0, 0]]])
		->and(memberReview())->toBeNull()
		->and(getJson(RATE_P1)->getStatusCode())->toBe(404);
});

test('removing a review that is not there is 404', function (): void {
	$response = deleteJson(RATE_P1);

	expect($response->getStatusCode())->toBe(404)
		->and(errorOf($response))->toBe('No review to delete.');
});

test('the name on a review follows the member on their next save', function (): void {
	putJson(RATE_P1, ['value' => 4])->assertOk();
	$user = storedObject('auth', 'editor-user-test-com');
	asTheSite(fn () => engagementService(ObjectUpdater::class)->updateObject('auth', 'editor-user-test-com', ['name' => 'Ed Renamed'] + $user));

	putJson(RATE_P1, ['value' => 5])->assertOk();

	expect(memberReview()['name'])->toBe('Ed Renamed');
});

test('a like button takes one value', function (): void {
	engagementFieldSettings('rating', ['max' => 1]);

	expect(putJson(RATE_P1, ['value' => 2])->getStatusCode())->toBe(422)
		->and(errorOf(putJson(RATE_P1, ['value' => 2])))->toBe('Rating must be a whole number from 1 to 1.');

	putJson(RATE_P1, ['value' => 1])->assertOk();
	expect(productRating('p1'))->toEqual(['max' => 1, 'total' => 1, 'sum' => 1, 'average' => 1.0, 'counts' => [1]]);
});

test('an HTMX form gets the widget back', function (): void {
	$response = putJson(RATE_P1, ['value' => 4], ['HX-Request' => 'true']);

	$response->assertOk();
	expect($response->getHeaderLine('Content-Type'))->toContain('text/html')
		->and((string)$response->getBody())->toContain('cms-rating-widget');
});

test('an HTMX form that is refused gets the widget back with the reason', function (): void {
	$response = putJson(RATE_P1, ['value' => 9], ['HX-Request' => 'true']);

	expect($response->getStatusCode())->toBe(200)
		->and($response->getHeaderLine('X-Response-Error'))->toBe('422')
		->and((string)$response->getBody())->toContain('cms-rating-widget')
		->and((string)$response->getBody())->toContain('Rating must be a whole number from 1 to 5.');
});

test('a plain form goes back to its page', function (): void {
	$response = post(RATE_P1, ['_METHOD' => 'PUT', 'value' => '4', 'title' => 'By form'], ['Referer' => 'https://totalcms.test/products/p1?tab=reviews']);

	expect($response->getStatusCode())->toBe(303)
		->and($response->getHeaderLine('Location'))->toBe('https://totalcms.test/products/p1?tab=reviews')
		->and(memberReview())->toMatchArray(['value' => 4, 'title' => 'By form']);
});

test('a plain form with no page to go back to goes to the home page', function (): void {
	$response = post(RATE_P1, ['_METHOD' => 'PUT', 'value' => '4']);

	expect($response->getStatusCode())->toBe(303)
		->and($response->getHeaderLine('Location'))->toBe('/')
		->and(memberReview()['value'])->toBe(4);
});

test('a form posted from another site is refused', function (string $referer): void {
	$response = post(RATE_P1, ['_METHOD' => 'PUT', 'value' => '4'], ['Referer' => $referer]);

	expect($response->getStatusCode())->toBe(403)
		->and($response->getHeaderLine('Location'))->toBe('')
		->and(reviewCount())->toBe(0);
})->with(['https://evil.example/products/p1', 'javascript:alert(1)']);

test('a plain form that is refused goes back, and the reason waits for the page', function (): void {
	$response = post(RATE_P1, ['_METHOD' => 'PUT', 'value' => '9'], ['Referer' => 'https://totalcms.test/products/p1']);

	expect($response->getStatusCode())->toBe(303)
		->and($response->getHeaderLine('Location'))->toBe('https://totalcms.test/products/p1')
		->and(engagementService(PhpSession::class)->getFlash()->get(EngagementFlash::error(EngagementKind::Review, 'products', 'p1')))->toBe(['Rating must be a whole number from 1 to 5.'])
		->and(reviewCount())->toBe(0);
});

test('a plain form removes a review and goes back', function (): void {
	putJson(RATE_P1, ['value' => 4])->assertOk();

	$response = post(RATE_P1, ['_METHOD' => 'DELETE'], ['Referer' => 'https://totalcms.test/products/p1']);

	expect($response->getStatusCode())->toBe(303)
		->and(memberReview())->toBeNull();
});

test('the answers are never cached', function (): void {
	$saved = putJson(RATE_P1, ['value' => 4]);
	$mine  = getJson(RATE_P1);

	expect([$saved->getStatusCode(), $mine->getStatusCode()])->toBe([200, 200])
		->and($saved->getHeaderLine('Cache-Control'))->toContain('no-store')
		->and($mine->getHeaderLine('Cache-Control'))->toContain('no-store');
});

test('ratings from one address are limited', function (): void {
	$config             = engagementService(Config::class);
	$config->rateLimits = ['ratings' => ['max' => 2, 'window' => 600]];
	$from               = ['X-Forwarded-For' => '203.0.113.' . random_int(1, 250)];

	putJson(RATE_P1, ['value' => 4], $from)->assertOk();
	putJson(RATE_P1, ['value' => 5], $from)->assertOk();

	expect(putJson(RATE_P1, ['value' => 1], $from)->getStatusCode())->toBe(429)
		->and(memberReview()['value'])->toBe(5)
		->and(getJson(RATE_P1, $from)->getStatusCode())->toBe(200);
});
