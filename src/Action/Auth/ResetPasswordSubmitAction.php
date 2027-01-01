<?php

declare(strict_types=1);

namespace TotalCMS\Action\Auth;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;
use TotalCMS\Domain\Auth\Account\Service\PasswordResetService;
use TotalCMS\Domain\Auth\Login\Service\AuthPages;
use TotalCMS\Domain\Property\Exception\PasswordTooShortException;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Support\Config;

/**
 * Process password reset with new password.
 */
readonly class ResetPasswordSubmitAction
{
	public function __construct(
		private PasswordResetService $passwordResetService,
		private Config $config,
		private PhpSession $session,
		private TranslationService $translator,
	) {
	}

	/**
	 * @param array<string,string> $args The routing arguments
	 */
	public function __invoke(
		ServerRequestInterface $request,
		ResponseInterface $response,
		array $args,
	): ResponseInterface {
		$data   = (array)$request->getParsedBody();
		$flash  = $this->session->getFlash();
		$router = RouteContext::fromRequest($request)->getRouteParser();

		$token       = $args['token'] ?? '';
		$newPassword = trim((string)($data['password'] ?? ''));
		$confirm     = trim((string)($data['password_confirm'] ?? ''));

		// Same-origin only: the redirect arrives from the reset form's
		// `?redirect=`, which anyone can craft.
		$carried = AuthPages::carried($data, $request->getUri()->getHost());

		// Build URL to redirect back to reset form on errors
		$resetUrl = AuthPages::withQuery($router->urlFor('reset-password', ['token' => $token]), $carried);

		// Validate inputs
		if ($token === '') {
			$flash->add('error', $this->translator->trans('flash.invalid_token'));

			return $response->withStatus(302)->withHeader('Location', $resetUrl);
		}

		if ($newPassword === '') {
			$flash->add('error', $this->translator->trans('flash.password_required'));

			return $response->withStatus(302)->withHeader('Location', $resetUrl);
		}

		if ($newPassword !== $confirm) {
			$flash->add('error', $this->translator->trans('flash.passwords_no_match'));

			return $response->withStatus(302)->withHeader('Location', $resetUrl);
		}

		// Validate token first to get collection info (before it gets deleted)
		$validation = $this->passwordResetService->validateToken($token);
		if (!$validation->success) {
			// The reset page says why, as for any dead link.
			return $response->withStatus(302)->withHeader('Location', $resetUrl);
		}
		$collection = $validation->data['collection'] ?? $this->config->auth['collection'] ?? 'auth';

		// Reset password (this will delete the token). How short is too short
		// is the collection's own rule, so the save is what says it.
		try {
			$result = $this->passwordResetService->resetPassword($token, $newPassword);
		} catch (PasswordTooShortException $e) {
			$flash->add('error', $this->translator->trans('flash.password_too_short', ['min' => (string)$e->minimum]));

			return $response->withStatus(302)->withHeader('Location', $resetUrl);
		}

		if (!$result->success) {
			$flash->add('error', $result->message);

			return $response->withStatus(302)->withHeader('Location', $resetUrl);
		}

		$this->session->delete(SessionKeys::PASSWORD_RESET);

		if ($carried['redirect'] !== '') {
			return $response->withStatus(302)->withHeader('Location', $carried['redirect']);
		}

		// Build login URL
		$loginUrl = $router->urlFor('login');
		if ($collection !== ($this->config->auth['collection'] ?? 'auth')) {
			$loginUrl = $router->urlFor('login', ['collection' => $collection]);
		}

		// Set success flash message for login page
		$flash->add('success', $this->translator->trans('flash.password_reset_success'));

		return $response->withStatus(302)->withHeader('Location', $loginUrl);
	}
}
