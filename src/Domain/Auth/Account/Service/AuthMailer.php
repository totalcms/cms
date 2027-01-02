<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Account\Service;

use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Auth\Login\Service\AuthPages;
use TotalCMS\Domain\Auth\Login\Service\UserValidationService;
use TotalCMS\Domain\Mailer\Service\EmailSender;
use TotalCMS\Domain\Mailer\Service\EmailService;
use TotalCMS\Domain\Mailer\Service\InkyRenderer;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;

/**
 * The transactional emails the auth flows send: the password reset link, the
 * email verification link, and the two mails of an email change (the confirm
 * link to the new address, the notice to the current one) and the notice that
 * a password was changed. Each goes through the operator's custom mailer when
 * one is configured (`auth.forgotPasswordMailerId`,
 * `auth.verificationMailerId`, `auth.emailChangeMailerId`,
 * `auth.emailChangeNoticeMailerId`, `auth.passwordChangeMailerId`), else the
 * built-in template. Registration, resend-verification, forgot-password and
 * the email change all send through here, so the link, the expiry and the
 * mailer-or-template choice are made once.
 *
 * A mail is written in the language of the account it is for (see
 * inLanguageOf()). The built-in templates take all their words from Total
 * CMS's own text; in a custom mailer that is what `t()` gives, and the
 * rest is its owner's.
 */
readonly class AuthMailer
{
	/**
	 * Where each built-in template's subject and preheader (the line an
	 * inbox shows after the subject) are in Total CMS's own text:
	 * `auth_mail.<this>.subject` and `.preheader`. The template's own words
	 * are there too, so the whole mail is in one language.
	 */
	private const array WORDS = [
		'email/password-reset.twig'       => 'reset',
		'email/verify-email.twig'         => 'verify',
		'email/confirm-email-change.twig' => 'confirm_change',
		'email/email-change-notice.twig'  => 'change_notice',
		'email/password-changed.twig'     => 'password_changed',
	];

	public function __construct(
		private EmailService $emailService,
		private EmailSender $emailSender,
		private TwigEngine $twigEngine,
		private UserValidationService $userValidator,
		private Config $config,
		private InkyRenderer $inky,
		private TranslationService $translator,
		private ActorContext $actors,
	) {
	}

	/**
	 * @param string $redirect where the visitor started, already same-origin;
	 *                         ResetPasswordAction reads it from the link
	 */
	public function sendPasswordReset(string $email, string $token, string $collection, string $redirect = ''): OperationResult
	{
		$user     = $this->userValidator->findUserByEmail($email, $collection);
		$userName = $user?->toArray()['name'] ?? '';

		// The link names its collection: once the token has expired, nothing
		// else can tell which forgot password form to send the visitor to.
		$resetUrl = AuthPages::withQuery($this->adminUrl('/admin/reset-password/' . $token), [
			'collection' => $collection === ($this->config->auth['collection'] ?? 'auth') ? '' : $collection,
			'redirect'   => $redirect,
		]);

		$expiryMinutes = (int)($this->config->auth['resetTokenExpiry'] ?? 30);
		$mailerId      = (string)($this->config->auth['forgotPasswordMailerId'] ?? '');

		if ($mailerId !== '') {
			return $this->inLanguageOf($user, $collection, fn (): OperationResult => $this->emailService->sendEmail($mailerId, [
				'email'         => $email,
				'name'          => $userName,
				'user'          => $user?->toArray() ?? [],
				'resetUrl'      => $resetUrl,
				'expiryMinutes' => $expiryMinutes,
				'collection'    => $collection,
				'redirect'      => $redirect,
			]));
		}

		return $this->inLanguageOf($user, $collection, fn (): OperationResult => $this->sendTemplate('email/password-reset.twig', $email, $userName, [
			'resetUrl'      => $resetUrl,
			'expiryMinutes' => $expiryMinutes,
		], 'Failed to send password reset email'));
	}

	public function sendVerification(string $email, string $token, string $collection, string $name = ''): OperationResult
	{
		$vars = [
			'verifyUrl'     => $this->adminUrl('/admin/verify-email/' . $token),
			'expiryMinutes' => (int)($this->config->auth['verificationTokenExpiry'] ?? 1440),
		];

		return $this->sendMailerOrTemplate('verificationMailerId', 'email/verify-email.twig', $email, $name, $collection, $vars, 'Failed to send verification email');
	}

	/**
	 * The confirm link of an email change, sent to the NEW address: pressing
	 * the button on the page it opens proves that mailbox.
	 */
	public function sendEmailChangeConfirm(string $newEmail, string $token, string $collection, string $name, string $currentEmail): OperationResult
	{
		$vars = [
			'confirmUrl'    => $this->adminUrl('/admin/confirm-email/' . $token),
			'expiryMinutes' => (int)($this->config->auth['verificationTokenExpiry'] ?? 1440),
			'newEmail'      => $newEmail,
			'currentEmail'  => $currentEmail,
		];

		// The account still has its current address: that is whose language this is.
		return $this->inLanguageOf(
			$this->userValidator->findUserByEmail($currentEmail, $collection),
			$collection,
			fn (): OperationResult => $this->mailerOrTemplate('emailChangeMailerId', 'email/confirm-email-change.twig', $newEmail, $name, $collection, $vars, 'Failed to send email change confirmation'),
		);
	}

	/**
	 * The notice of an email change, sent to the CURRENT address, with a
	 * link that cancels it. Never the confirm link: this mailbox must not be
	 * able to confirm.
	 */
	public function sendEmailChangeNotice(string $currentEmail, string $cancelToken, string $collection, string $name, string $newEmail): OperationResult
	{
		$vars = [
			'cancelUrl'     => $this->adminUrl('/admin/cancel-email-change/' . $cancelToken),
			'expiryMinutes' => (int)($this->config->auth['verificationTokenExpiry'] ?? 1440),
			'newEmail'      => $newEmail,
			'currentEmail'  => $currentEmail,
		];

		return $this->sendMailerOrTemplate('emailChangeNoticeMailerId', 'email/email-change-notice.twig', $currentEmail, $name, $collection, $vars, 'Failed to send email change notice');
	}

	/**
	 * The notice that an account's password was changed, with the way to
	 * the forgot password form for an owner who did not change it. It
	 * carries no token: a link that sets a password must be asked for.
	 */
	public function sendPasswordChanged(string $email, string $collection, string $name): OperationResult
	{
		$own  = $collection === ($this->config->auth['collection'] ?? 'auth');
		$vars = ['forgotPasswordUrl' => $this->adminUrl('/admin/forgot-password' . ($own ? '' : '/' . rawurlencode($collection)))];

		return $this->sendMailerOrTemplate('passwordChangeMailerId', 'email/password-changed.twig', $email, $name, $collection, $vars, 'Failed to send password change notice');
	}

	/**
	 * Run $send with Total CMS speaking the language of the account a mail
	 * is for, and put the language back afterwards.
	 *
	 * That is the account's own Preferred Language when it has one. Without
	 * one it is the language of the request: the page its owner is on, when
	 * they asked for the mail themselves. When somebody else is signed in (an
	 * admin changing a member's password, with the admin in their own
	 * language), it is the site's.
	 *
	 * @param \Closure(): OperationResult $send
	 */
	private function inLanguageOf(?ObjectData $account, string $collection, \Closure $send): OperationResult
	{
		$own = $account?->toArray()['locale'] ?? '';
		if (is_string($own) && $own !== '') {
			return $this->translator->inLocale($own, $send);
		}

		$actor = $this->actors->current();
		if ($account instanceof ObjectData && $actor->userId !== '' && ($actor->userId !== $account->id || $actor->authCollection !== $collection)) {
			return $this->translator->inLocale($this->config->locale !== '' ? $this->config->locale : 'en_US', $send);
		}

		return $send();
	}

	/**
	 * mailerOrTemplate(), in the language of the account at $email.
	 *
	 * @param array<string,mixed> $vars
	 */
	private function sendMailerOrTemplate(string $setting, string $template, string $email, string $name, string $collection, array $vars, string $failurePrefix): OperationResult
	{
		return $this->inLanguageOf(
			$this->userValidator->findUserByEmail($email, $collection),
			$collection,
			fn (): OperationResult => $this->mailerOrTemplate($setting, $template, $email, $name, $collection, $vars, $failurePrefix),
		);
	}

	/**
	 * Send through the custom mailer `auth.$setting` names, or the built-in
	 * template when it names none. The mailer gets the template's variables
	 * plus `email` (the recipient), `name` and `collection`.
	 *
	 * @param array<string,mixed> $vars
	 */
	private function mailerOrTemplate(string $setting, string $template, string $email, string $name, string $collection, array $vars, string $failurePrefix): OperationResult
	{
		$mailerId = (string)($this->config->auth[$setting] ?? '');

		if ($mailerId !== '') {
			return $this->emailService->sendEmail($mailerId, ['email' => $email, 'name' => $name, 'collection' => $collection] + $vars);
		}

		return $this->sendTemplate($template, $email, $name, $vars, $failurePrefix);
	}

	/**
	 * Render a built-in email template and send it. A render or transport
	 * failure is a failed result, never an exception: the auth flows answer
	 * the same way whether or not the mail went out, to give nothing away.
	 *
	 * @param array<string,mixed> $vars
	 */
	private function sendTemplate(string $template, string $email, string $name, array $vars, string $failurePrefix): OperationResult
	{
		try {
			// `inky`: the template writes Inky's button where Inky 2 builds the mail.
			$htmlBody = $this->twigEngine->render($template, ['name' => $name, 'inky' => $this->inky->runs()] + $vars);

			return $this->emailSender->send([
				'to'        => $email,
				'toName'    => $name,
				'subject'   => $this->translator->trans('auth_mail.' . self::WORDS[$template] . '.subject'),
				'preheader' => $this->translator->trans('auth_mail.' . self::WORDS[$template] . '.preheader'),
				'bodyHtml'  => $htmlBody,
			]);
		} catch (\Exception $e) {
			return OperationResult::failure($failurePrefix . ': ' . $e->getMessage());
		}
	}

	/** Absolute, including the configured site URL and the API prefix the admin lives under. */
	private function adminUrl(string $path): string
	{
		return $this->config->url . $this->config->api . $path;
	}
}
