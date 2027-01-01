<?php

declare(strict_types=1);

use TotalCMS\Domain\ApiKey\Service\ApiKeyCreator;
use TotalCMS\Domain\Engagement\Data\EngagementFlash;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\Security\BotProtection;
use TotalCMS\Domain\Security\BotSubmissionGate;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Support\Config;

use function TotalCMS\Slim\Pest\deleteJson;
use function TotalCMS\Slim\Pest\flushHeaders;
use function TotalCMS\Slim\Pest\post;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\putJson;

/**
 * Anyone may comment on an object through /api/comments, signed in or not,
 * where its comments field lets them. Only a signed-in author changes or
 * removes a comment, and only their own.
 */
const COMMENT_ON_P1 = '/api/comments/product-comments/products/p1';

beforeEach(function (): void {
	bootEngagementSite();
	signOutOfEngagementSite();
});

/**
 * Every comment the comments collection holds.
 *
 * @return list<array<string,mixed>>
 */
function commentsOnDisk(): array
{
	return array_map(
		static fn (string $file): array => (array)json_decode((string)file_get_contents($file), true),
		glob(cmsDataDir() . 'product-comments/*.json') ?: [],
	);
}

/** A bot token for the comment form, issued $secondsAgo. */
function commentToken(int $secondsAgo = 10): string
{
	return engagementService(BotProtection::class)->issue('product-comments', 'comment', time() - $secondsAgo);
}

// --- a visitor comments -----------------------------------------------------

test('a visitor comments, and it waits for a moderator', function (): void {
	$response = postJson(COMMENT_ON_P1, ['body' => ' Looks good. ', 'name' => ' Sam ', 'email' => 'sam@example.com', 'website' => 'https://sam.example/']);

	$response->assertOk();
	$stored = commentsOnDisk();
	expect($stored)->toHaveCount(1)
		->and($stored[0])->toMatchArray([
			'targetCollection' => 'products',
			'targetId'         => 'p1',
			'userCollection'   => '',
			'userId'           => '',
			'name'             => 'Sam',
			'email'            => 'sam@example.com',
			'website'          => 'https://sam.example/',
			'body'             => 'Looks good.',
			'status'           => 'pending',
		])
		->and($stored[0]['id'])->toMatch('/^c[0-9a-f]{12}$/')
		->and(productComments('p1')['total'] ?? 0)->toBe(0);
});

test('the answer is the public comment, whether it shows yet, and the aggregate', function (): void {
	$json = responseJson(postJson(COMMENT_ON_P1, ['body' => 'Looks good.', 'name' => 'Sam', 'email' => 'sam@example.com']));

	expect($json['comment'])->toMatchArray(['name' => 'Sam', 'body' => 'Looks good.', 'status' => 'pending', 'mine' => false])
		->and($json['comment']['id'])->toBe(commentsOnDisk()[0]['id'])
		->and($json['comment'])->not->toHaveKeys(['email', 'userId', 'userCollection'])
		->and($json['visible'])->toBeFalse()
		->and($json['aggregate'])->toBe(['total' => 0, 'latest' => '']);
});

test('where comments are not moderated, it shows at once', function (): void {
	engagementFieldSettings('comments', ['moderate' => false]);

	$json = responseJson(postJson(COMMENT_ON_P1, ['body' => 'Looks good.', 'name' => 'Sam']));

	expect($json['visible'])->toBeTrue()
		->and($json['comment']['status'])->toBe('approved')
		->and($json['aggregate']['total'])->toBe(1)
		->and($json['aggregate']['latest'])->toBe(commentsOnDisk()[0]['created'])
		->and(productComments('p1')['total'])->toBe(1);
});

test('what a visitor may not send', function (array $body, string $message): void {
	$response = postJson(COMMENT_ON_P1, $body + ['body' => 'Fine.', 'name' => 'Sam']);

	expect($response->getStatusCode())->toBe(422)
		->and(engagementError($response))->toBe($message)
		->and(commentsOnDisk())->toBe([]);
})->with([
	'no words'             => [['body' => '  '], 'Comment is required.'],
	'words that are a list' => [['body' => ['a']], 'Comment is required.'],
	'too many words'       => [['body' => str_repeat('a', 5001)], 'Comment is too long.'],
	'no name'              => [['name' => ' '], 'Name is required.'],
	'a long name'          => [['name' => str_repeat('n', 81)], 'Name is too long.'],
	'a bad email'          => [['email' => 'not an address'], 'Email address is not valid.'],
	'a script for a site'  => [['website' => 'javascript:alert(1)'], 'Website must be an http or https address.'],
	'a site that is no URL' => [['website' => 'sam.example'], 'Website must be an http or https address.'],
	'another scheme'       => [['website' => 'ftp://sam.example/'], 'Website must be an http or https address.'],
]);

test('the longest comment and name are accepted', function (): void {
	postJson(COMMENT_ON_P1, ['body' => str_repeat('é', 5000), 'name' => str_repeat('n', 80)])->assertOk();

	expect(mb_strlen(commentsOnDisk()[0]['body']))->toBe(5000);
});

test('a visitor cannot say who they are, what it is about, or that it is approved', function (): void {
	postJson(COMMENT_ON_P1, [
		'body' => 'Fine.', 'name' => 'Sam', 'id' => 'mine', 'status' => 'approved', 'userId' => 'admin-user-test-com', 'userCollection' => 'auth',
		'targetId' => 'p2', 'targetCollection' => 'other', 'created' => '2001-01-01T00:00:00+00:00',
	])->assertOk();

	$stored = commentsOnDisk()[0];
	expect($stored)->toMatchArray(['status' => 'pending', 'userId' => '', 'userCollection' => '', 'targetId' => 'p1', 'targetCollection' => 'products'])
		->and($stored['id'])->not->toBe('mine')
		->and($stored['created'])->not->toStartWith('2001');
});

// --- a member comments ------------------------------------------------------

test('a member comments under their own name', function (): void {
	signInMember();

	$json = responseJson(postJson(COMMENT_ON_P1, ['body' => 'From a member.', 'name' => 'Somebody Else', 'email' => 'forged@example.com', 'website' => 'https://me.example/']));

	expect(commentsOnDisk()[0])->toMatchArray([
		'userCollection' => 'auth',
		'userId'         => 'editor-user-test-com',
		'name'           => 'Editor Test User',
		'email'          => '',
		'website'        => 'https://me.example/',
		'body'           => 'From a member.',
	])
		->and($json['comment']['mine'])->toBeTrue()
		->and($json['comment']['name'])->toBe('Editor Test User');
});

// --- who may comment --------------------------------------------------------

test('where signing in is required, a visitor is asked to', function (): void {
	engagementFieldSettings('comments', ['requireLogin' => true]);

	$response = postJson(COMMENT_ON_P1, ['body' => 'Fine.', 'name' => 'Sam']);

	expect($response->getStatusCode())->toBe(401)
		->and(engagementError($response))->toBe('Sign in to comment.')
		->and(commentsOnDisk())->toBe([]);
});

test('where signing in is required, a member needs to be let in by their groups', function (): void {
	engagementFieldSettings('comments', ['requireLogin' => true]);

	signInMember('viewer-user-test-com');
	$refused = postJson(COMMENT_ON_P1, ['body' => 'Fine.']);

	signInMember('editor-user-test-com');
	$allowed = postJson(COMMENT_ON_P1, ['body' => 'Fine.']);

	expect($refused->getStatusCode())->toBe(403)
		->and(engagementError($refused))->toBe('You may not comment here.')
		->and($allowed->getStatusCode())->toBe(200)
		->and(array_column(commentsOnDisk(), 'userId'))->toBe(['editor-user-test-com']);
});

test('where signing in is not required, a member needs no grant', function (): void {
	signInMember('viewer-user-test-com');

	postJson(COMMENT_ON_P1, ['body' => 'Fine.'])->assertOk();

	expect(commentsOnDisk()[0]['userId'])->toBe('viewer-user-test-com');
});

test('an API key is nobody here', function (): void {
	engagementFieldSettings('comments', ['requireLogin' => true]);
	flushHeaders();
	$key = engagementService(ApiKeyCreator::class)->createApiKey('probe', ['methods' => ['*'], 'paths' => ['*']]);

	$response = postJson(COMMENT_ON_P1, ['body' => 'Fine.', 'name' => 'Script'], ['X-API-Key' => $key->key]);

	expect($response->getStatusCode())->toBe(401)
		->and(commentsOnDisk())->toBe([]);
});

test('closed comments take no more', function (): void {
	engagementFieldSettings('comments', ['closed' => true]);

	$response = postJson(COMMENT_ON_P1, ['body' => 'Fine.', 'name' => 'Sam']);

	expect($response->getStatusCode())->toBe(403)
		->and(engagementError($response))->toBe('Comments are closed.')
		->and(commentsOnDisk())->toBe([]);
});

test('an object can close its own thread', function (): void {
	engagementFieldSettings('comments', ['closedProperty' => 'locked']);
	changeProduct('p2', ['locked' => true]);

	$locked = postJson('/api/comments/product-comments/products/p2', ['body' => 'Fine.', 'name' => 'Sam']);
	$open   = postJson(COMMENT_ON_P1, ['body' => 'Fine.', 'name' => 'Sam']);

	expect($locked->getStatusCode())->toBe(403)
		->and(engagementError($locked))->toBe('Comments are closed.')
		->and($open->getStatusCode())->toBe(200)
		->and(array_column(commentsOnDisk(), 'targetId'))->toBe(['p1']);
});

test('a closing property the object does not have closes nothing', function (): void {
	engagementFieldSettings('comments', ['closedProperty' => 'nothing-by-that-name']);

	postJson(COMMENT_ON_P1, ['body' => 'Fine.', 'name' => 'Sam'])->assertOk();
});

test('where a comment cannot go', function (string $url, int $status, string $message): void {
	$response = postJson($url, ['body' => 'Fine.', 'name' => 'Sam']);

	expect($response->getStatusCode())->toBe($status)
		->and(engagementError($response))->toBe($message)
		->and(commentsOnDisk())->toBe([]);
})->with([
	'no such comments collection' => ['/api/comments/nope/products/p1', 404, 'Comments collection not found.'],
	'a reviews collection'        => ['/api/comments/product-reviews/products/p1', 404, 'Comments collection not found.'],
	'a draft'                     => ['/api/comments/product-comments/products/hidden', 404, 'Not found.'],
	'no such object'              => ['/api/comments/product-comments/products/gone', 404, 'Not found.'],
	// Answered as a collection that takes no comments: the route does not say which collections exist.
	'no such target collection'   => ['/api/comments/product-comments/nowhere/p1', 403, 'This object does not take comments here.'],
]);

test('comments the object does not use are refused', function (): void {
	signInAs(test()->keptApp, 'admin-user-test-com', 'auth');
	postJson('/api/collections', ['id' => 'spare-comments', 'schema' => 'comments'])->assertOk();
	signOutOfEngagementSite();

	$response = postJson('/api/comments/spare-comments/products/p1', ['body' => 'Fine.', 'name' => 'Sam']);

	expect($response->getStatusCode())->toBe(403)
		->and(engagementError($response))->toBe('This object does not take comments here.')
		->and(glob(cmsDataDir() . 'spare-comments/*.json'))->toBe([]);
});

// --- bots -------------------------------------------------------------------

test('a comment that a page of another site posts for a visitor is refused', function (): void {
	// A hidden form on someone else's page would post as each of its visitors, past the limit per address.
	$response = postJson(COMMENT_ON_P1, ['body' => 'Buy things.', 'name' => 'Sam'], ['Origin' => 'https://evil.example']);

	expect($response->getStatusCode())->toBe(403)
		->and(commentsOnDisk())->toBe([]);
});

test('a form filled in by a person passes, and its bot fields are not kept', function (): void {
	postJson(COMMENT_ON_P1, ['body' => 'Fine.', 'name' => 'Sam', BotProtection::HONEYPOT_FIELD => '', BotProtection::TIMESTAMP_FIELD => commentToken()])->assertOk();

	expect(commentsOnDisk())->toHaveCount(1)
		->and(commentsOnDisk()[0])->not->toHaveKeys([BotProtection::HONEYPOT_FIELD, BotProtection::TIMESTAMP_FIELD]);
});

test('a bot is answered as if it had commented, and nothing is kept', function (array $fields): void {
	$response = postJson(COMMENT_ON_P1, ['body' => 'Buy things.', 'name' => 'Bot'] + $fields);

	$response->assertOk();
	$json = responseJson($response);
	expect($json['comment'])->toMatchArray(['name' => 'Bot', 'body' => 'Buy things.', 'status' => 'pending', 'mine' => false])
		->and($json['comment']['id'])->toMatch('/^c[0-9a-f]{12}$/')
		->and($json)->toHaveKeys(['aggregate', 'visible'])
		->and(commentsOnDisk())->toBe([]);
})->with([
	'the trap field filled in' => [fn (): array => [BotProtection::HONEYPOT_FIELD => 'x', BotProtection::TIMESTAMP_FIELD => commentToken()]],
	'sent too soon'            => [fn (): array => [BotProtection::HONEYPOT_FIELD => '', BotProtection::TIMESTAMP_FIELD => commentToken(0)]],
	'a made-up token'          => [fn (): array => [BotProtection::HONEYPOT_FIELD => '', BotProtection::TIMESTAMP_FIELD => time() . '.abc']],
	'a token for another form' => [fn (): array => [BotProtection::HONEYPOT_FIELD => '', BotProtection::TIMESTAMP_FIELD => engagementService(BotProtection::class)->issue('product-comments', 'create', time() - 10)]],
]);

test('a bot learns nothing from a comment that would have been refused anyway', function (): void {
	$response = postJson(COMMENT_ON_P1, ['body' => '', 'name' => 'Bot', BotProtection::HONEYPOT_FIELD => 'x', BotProtection::TIMESTAMP_FIELD => commentToken()]);

	expect($response->getStatusCode())->toBe(422)
		->and(engagementError($response))->toBe('Comment is required.');
});

test('a bot is not shown to the listeners', function (): void {
	$asked = 0;
	engagementService(EventDispatcher::class)->listen(CoreEvent::COMMENTS_BEFORE_WRITE, static function () use (&$asked): void {
		++$asked;
	});

	postJson(COMMENT_ON_P1, ['body' => 'Buy things.', 'name' => 'Bot', BotProtection::HONEYPOT_FIELD => 'x', BotProtection::TIMESTAMP_FIELD => commentToken()])->assertOk();

	expect($asked)->toBe(0);
});

test('a form left open too long is told to reload', function (): void {
	$response = postJson(COMMENT_ON_P1, ['body' => 'Fine.', 'name' => 'Sam', BotProtection::HONEYPOT_FIELD => '', BotProtection::TIMESTAMP_FIELD => commentToken(BotProtection::MAX_AGE_SECONDS + 60)]);

	expect($response->getStatusCode())->toBe(422)
		->and(engagementError($response))->toBe(BotSubmissionGate::EXPIRED_MESSAGE)
		->and(commentsOnDisk())->toBe([]);
});

test('a member is not screened as a bot', function (): void {
	signInMember();

	postJson(COMMENT_ON_P1, ['body' => 'Fine.', BotProtection::HONEYPOT_FIELD => 'x', BotProtection::TIMESTAMP_FIELD => 'junk'])->assertOk();

	expect(commentsOnDisk())->toHaveCount(1)
		->and(commentsOnDisk()[0])->not->toHaveKeys([BotProtection::HONEYPOT_FIELD, BotProtection::TIMESTAMP_FIELD]);
});

// --- listeners --------------------------------------------------------------

test('a listener can refuse a comment, with its own words', function (): void {
	$seen = [];
	engagementService(EventDispatcher::class)->listen(CoreEvent::COMMENTS_BEFORE_WRITE, static function (array $event) use (&$seen): void {
		$seen = $event;
		$event['verdict']->deny('That looks like spam.');
	});

	$response = postJson(COMMENT_ON_P1, ['body' => ' Fine. ', 'name' => 'Sam', 'email' => 'sam@example.com']);

	expect($response->getStatusCode())->toBe(403)
		->and(engagementError($response))->toBe('That looks like spam.')
		->and(commentsOnDisk())->toBe([])
		->and(array_diff_key($seen, ['verdict' => 1, 'actor' => 1]))->toBe([
			'operation'        => 'create',
			'collection'       => 'product-comments',
			'targetCollection' => 'products',
			'targetId'         => 'p1',
			'userCollection'   => '',
			'userId'           => '',
			'data'             => ['body' => 'Fine.', 'name' => 'Sam', 'email' => 'sam@example.com', 'website' => ''],
			'existing'         => null,
		]);
});

test('a refusal with no words gets the default ones', function (): void {
	engagementService(EventDispatcher::class)->listen(CoreEvent::COMMENTS_BEFORE_WRITE, static fn (array $event) => $event['verdict']->deny());

	expect(engagementError(postJson(COMMENT_ON_P1, ['body' => 'Fine.', 'name' => 'Sam'])))->toBe('Your comment was not accepted.');
});

// --- the three kinds of caller ----------------------------------------------

test('an HTMX form gets the widget back, saying the comment waits', function (): void {
	$response = postJson(COMMENT_ON_P1, ['body' => 'Fine.', 'name' => 'Sam'], ['HX-Request' => 'true']);
	$html     = (string)$response->getBody();

	$response->assertOk();
	expect($response->getHeaderLine('Content-Type'))->toContain('text/html')
		->and($html)->toContain('cms-comments-widget')
		->and($html)->toContain('Your comment is waiting for approval.');
});

test('an HTMX form is told nothing about waiting when the comment shows', function (): void {
	engagementFieldSettings('comments', ['moderate' => false]);

	$html = (string)postJson(COMMENT_ON_P1, ['body' => 'Fine.', 'name' => 'Sam'], ['HX-Request' => 'true'])->getBody();

	expect($html)->toContain('cms-comments-widget')
		->and($html)->not->toContain('waiting for approval');
});

test('an HTMX form that is refused gets the widget back with the reason', function (): void {
	$response = postJson(COMMENT_ON_P1, ['body' => '', 'name' => 'Sam'], ['HX-Request' => 'true']);

	expect($response->getStatusCode())->toBe(200)
		->and($response->getHeaderLine('X-Response-Error'))->toBe('422')
		->and((string)$response->getBody())->toContain('cms-comments-widget')
		->and((string)$response->getBody())->toContain('Comment is required.');
});

test('a plain form goes back to its page, where the notice waits', function (): void {
	$response = post(COMMENT_ON_P1, ['body' => 'By form.', 'name' => 'Sam'], ['Referer' => 'https://totalcms.test/products/p1']);

	expect($response->getStatusCode())->toBe(303)
		->and($response->getHeaderLine('Location'))->toBe('https://totalcms.test/products/p1')
		->and(commentsOnDisk()[0]['body'])->toBe('By form.')
		->and(engagementService(PhpSession::class)->getFlash()->get(EngagementFlash::notice(EngagementKind::Comment, 'products', 'p1')))->toBe(['Your comment is waiting for approval.']);
});

test('a plain form that is refused goes back, and the reason waits for the page', function (): void {
	$response = post(COMMENT_ON_P1, ['body' => '', 'name' => 'Sam'], ['Referer' => 'https://totalcms.test/products/p1']);

	expect($response->getStatusCode())->toBe(303)
		->and(engagementService(PhpSession::class)->getFlash()->get(EngagementFlash::error(EngagementKind::Comment, 'products', 'p1')))->toBe(['Comment is required.']);
});

test('the answer is never cached', function (): void {
	$response = postJson(COMMENT_ON_P1, ['body' => 'Fine.', 'name' => 'Sam']);

	$response->assertOk();
	expect($response->getHeaderLine('Cache-Control'))->toContain('no-store');
});

test('six comments in ten minutes from one address is one too many', function (): void {
	engagementService(Config::class)->rateLimits = ['comments' => ['max' => 5, 'window' => 600]];
	$from                                        = ['X-Forwarded-For' => '203.0.113.' . random_int(1, 250)];

	for ($i = 1; $i <= 5; ++$i) {
		postJson(COMMENT_ON_P1, ['body' => "Comment {$i}", 'name' => 'Sam'], $from)->assertOk();
	}

	expect(postJson(COMMENT_ON_P1, ['body' => 'Comment 6', 'name' => 'Sam'], $from)->getStatusCode())->toBe(429)
		->and(commentsOnDisk())->toHaveCount(5);
});

test('on an edition without ratings nobody comments', function (): void {
	$editions = $this->createStub(EditionFeatureService::class);
	$editions->method('can')->willReturnCallback(static fn (EditionFeature $feature): bool => $feature !== EditionFeature::RATINGS);
	test()->keptApp->getContainer()->set(EditionFeatureService::class, $editions);

	expect(postJson(COMMENT_ON_P1, ['body' => 'Fine.', 'name' => 'Sam'])->getStatusCode())->toBe(403)
		->and(commentsOnDisk())->toBe([]);
});

// --- an author changes or removes their comment ------------------------------

test('an author changes their comment, and it waits again', function (): void {
	seedComment('c1', ['userCollection' => 'auth', 'userId' => 'editor-user-test-com', 'name' => 'Editor Test User', 'body' => 'First thoughts.']);
	signInMember();

	$response = putJson(COMMENT_ON_P1 . '/c1', ['body' => ' Second thoughts. ', 'name' => 'Forged', 'status' => 'approved', 'userId' => 'x', 'email' => 'x@example.com']);

	$response->assertOk();
	$json = responseJson($response);
	expect(storedObject('product-comments', 'c1'))->toMatchArray(['body' => 'Second thoughts.', 'name' => 'Editor Test User', 'status' => 'pending', 'userId' => 'editor-user-test-com'])
		->and(storedObject('product-comments', 'c1')['email'] ?? '')->toBe('')
		->and($json['comment'])->toMatchArray(['id' => 'c1', 'body' => 'Second thoughts.', 'status' => 'pending', 'mine' => true])
		->and($json['visible'])->toBeFalse()
		->and($json['aggregate']['total'])->toBe(0);
});

test('where comments are not moderated, a changed comment stays up', function (): void {
	engagementFieldSettings('comments', ['moderate' => false]);
	seedComment('c1', ['userCollection' => 'auth', 'userId' => 'editor-user-test-com']);
	signInMember();

	$json = responseJson(putJson(COMMENT_ON_P1 . '/c1', ['body' => 'Second thoughts.']));

	expect($json['visible'])->toBeTrue()
		->and(storedObject('product-comments', 'c1')['status'])->toBe('approved')
		->and($json['aggregate']['total'])->toBe(1);
});

test('sending the same words back changes nothing', function (): void {
	seedComment('c1', ['userCollection' => 'auth', 'userId' => 'editor-user-test-com', 'body' => 'First thoughts.']);
	signInMember();

	putJson(COMMENT_ON_P1 . '/c1', ['body' => 'First thoughts.'])->assertOk();

	expect(storedObject('product-comments', 'c1')['status'])->toBe('approved');
});

test('a changed comment needs words', function (mixed $body, string $message): void {
	seedComment('c1', ['userCollection' => 'auth', 'userId' => 'editor-user-test-com', 'body' => 'First thoughts.']);
	signInMember();

	$response = putJson(COMMENT_ON_P1 . '/c1', $body === null ? [] : ['body' => $body]);

	expect($response->getStatusCode())->toBe(422)
		->and(engagementError($response))->toBe($message)
		->and(storedObject('product-comments', 'c1')['body'])->toBe('First thoughts.');
})->with([
	'none sent' => [null, 'Comment is required.'],
	'blank'     => ['  ', 'Comment is required.'],
	'too many'  => [str_repeat('a', 5001), 'Comment is too long.'],
]);

test('an author removes their comment', function (): void {
	seedComment('c1', ['userCollection' => 'auth', 'userId' => 'editor-user-test-com']);
	seedComment('c2');
	signInMember();

	$response = deleteJson(COMMENT_ON_P1 . '/c1');

	$response->assertOk();
	expect(responseJson($response))->toMatchArray(['deleted' => true])
		->and(responseJson($response)['aggregate']['total'])->toBe(1)
		->and(storedObject('product-comments', 'c1'))->toBeNull()
		->and(storedObject('product-comments', 'c2'))->not->toBeNull();
});

test('nobody changes or removes a comment that is not theirs', function (array $author): void {
	seedComment('c1', $author + ['body' => 'Not yours.']);
	signInMember();

	$put    = putJson(COMMENT_ON_P1 . '/c1', ['body' => 'Mine now.']);
	$delete = deleteJson(COMMENT_ON_P1 . '/c1');

	expect([$put->getStatusCode(), $delete->getStatusCode()])->toBe([403, 403])
		->and(engagementError($put))->toBe('You can only change your own comments.')
		->and(engagementError($delete))->toBe('You can only change your own comments.')
		->and(storedObject('product-comments', 'c1')['body'])->toBe('Not yours.');
})->with([
	'another member'                    => [['userCollection' => 'auth', 'userId' => 'blogger-user-test-com']],
	'a visitor'                         => [['userCollection' => '', 'userId' => '']],
	'the same id in another collection' => [['userCollection' => 'members', 'userId' => 'editor-user-test-com']],
]);

test('a visitor cannot change or remove any comment', function (): void {
	seedComment('c1', ['userCollection' => '', 'userId' => '']);

	expect(putJson(COMMENT_ON_P1 . '/c1', ['body' => 'Mine now.'])->getStatusCode())->toBe(401)
		->and(deleteJson(COMMENT_ON_P1 . '/c1')->getStatusCode())->toBe(401)
		->and(storedObject('product-comments', 'c1'))->not->toBeNull();
});

test('an API key cannot change or remove a comment', function (): void {
	seedComment('c1', ['userCollection' => 'auth', 'userId' => 'editor-user-test-com']);
	flushHeaders();
	$key = engagementService(ApiKeyCreator::class)->createApiKey('probe', ['methods' => ['*'], 'paths' => ['*']]);

	expect(putJson(COMMENT_ON_P1 . '/c1', ['body' => 'By script.'], ['X-API-Key' => $key->key])->getStatusCode())->toBe(403)
		->and(deleteJson(COMMENT_ON_P1 . '/c1', [], ['X-API-Key' => $key->key])->getStatusCode())->toBe(403)
		->and(storedObject('product-comments', 'c1')['body'])->toBe('Nice.');
});

test('a comment is found only where it was made', function (string $url): void {
	seedComment('c1', ['userCollection' => 'auth', 'userId' => 'editor-user-test-com']);
	seedReview('r1', ['user' => 'editor-user-test-com']);
	signInMember();

	$put    = putJson($url, ['body' => 'Mine now.']);
	$delete = deleteJson($url);

	expect([$put->getStatusCode(), $delete->getStatusCode()])->toBe([404, 404])
		->and(engagementError($put))->toBe('Comment not found.')
		->and(storedObject('product-comments', 'c1')['body'])->toBe('Nice.');
})->with([
	'under another object' => ['/api/comments/product-comments/products/p2/c1'],
	'no such comment'      => ['/api/comments/product-comments/products/p1/c999'],
	'a path, not an id'    => ['/api/comments/product-comments/products/p1/..'],
]);

test('a listener is asked before a change and before a removal', function (): void {
	seedComment('c1', ['userCollection' => 'auth', 'userId' => 'editor-user-test-com', 'body' => 'First thoughts.']);
	signInMember();
	$seen = [];
	engagementService(EventDispatcher::class)->listen(CoreEvent::COMMENTS_BEFORE_WRITE, static function (array $event) use (&$seen): void {
		$seen[] = [$event['operation'], $event['userId'], $event['data'], $event['existing']['body'] ?? null];
		$event['verdict']->deny('Not now.');
	});

	$put    = putJson(COMMENT_ON_P1 . '/c1', ['body' => 'Second thoughts.']);
	$delete = deleteJson(COMMENT_ON_P1 . '/c1');

	expect([$put->getStatusCode(), $delete->getStatusCode()])->toBe([403, 403])
		->and(engagementError($put))->toBe('Not now.')
		->and($seen)->toBe([
			['update', 'editor-user-test-com', ['body' => 'Second thoughts.'], 'First thoughts.'],
			['delete', 'editor-user-test-com', [], 'First thoughts.'],
		])
		->and(storedObject('product-comments', 'c1')['body'])->toBe('First thoughts.');
});

test('an author may still change a comment on a closed thread', function (): void {
	engagementFieldSettings('comments', ['closed' => true]);
	seedComment('c1', ['userCollection' => 'auth', 'userId' => 'editor-user-test-com']);
	signInMember();

	putJson(COMMENT_ON_P1 . '/c1', ['body' => 'Second thoughts.'])->assertOk();
	deleteJson(COMMENT_ON_P1 . '/c1')->assertOk();
});

test('a plain form changes and removes a comment', function (): void {
	seedComment('c1', ['userCollection' => 'auth', 'userId' => 'editor-user-test-com']);
	signInMember();

	$put = post(COMMENT_ON_P1 . '/c1', ['_METHOD' => 'PUT', 'body' => 'By form.'], ['Referer' => 'https://totalcms.test/products/p1']);
	expect($put->getStatusCode())->toBe(303)
		->and(storedObject('product-comments', 'c1')['body'])->toBe('By form.');

	$delete = post(COMMENT_ON_P1 . '/c1', ['_METHOD' => 'DELETE'], ['Referer' => 'https://totalcms.test/products/p1']);
	expect($delete->getStatusCode())->toBe(303)
		->and(storedObject('product-comments', 'c1'))->toBeNull();
});
