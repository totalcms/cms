<?php

declare(strict_types=1);

use Slim\App;
use Slim\Routing\RouteCollectorProxy;
use TotalCMS\Action\Auth;
use TotalCMS\Action\Mailer\BulkUnsubscribeAction;
use TotalCMS\Middleware\Response\NoCacheMiddleware;
use TotalCMS\Middleware\Security\SecurityHeadersMiddleware;
use TotalCMS\Middleware\Security\UnsubscribeRateLimitMiddleware;

return function (App $app): void {
	// Auth routes intentionally skip CSRFProtectionMiddleware. The threat model
	// for each is either pre-auth (no session cookie to ride yet) or
	// token-based (reset-password's URL token IS the auth), so CSRF adds
	// friction without meaningful protection. State-changing operations
	// against an authed admin session live under admin/admin.php and DO get
	// CSRF.
	$app->group('/admin', function (RouteCollectorProxy $group): void {
		$group->any('/logout', Auth\AuthLogoutAction::class)->setName('logout');
		$group->any('/denied', Auth\AuthDeniedAction::class)->setName('denied');
		$group->get('/login[/{collection}]', Auth\AuthLoginAction::class)->setName('login');
		$group->post('/login[/{collection}]', Auth\AuthLoginSubmitAction::class);
		$group->post('/register[/{collection}]', Auth\AuthRegisterSubmitAction::class)->setName('register');
		$group->get('/forgot-password[/{collection}]', Auth\ForgotPasswordAction::class)->setName('forgot-password');
		$group->post('/forgot-password[/{collection}]', Auth\ForgotPasswordSubmitAction::class);
		$group->get('/reset-password/{token}', Auth\ResetPasswordAction::class)->setName('reset-password');
		$group->post('/reset-password/{token}', Auth\ResetPasswordSubmitAction::class);
		$group->get('/verify-email/{token}', Auth\AuthVerifyEmailAction::class)->setName('verify-email');
		$group->get('/resend-verification[/{collection}]', Auth\ResendVerificationAction::class)->setName('resend-verification');
		$group->post('/resend-verification[/{collection}]', Auth\ResendVerificationSubmitAction::class);

		// A member's change of their own email on a collection that verifies
		// email. The two links open a page whose button POSTs back: a mail
		// scanner opening a link must neither confirm nor cancel.
		$group->get('/confirm-email/{token}', Auth\EmailChangeConfirmAction::class)->setName('confirm-email-change');
		$group->post('/confirm-email/{token}', Auth\EmailChangeConfirmAction::class);
		$group->get('/cancel-email-change/{token}', Auth\EmailChangeCancelLinkAction::class)->setName('cancel-email-change');
		$group->post('/cancel-email-change/{token}', Auth\EmailChangeCancelLinkAction::class);
		// The signed-in member's own cancel. No CSRF token, like the rest of
		// this group: it acts only on the caller's own pending change, and a
		// forged one loses nothing the member cannot ask for again.
		$group->post('/email-change/cancel', Auth\EmailChangeCancelAction::class)->setName('email-change-cancel');

		// Bulk Send's unsubscribe link: the signed token is the authorization.
		$group->get('/unsubscribe/{token}', BulkUnsubscribeAction::class)->setName('unsubscribe')->add(UnsubscribeRateLimitMiddleware::class);
		$group->post('/unsubscribe/{token}', BulkUnsubscribeAction::class)->add(UnsubscribeRateLimitMiddleware::class);
	})->add(NoCacheMiddleware::class)
		->add(SecurityHeadersMiddleware::class);
};
