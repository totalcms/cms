<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use TotalCMS\Domain\Auth\Account\Service\EmailChangeHold;
use TotalCMS\Domain\Auth\Account\Service\PasswordResetService;
use TotalCMS\Domain\Auth\Actor\Service\ActorResolver;
use TotalCMS\Domain\Mailer\Service\EmailSender;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Domain\Twig\Adapter\AuthTwigAdapter;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\patchJson;
use function TotalCMS\Slim\Pest\post;
use function TotalCMS\Slim\Pest\putJson;
use function TotalCMS\Slim\Pest\withHeader;

/**
 * A member's change of their own email on a collection with Require Email
 * Verification on, end to end with auth ON: the new address waits until it
 * is confirmed from its own mailbox, and the old one stays the live one.
 *
 * `blogger-user-test-com` (blogger-user@test.com) is the member: the
 * `blogger` group grants nothing on `auth`, so the only write they have
 * there is the save of their own record.
 */
const EMAIL_MEMBER = 'blogger-user-test-com';
const EMAIL_OLD    = 'blogger-user@test.com';
const EMAIL_NEW    = 'new-address@example.test';

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());

	/** @var ContainerInterface $container */
	$container = $this->app->getContainer();

	$this->sent = [];
	$sender     = $this->createStub(EmailSender::class);
	$sender->method('send')->willReturnCallback(function (array $email): OperationResult {
		$this->sent[] = $email;

		return OperationResult::success('sent');
	});
	$container->set(EmailSender::class, $sender);

	signInAs($this->app, 'admin-user-test-com', 'auth');
	patchJson('/api/collections/auth', ['requireEmailVerification' => true])->assertOk();
	signInAs($this->app, EMAIL_MEMBER, 'auth');
});

/** The email stored on a user of `auth`, read from disk. */
function storedEmailOf(string $userId): string
{
	$record = (array)json_decode((string)file_get_contents(cmsDataDir() . "auth/{$userId}.json"), true);

	return (string)($record['email'] ?? '');
}

/**
 * The token in the newest sent mail that links to $route
 * (`confirm-email` or `cancel-email-change`).
 *
 * @param list<array<string,mixed>> $sent
 */
function emailChangeToken(array $sent, string $route): string
{
	foreach (array_reverse($sent) as $mail) {
		if (preg_match('#/admin/' . preg_quote($route, '#') . '/([a-f0-9]{64})#', (string)($mail['bodyHtml'] ?? ''), $match) === 1) {
			return $match[1];
		}
	}

	return '';
}

/** @return array<string,mixed> */
function emailChangeBody(mixed $response): array
{
	return (array)json_decode((string)$response->getBody(), true);
}

describe('asking for the change', function (): void {
	it('keeps the old address and says the new one is waiting', function (): void {
		$response = patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW, 'name' => 'Renamed']);

		$response->assertOk();
		$body = emailChangeBody($response);

		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_OLD);
		expect($body['data']['email'])->toBe(EMAIL_OLD);
		expect($body['data']['name'])->toBe('Renamed');
		expect($body['meta']['emailChangePending'])->toBeTrue();
		expect($body['meta']['pendingEmail'])->toBe(EMAIL_NEW);
	});

	it('holds a whole-object PUT the same way', function (): void {
		$record = (array)json_decode((string)file_get_contents(cmsDataDir() . 'auth/' . EMAIL_MEMBER . '.json'), true);
		unset($record['password']);

		$response = putJson('/api/collections/auth/' . EMAIL_MEMBER, array_merge($record, ['email' => EMAIL_NEW]));

		$response->assertOk();
		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_OLD);
		expect(emailChangeBody($response)['meta']['pendingEmail'])->toBe(EMAIL_NEW);
	});

	it('refuses a write to the email property alone that is not a plain address', function (): void {
		$response = putJson('/api/collections/auth/' . EMAIL_MEMBER . '/email', ['email' => EMAIL_NEW]);

		expect($response->getStatusCode())->toBe(400);
		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_OLD);
		expect($this->sent)->toBe([]);
	});

	it('sends the confirm link to the new address and a notice to the old one', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();

		expect($this->sent)->toHaveCount(2);

		$to = array_column($this->sent, 'bodyHtml', 'to');
		expect($to)->toHaveKeys([EMAIL_NEW, EMAIL_OLD]);
		expect($to[EMAIL_NEW])->toContain('/admin/confirm-email/');
		expect($to[EMAIL_OLD])->toContain('/admin/cancel-email-change/')->toContain(EMAIL_NEW);
		// The confirm link must reach the new mailbox only: it is the proof.
		expect($to[EMAIL_OLD])->not->toContain('/admin/confirm-email/');
	});

	it('saves at once and reports nothing when the email did not change', function (): void {
		$response = patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['name' => 'Renamed', 'email' => EMAIL_OLD]);

		$response->assertOk();
		expect(emailChangeBody($response)['meta'] ?? [])->not->toHaveKey('emailChangePending');
		expect($this->sent)->toBe([]);
	});

	it('saves at once on a collection that does not verify email', function (): void {
		signInAs($this->app, 'admin-user-test-com', 'auth');
		patchJson('/api/collections/auth', ['requireEmailVerification' => false])->assertOk();
		signInAs($this->app, EMAIL_MEMBER, 'auth');

		$response = patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW]);

		$response->assertOk();
		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_NEW);
		expect(emailChangeBody($response)['meta'] ?? [])->not->toHaveKey('emailChangePending');
		expect($this->sent)->toBe([]);
	});

	it('lets an admin set a member\'s email directly', function (): void {
		signInAs($this->app, 'admin-user-test-com', 'auth');

		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();

		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_NEW);
		expect($this->sent)->toBe([]);
	});

	it('lets an admin set their own email directly', function (): void {
		signInAs($this->app, 'admin-user-test-com', 'auth');

		patchJson('/api/collections/auth/admin-user-test-com', ['email' => EMAIL_NEW])->assertOk();

		expect(storedEmailOf('admin-user-test-com'))->toBe(EMAIL_NEW);
		expect($this->sent)->toBe([]);
	});

	it('refuses an address another user of the collection has', function (): void {
		$response = patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => 'editor-user@test.com']);

		expect($response->getStatusCode())->toBe(400);
		expect($this->sent)->toBe([]);
		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_OLD);
	});

	it('refuses an address that is not an email address', function (): void {
		$response = patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => 'not an address']);

		expect($response->getStatusCode())->toBe(400);
		expect($this->sent)->toBe([]);
	});

	it('sends nothing more when the same address is asked for again straight away', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$first = emailChangeToken($this->sent, 'confirm-email');

		$response = patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW, 'name' => 'Again']);

		$response->assertOk();
		expect($this->sent)->toHaveCount(2);
		expect(emailChangeBody($response)['meta']['pendingEmail'])->toBe(EMAIL_NEW);
		// The first link still works.
		post('/admin/confirm-email/' . $first);
		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_NEW);
	});

	it('stops sending once the member has asked too often', function (): void {
		/** @var Config $config */
		$config                = $this->app->getContainer()->get(Config::class);
		$auth                  = $config->auth;
		$auth['mailRatePerIp'] = 2;
		$config->auth          = $auth;

		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => 'one@example.test'])->assertOk();
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => 'two@example.test'])->assertOk();
		$sent = count($this->sent);

		$response = patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => 'three@example.test']);

		expect($response->getStatusCode())->toBe(400);
		expect($this->sent)->toHaveCount($sent);
	});
});

describe('confirming', function (): void {
	it('changes nothing when the link is only opened', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$token = emailChangeToken($this->sent, 'confirm-email');

		// A mail scanner opens every link in a message. Opening is not confirming.
		get('/admin/confirm-email/' . $token)->assertOk()->assertSee(EMAIL_NEW);

		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_OLD);
	});

	it('makes the new address the live one when the button is pressed', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$token = emailChangeToken($this->sent, 'confirm-email');

		$response = post('/admin/confirm-email/' . $token);

		expect($response->getStatusCode())->toBe(302);
		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_NEW);
	});

	it('works for someone who is not signed in', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$token = emailChangeToken($this->sent, 'confirm-email');

		/** @var PhpSession $session */
		$session = $this->app->getContainer()->get(PhpSession::class);
		$session->delete(SessionKeys::AUTH_USER);
		$session->delete(SessionKeys::AUTH_COLLECTION);

		post('/admin/confirm-email/' . $token);

		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_NEW);
	});

	it('takes a link once only', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$token = emailChangeToken($this->sent, 'confirm-email');
		post('/admin/confirm-email/' . $token);

		signInAs($this->app, 'admin-user-test-com', 'auth');
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_OLD])->assertOk();

		post('/admin/confirm-email/' . $token);

		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_OLD);
	});

	it('returns the member to the page they asked from', function (): void {
		// Full URLs, as a browser sends them: the page is only trusted as a
		// return address when its host is the host of the request.
		withHeader('Referer', 'http://totalcms.test/account/profile');
		patchJson('http://totalcms.test/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$token = emailChangeToken($this->sent, 'confirm-email');
		withHeader('Referer', '');

		$response = post('http://totalcms.test/admin/confirm-email/' . $token);

		expect($response->getHeaderLine('Location'))->toBe('http://totalcms.test/account/profile');
	});

	it('does not return to a page of another site', function (): void {
		// A token caller (no cookie, so no origin check) can send any Referer.
		$container = $this->app->getContainer();
		$hold      = $container->get(EmailChangeHold::class);
		$hold->forRequest(
			(new ServerRequestFactory())->createServerRequest('PATCH', 'http://totalcms.test/api/collections/auth/' . EMAIL_MEMBER)
				->withHeader('Referer', 'https://elsewhere.example/landing'),
		);

		$data = $hold->apply(
			$container->get(ActorResolver::class)->forUser(EMAIL_MEMBER, 'auth'),
			'auth',
			EMAIL_MEMBER,
			['id' => EMAIL_MEMBER, 'email' => EMAIL_NEW],
		);
		$token = emailChangeToken($this->sent, 'confirm-email');

		expect($data['email'])->toBe(EMAIL_OLD);
		expect(post('http://totalcms.test/admin/confirm-email/' . $token)->getHeaderLine('Location'))->not->toContain('elsewhere.example');
	});

	it('refuses a link once a newer request has replaced it', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$older = emailChangeToken($this->sent, 'confirm-email');
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => 'second@example.test'])->assertOk();
		$newer = emailChangeToken($this->sent, 'confirm-email');

		expect($newer)->not->toBe($older);

		post('/admin/confirm-email/' . $older);
		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_OLD);

		post('/admin/confirm-email/' . $newer);
		expect(storedEmailOf(EMAIL_MEMBER))->toBe('second@example.test');
	});

	it('refuses the link when an admin has changed the email in between', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$token = emailChangeToken($this->sent, 'confirm-email');

		signInAs($this->app, 'admin-user-test-com', 'auth');
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => 'set-by-admin@example.test'])->assertOk();

		post('/admin/confirm-email/' . $token);

		expect(storedEmailOf(EMAIL_MEMBER))->toBe('set-by-admin@example.test');
	});

	it('refuses the link when someone else took the address in between', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$token = emailChangeToken($this->sent, 'confirm-email');

		signInAs($this->app, 'admin-user-test-com', 'auth');
		patchJson('/api/collections/auth/editor-user-test-com', ['email' => EMAIL_NEW])->assertOk();

		$response = post('/admin/confirm-email/' . $token);

		expect($response->getStatusCode())->toBe(302);
		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_OLD);
	});

	it('ends a password reset link that was sent to the old address', function (): void {
		/** @var PasswordResetService $resets */
		$resets = $this->app->getContainer()->get(PasswordResetService::class);
		$reset  = (string)$resets->createResetToken(EMAIL_OLD, 'auth')->data['token'];
		expect($resets->validateToken($reset)->success)->toBeTrue();

		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		post('/admin/confirm-email/' . emailChangeToken($this->sent, 'confirm-email'));

		expect($resets->validateToken($reset)->success)->toBeFalse();
	});
});

describe('canceling', function (): void {
	it('lets the member cancel from their account', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$token = emailChangeToken($this->sent, 'confirm-email');

		post('/admin/email-change/cancel');
		post('/admin/confirm-email/' . $token);

		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_OLD);
	});

	it('changes nothing when the cancel link in the notice is only opened', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$confirm = emailChangeToken($this->sent, 'confirm-email');
		$cancel  = emailChangeToken($this->sent, 'cancel-email-change');

		get('/admin/cancel-email-change/' . $cancel)->assertOk()->assertSee(EMAIL_NEW);
		post('/admin/confirm-email/' . $confirm);

		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_NEW);
	});

	it('cancels from the notice sent to the old address', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$confirm = emailChangeToken($this->sent, 'confirm-email');
		$cancel  = emailChangeToken($this->sent, 'cancel-email-change');

		expect(post('/admin/cancel-email-change/' . $cancel)->getStatusCode())->toBe(302);
		post('/admin/confirm-email/' . $confirm);

		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_OLD);
	});

	it('does not take the cancel token as a confirm token', function (): void {
		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		$cancel = emailChangeToken($this->sent, 'cancel-email-change');

		post('/admin/confirm-email/' . $cancel);

		expect(storedEmailOf(EMAIL_MEMBER))->toBe(EMAIL_OLD);
	});
});

describe('templates', function (): void {
	it('tells a template which address is waiting, and nothing once it is settled', function (): void {
		/** @var AuthTwigAdapter $auth */
		$auth = $this->app->getContainer()->get(AuthTwigAdapter::class);
		expect($auth->pendingEmail())->toBe('');

		patchJson('/api/collections/auth/' . EMAIL_MEMBER, ['email' => EMAIL_NEW])->assertOk();
		expect($auth->pendingEmail())->toBe(EMAIL_NEW);

		post('/admin/confirm-email/' . emailChangeToken($this->sent, 'confirm-email'));
		expect($auth->pendingEmail())->toBe('');
	});

	it('gives a template the address a cancel form posts to', function (): void {
		/** @var AuthTwigAdapter $auth */
		$auth = $this->app->getContainer()->get(AuthTwigAdapter::class);

		expect($auth->cancelEmailChange('/account'))->toEndWith('/admin/email-change/cancel?redirect=%2Faccount');
	});
});
