<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Account\Service\AuthMailer;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Data\ActorKind;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Mailer\Service\EmailSender;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;

/*
 * The five built-in account emails (password reset, email verification, the
 * two of an email change, password changed) take their words from Total CMS's
 * own text, so a site in German writes to its members in German. Each is
 * sent here through the real mailer and the real template.
 */
beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();

	$this->sent = [];
	$sender     = $this->createStub(EmailSender::class);
	$sender->method('send')->willReturnCallback(function (array $email): OperationResult {
		$this->sent[] = $email;

		return OperationResult::success('sent');
	});
	$this->c->set(EmailSender::class, $sender);

	$config       = $this->c->get(Config::class);
	$config->auth = [
		'forgotPasswordMailerId' => '', 'verificationMailerId' => '', 'emailChangeMailerId' => '', 'emailChangeNoticeMailerId' => '', 'passwordChangeMailerId' => '',
		'resetTokenExpiry'       => 45, 'verificationTokenExpiry' => 1440,
	] + $config->auth;

	$this->translator = $this->c->get(TranslationService::class);

	/** Send all five, in the language Total CMS is speaking, and give them back by what they are. */
	$this->sendAll = function (): array {
		$this->sent = [];
		$mailer     = $this->c->get(AuthMailer::class);
		$mailer->sendPasswordReset('nobody@example.test', 'tok', 'auth');
		$mailer->sendVerification('jane@example.test', 'tok', 'auth', 'Jane <b>');
		$mailer->sendEmailChangeConfirm('new@example.test', 'tok', 'auth', 'Jane', 'old@example.test');
		$mailer->sendEmailChangeNotice('old@example.test', 'tok', 'auth', 'Jane', 'new@example.test');
		$mailer->sendPasswordChanged('jane@example.test', 'auth', 'Jane');

		return array_combine(['reset', 'verify', 'confirm_change', 'change_notice', 'password_changed'], $this->sent);
	};
});

afterEach(function (): void {
	// One translator serves the whole process: leave it as the next test expects it.
	$this->translator->setLocale('en_US');
});

it('says in English what the emails said before their words moved to the catalogs', function (): void {
	$mails = ($this->sendAll)();

	expect(array_column($mails, 'subject'))->toBe(['Password Reset Request', 'Verify Your Email', 'Confirm Your New Email', 'Your Email Address Is Being Changed', 'Your Password Was Changed'])
		->and($mails['reset']['preheader'])->toBe('Use the link inside to set a new password.')
		// Nobody has that address, so the mail greets nobody by name. 45 minutes is not a whole hour.
		->and($mails['reset']['bodyHtml'])->toContain('<h1>Reset your password</h1>', '<p>Hello,</p>', 'This link works for 45 minutes.', 'Your password stays as it is.')
		->and($mails['verify']['bodyHtml'])->toContain('<p>Hello Jane &lt;b&gt;,</p>', 'This link works for 24 hours.', 'The account stays inactive.')
		->and($mails['confirm_change']['bodyHtml'])->toContain('to <strong>new@example.test</strong>. Use the button below', 'Confirm new email')
		->and($mails['change_notice']['bodyHtml'])->toContain('to <strong>new@example.test</strong> was requested', 'this address (old@example.test) stays', '<strong>Was it not you?</strong> Cancel the change')
		->and($mails['password_changed']['bodyHtml'])->toContain('If this was you, there is nothing to do here.', '<strong>Was it not you?</strong> Set a new password now');
});

it('says one hour as one hour', function (): void {
	$config       = $this->c->get(Config::class);
	$config->auth = ['resetTokenExpiry' => 60] + $config->auth;

	expect(($this->sendAll)()['reset']['bodyHtml'])->toContain('This link works for 1 hour.');
});

it('writes every email in the language the site speaks', function (string $locale): void {
	$english = ($this->sendAll)();
	$this->translator->setLocale($locale);
	$theirs  = ($this->sendAll)();
	$catalog = require dirname(__DIR__, 2) . "/resources/translations/admin.{$locale}.php";

	foreach ($theirs as $mail => $sent) {
		foreach (['subject', 'preheader', 'bodyHtml'] as $part) {
			// A text the catalog lacks comes back as its own name, and a place nothing filled as {name}.
			expect($sent[$part])->not->toContain('auth_mail.')
				->not->toMatch('/\{[a-z]+\}/')
				->not->toBe($english[$mail][$part], "{$mail} {$part}");
		}
		expect($sent['subject'])->toBe($catalog["auth_mail.{$mail}.subject"])
			->and($sent['bodyHtml'])->toContain('<h1>' . $catalog["auth_mail.{$mail}.title"] . '</h1>', $catalog["auth_mail.{$mail}.button"]);
	}

	expect($theirs['verify']['bodyHtml'])->toContain('Jane &lt;b&gt;')
		->and($theirs['change_notice']['bodyHtml'])->toContain('<strong>new@example.test</strong>', 'old@example.test');
})->with(['de_DE', 'es_ES', 'it_IT', 'nl_NL', 'pl_PL']);

// Whose language: the account's own, then the page its owner is on, and
// the site's when it is somebody else who caused the mail.
describe('the language of the account', function (): void {
	beforeEach(function (): void {
		$this->c->get(ActorContext::class)->set(Actor::system());
		foreach (['anna' => 'de_DE', 'bob' => ''] as $id => $locale) {
			$this->c->get(ObjectSaver::class)->saveObject('auth', [
				'id' => $id, 'name' => ucfirst($id), 'email' => "{$id}@example.test", 'password' => quickPasswordHash(), 'active' => true, 'locale' => $locale,
			]);
		}
		$this->c->get(ActorContext::class)->set(Actor::anonymous());
		$this->sent   = [];
		$this->mailer = $this->c->get(AuthMailer::class);
	});

	it('writes to an account in its own Preferred Language, whatever the request speaks', function (): void {
		$this->translator->setLocale('es_ES');

		$this->mailer->sendPasswordReset('anna@example.test', 'tok', 'auth');
		$this->mailer->sendPasswordChanged('anna@example.test', 'auth', 'Anna');
		// The confirm link goes to the new address, which no account has yet: the language is still Anna's.
		$this->mailer->sendEmailChangeConfirm('anna-new@example.test', 'tok', 'auth', 'Anna', 'anna@example.test');

		expect(array_column($this->sent, 'subject'))->toBe(['Anfrage zum Zurücksetzen des Passworts', 'Ihr Passwort wurde geändert', 'Bestätigen Sie Ihre neue E-Mail-Adresse'])
			->and($this->sent[0]['bodyHtml'])->toContain('Hallo Anna,')
			// And the language of the request is back once the mail has gone.
			->and($this->translator->getLocale())->toBe('es_ES');
	});

	it('writes to an account with no language of its own in the language of the page it asked from', function (): void {
		$this->translator->setLocale('es_ES');

		$this->mailer->sendPasswordReset('bob@example.test', 'tok', 'auth');

		expect($this->sent[0]['subject'])->toBe((require dirname(__DIR__, 2) . '/resources/translations/admin.es_ES.php')['auth_mail.reset.subject']);
	});

	it('writes in the site\'s language when somebody else is signed in, such as an admin who reads German', function (): void {
		$this->c->get(ActorContext::class)->set(new Actor(kind: ActorKind::Admin, userId: 'anna', authCollection: 'auth'));
		$this->translator->setLocale('de_DE');

		$this->mailer->sendPasswordChanged('bob@example.test', 'auth', 'Bob');

		expect($this->sent[0]['subject'])->toBe('Your Password Was Changed')
			->and($this->translator->getLocale())->toBe('de_DE');
	});

	it('keeps the language of the request for a member who changes their own password', function (): void {
		$this->c->get(ActorContext::class)->set(new Actor(kind: ActorKind::Member, userId: 'bob', authCollection: 'auth'));
		$this->translator->setLocale('de_DE');

		$this->mailer->sendPasswordChanged('bob@example.test', 'auth', 'Bob');

		expect($this->sent[0]['subject'])->toBe('Ihr Passwort wurde geändert');
	});

	it('gives a custom mailer the same language, for the t() in it', function (): void {
		$this->c->get(ActorContext::class)->set(Actor::system());
		$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('mailer');
		$this->c->get(ObjectSaver::class)->saveObject('mailer', ['id' => 'our-reset', 'name' => 'Our reset', 'to' => '{{ data.email }}', 'subject' => "{{ t('auth_mail.reset.title') }}", 'bodyHtml' => '<p>{{ data.resetUrl }}</p>', 'layout' => '']);
		$this->c->get(ActorContext::class)->set(Actor::anonymous());
		$config       = $this->c->get(Config::class);
		$config->auth = ['forgotPasswordMailerId' => 'our-reset'] + $config->auth;

		$this->mailer->sendPasswordReset('anna@example.test', 'tok', 'auth');

		expect($this->sent[0]['subject'])->toBe('Passwort zurücksetzen');
	});
});

it('keeps every place of a text in each language', function (string $locale): void {
	$catalog = static fn (string $of): array => array_filter(require dirname(__DIR__, 2) . "/resources/translations/admin.{$of}.php", static fn (string $key): bool => str_starts_with($key, 'auth_mail.'), ARRAY_FILTER_USE_KEY);
	$places  = static function (string $text): array {
		preg_match_all('/\{[a-z]+\}/', $text, $found);
		sort($found[0]);

		return $found[0];
	};
	$english = $catalog('en_US');

	expect(count($english))->toBe(38)
		->and(array_map($places, $catalog($locale)))->toBe(array_map($places, $english));
})->with(['en_GB', 'de_DE', 'es_ES', 'it_IT', 'nl_NL', 'pl_PL']);
