<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use TotalCMS\Domain\Auth\Account\Service\PasswordResetService;
use TotalCMS\Domain\Mailer\Service\EmailSender;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;

use function TotalCMS\Slim\Pest\patchJson;
use function TotalCMS\Slim\Pest\putJson;

/*
 * An account is told by email that its password was changed, whatever
 * changed it. Each test goes through the real route or service: the notice
 * hangs on the `object.updated` every one of them ends in, so the thing to
 * prove is that each of them does reach it, and that nothing else does.
 */
const NOTICE_MEMBER = 'blogger-user-test-com';
const NOTICE_EMAIL  = 'blogger-user@test.com';

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());

	/** @var ContainerInterface $container */
	$container       = $this->app->getContainer();
	$this->container = $container;

	$this->sent = [];
	$sender     = $this->createStub(EmailSender::class);
	$sender->method('send')->willReturnCallback(function (array $email): OperationResult {
		$this->sent[] = $email;

		return OperationResult::success('sent');
	});
	$container->set(EmailSender::class, $sender);

	signInAs($this->app, NOTICE_MEMBER, 'auth');
});

it('mails the member who changes their own password', function (): void {
	patchJson('/api/collections/auth/' . NOTICE_MEMBER, ['password' => 'a-new-password-1'])->assertOk();

	expect($this->sent)->toHaveCount(1)
		->and($this->sent[0]['to'])->toBe(NOTICE_EMAIL)
		->and($this->sent[0]['subject'])->toBe('Your Password Was Changed')
		->and($this->sent[0]['bodyHtml'])->toContain('<h1>Your password was changed</h1>', '/admin/forgot-password</a>')
		->and($this->sent[0]['bodyHtml'])->not->toContain('a-new-password-1');
});

it('says nothing for a save that leaves the password as it was', function (): void {
	patchJson('/api/collections/auth/' . NOTICE_MEMBER, ['name' => 'Renamed'])->assertOk();

	$record = (array)json_decode((string)file_get_contents(cmsDataDir() . 'auth/' . NOTICE_MEMBER . '.json'), true);
	unset($record['password']);
	putJson('/api/collections/auth/' . NOTICE_MEMBER, array_merge($record, ['name' => 'Renamed again']))->assertOk();

	expect($this->sent)->toBe([]);
});

it('mails after a reset through the emailed link', function (): void {
	$reset = $this->container->get(PasswordResetService::class);
	$token = $reset->createResetToken(NOTICE_EMAIL, 'auth');
	expect($token->success)->toBeTrue();

	expect($reset->resetPassword((string)$token->data['token'], 'a-new-password-2')->success)->toBeTrue()
		->and(array_column($this->sent, 'subject'))->toContain('Your Password Was Changed');
});

it('goes to the address the account had before a save that changes both', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	patchJson('/api/collections/auth/' . NOTICE_MEMBER, ['email' => 'taken-over@example.test', 'password' => 'a-new-password-3'])->assertOk();

	expect(array_column($this->sent, 'to'))->toBe([NOTICE_EMAIL]);
});

it('is silent when the setting is off', function (): void {
	$config       = $this->container->get(Config::class);
	$auth         = $config->auth;
	$config->auth = ['passwordChangeNotice' => false] + $auth;

	try {
		patchJson('/api/collections/auth/' . NOTICE_MEMBER, ['password' => 'a-new-password-4'])->assertOk();
	} finally {
		$config->auth = $auth;
	}

	expect($this->sent)->toBe([]);
});
