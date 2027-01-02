<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Auth;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use TotalCMS\Domain\Auth\Account\Service\AuthMailer;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Auth\Login\Service\UserValidationService;
use TotalCMS\Domain\Mailer\Service\EmailSender;
use TotalCMS\Domain\Mailer\Service\EmailService;
use TotalCMS\Domain\Mailer\Service\InkyRenderer;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Property\Data\StringData;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;

/**
 * The reset and verification emails, sent from one place. Three actions used
 * to each build the link, the expiry and the mailer-or-template choice.
 */
#[AllowMockObjectsWithoutExpectations]
final class AuthMailerTest extends TestCase
{
	private EmailService&MockObject $emailService;
	private EmailSender&MockObject $emailSender;
	private TwigEngine&MockObject $twig;
	private UserValidationService&MockObject $users;
	private InkyRenderer $inky;
	private Config $config;

	protected function setUp(): void
	{
		$this->emailService = $this->createMock(EmailService::class);
		$this->emailSender  = $this->createMock(EmailSender::class);
		$this->twig         = $this->createMock(TwigEngine::class);
		$this->users        = $this->createMock(UserValidationService::class);
		$this->inky         = fakeInkyRenderer($this->createStub(LoggerFactory::class));
		$this->config       = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$this->config->url  = 'https://example.com';
		$this->config->api  = '/cms';
		$this->config->auth = ['collection' => 'auth', 'resetTokenExpiry' => 45, 'verificationTokenExpiry' => 60];
	}

	private function mailer(): AuthMailer
	{
		return new AuthMailer($this->emailService, $this->emailSender, $this->twig, $this->users, $this->config, $this->inky, new TranslationService($this->config, dirname(__DIR__, 4) . '/resources/translations'), new ActorContext());
	}

	public function testResetUsesTheBuiltInTemplateWithTheUsersNameAndAnAbsoluteLink(): void
	{
		$this->users->expects($this->atLeastOnce())->method('findUserByEmail')->with('a@b.c', 'members')->willReturn(new ObjectData('joe', ['name' => new StringData('Joe')]));
		$this->twig->expects($this->once())->method('render')
			->with('email/password-reset.twig', ['name' => 'Joe', 'inky' => false, 'resetUrl' => 'https://example.com/cms/admin/reset-password/tok?collection=members', 'expiryMinutes' => 45])
			->willReturn('<p>reset</p>');
		$this->emailSender->expects($this->once())->method('send')
			->with(['to' => 'a@b.c', 'toName' => 'Joe', 'subject' => 'Password Reset Request', 'preheader' => 'Use the link inside to set a new password.', 'bodyHtml' => '<p>reset</p>'])
			->willReturn(OperationResult::success('sent'));

		$this->assertTrue($this->mailer()->sendPasswordReset('a@b.c', 'tok', 'members')->success);
	}

	public function testResetLinkCarriesWhereTheVisitorStarted(): void
	{
		$this->users->method('findUserByEmail')->willReturn(null);
		$this->twig->expects($this->once())->method('render')
			->with('email/password-reset.twig', $this->callback(fn (array $v): bool => $v['resetUrl'] === 'https://example.com/cms/admin/reset-password/tok?collection=members&redirect=%2Fes%2Fprivate'))
			->willReturn('<p>reset</p>');
		$this->emailSender->method('send')->willReturn(OperationResult::success('sent'));

		$this->mailer()->sendPasswordReset('a@b.c', 'tok', 'members', '/es/private');
	}

	public function testResetLinkNamesNoCollectionForTheDefaultOne(): void
	{
		$this->users->method('findUserByEmail')->willReturn(null);
		$this->twig->expects($this->once())->method('render')
			->with('email/password-reset.twig', $this->callback(fn (array $v): bool => $v['resetUrl'] === 'https://example.com/cms/admin/reset-password/tok'))
			->willReturn('<p>reset</p>');
		$this->emailSender->method('send')->willReturn(OperationResult::success('sent'));

		$this->mailer()->sendPasswordReset('a@b.c', 'tok', 'auth');
	}

	public function testResetGoesThroughTheCustomMailerWhenConfigured(): void
	{
		$this->config->auth['forgotPasswordMailerId'] = 'reset-mail';
		$this->users->method('findUserByEmail')->willReturn(null);
		$this->twig->expects($this->never())->method('render');
		$this->emailService->expects($this->once())->method('sendEmail')
			->with('reset-mail', $this->callback(fn (array $v): bool => $v['email'] === 'a@b.c' && $v['name'] === '' && $v['user'] === [] && $v['collection'] === 'members' && $v['expiryMinutes'] === 45))
			->willReturn(OperationResult::success('sent'));

		$this->mailer()->sendPasswordReset('a@b.c', 'tok', 'members');
	}

	public function testVerificationCarriesTheNameItWasGivenAndItsOwnExpiry(): void
	{
		$this->twig->expects($this->once())->method('render')
			->with('email/verify-email.twig', ['name' => 'New User', 'inky' => false, 'verifyUrl' => 'https://example.com/cms/admin/verify-email/v1', 'expiryMinutes' => 60])
			->willReturn('<p>verify</p>');
		$this->emailSender->expects($this->once())->method('send')
			->with($this->callback(fn (array $m): bool => $m['subject'] === 'Verify Your Email' && $m['toName'] === 'New User' && str_starts_with($m['preheader'], 'One step left')))
			->willReturn(OperationResult::success('sent'));

		$this->mailer()->sendVerification('n@b.c', 'v1', 'members', 'New User');
	}

	public function testTheBuiltInTemplateIsToldWhenInkyBuildsTheMail(): void
	{
		$this->inky = fakeInkyRenderer($this->createStub(LoggerFactory::class), true);
		$this->twig->expects($this->once())->method('render')
			->with('email/password-reset.twig', $this->callback(fn (array $v): bool => $v['inky'] === true))
			->willReturn('<p>reset</p>');
		$this->emailSender->method('send')->willReturn(OperationResult::success('sent'));

		$this->mailer()->sendPasswordReset('a@b.c', 'tok', 'auth');
	}

	public function testEmailChangeConfirmGoesToTheNewAddressWithTheConfirmLink(): void
	{
		$this->twig->expects($this->once())->method('render')
			->with('email/confirm-email-change.twig', [
				'name'          => 'Sam',
				'inky'          => false,
				'confirmUrl'    => 'https://example.com/cms/admin/confirm-email/c1',
				'expiryMinutes' => 60,
				'newEmail'      => 'new@b.c',
				'currentEmail'  => 'old@b.c',
			])
			->willReturn('<p>confirm</p>');
		$this->emailSender->expects($this->once())->method('send')
			->with($this->callback(fn (array $m): bool => $m['to'] === 'new@b.c' && $m['subject'] === 'Confirm Your New Email' && $m['toName'] === 'Sam'))
			->willReturn(OperationResult::success('sent'));

		$this->mailer()->sendEmailChangeConfirm('new@b.c', 'c1', 'members', 'Sam', 'old@b.c');
	}

	public function testEmailChangeNoticeGoesToTheCurrentAddressWithTheCancelLink(): void
	{
		$this->twig->expects($this->once())->method('render')
			->with('email/email-change-notice.twig', [
				'name'          => 'Sam',
				'inky'          => false,
				'cancelUrl'     => 'https://example.com/cms/admin/cancel-email-change/x1',
				'expiryMinutes' => 60,
				'newEmail'      => 'new@b.c',
				'currentEmail'  => 'old@b.c',
			])
			->willReturn('<p>notice</p>');
		$this->emailSender->expects($this->once())->method('send')
			->with($this->callback(fn (array $m): bool => $m['to'] === 'old@b.c' && $m['subject'] === 'Your Email Address Is Being Changed'))
			->willReturn(OperationResult::success('sent'));

		$this->mailer()->sendEmailChangeNotice('old@b.c', 'x1', 'members', 'Sam', 'new@b.c');
	}

	public function testPasswordChangeNoticeLinksToTheForgotPasswordFormOfItsCollection(): void
	{
		$links = [];
		$this->twig->method('render')->willReturnCallback(function (string $template, array $vars) use (&$links): string {
			$this->assertSame('email/password-changed.twig', $template);
			$links[] = $vars['forgotPasswordUrl'];

			return '<p>changed</p>';
		});
		$this->emailSender->expects($this->exactly(2))->method('send')
			->with($this->callback(fn (array $m): bool => $m['to'] === 'a@b.c' && $m['subject'] === 'Your Password Was Changed'))
			->willReturn(OperationResult::success('sent'));

		$this->mailer()->sendPasswordChanged('a@b.c', 'auth', 'Sam');
		$this->mailer()->sendPasswordChanged('a@b.c', 'members', 'Sam');

		$this->assertSame(['https://example.com/cms/admin/forgot-password', 'https://example.com/cms/admin/forgot-password/members'], $links);
	}

	public function testPasswordChangeNoticeGoesThroughItsCustomMailerWhenConfigured(): void
	{
		$this->config->auth['passwordChangeMailerId'] = 'changed-mail';
		$this->twig->expects($this->never())->method('render');
		$this->emailService->expects($this->once())->method('sendEmail')
			->with('changed-mail', ['email' => 'a@b.c', 'name' => 'Sam', 'collection' => 'members', 'forgotPasswordUrl' => 'https://example.com/cms/admin/forgot-password/members'])
			->willReturn(OperationResult::success('sent'));

		$this->assertTrue($this->mailer()->sendPasswordChanged('a@b.c', 'members', 'Sam')->success);
	}

	public function testEachEmailChangeMailGoesThroughItsOwnCustomMailerWhenConfigured(): void
	{
		$this->config->auth['emailChangeMailerId']       = 'confirm-mail';
		$this->config->auth['emailChangeNoticeMailerId'] = 'notice-mail';
		$this->twig->expects($this->never())->method('render');

		$sent = [];
		$this->emailService->expects($this->exactly(2))->method('sendEmail')
			->willReturnCallback(function (string $mailerId, array $vars) use (&$sent): OperationResult {
				$sent[$mailerId] = $vars;

				return OperationResult::success('sent');
			});

		$this->mailer()->sendEmailChangeConfirm('new@b.c', 'c1', 'members', 'Sam', 'old@b.c');
		$this->mailer()->sendEmailChangeNotice('old@b.c', 'x1', 'members', 'Sam', 'new@b.c');

		$this->assertSame('new@b.c', $sent['confirm-mail']['email']);
		$this->assertSame('https://example.com/cms/admin/confirm-email/c1', $sent['confirm-mail']['confirmUrl']);
		$this->assertSame('members', $sent['confirm-mail']['collection']);
		$this->assertSame('old@b.c', $sent['notice-mail']['email']);
		$this->assertSame('https://example.com/cms/admin/cancel-email-change/x1', $sent['notice-mail']['cancelUrl']);
		$this->assertSame('new@b.c', $sent['notice-mail']['newEmail']);
		$this->assertArrayNotHasKey('confirmUrl', $sent['notice-mail']);
	}

	public function testATemplateFailureIsAFailedResultNotAnException(): void
	{
		$this->twig->method('render')->willThrowException(new \RuntimeException('template missing'));

		$result = $this->mailer()->sendVerification('n@b.c', 'v1', 'members');

		$this->assertFalse($result->success);
		$this->assertStringContainsString('Failed to send verification email: template missing', $result->message);
	}
}
