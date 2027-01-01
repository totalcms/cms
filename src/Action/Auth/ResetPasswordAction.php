<?php

declare(strict_types=1);

namespace TotalCMS\Action\Auth;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;
use TotalCMS\Domain\Auth\Account\Service\PasswordResetService;
use TotalCMS\Domain\Auth\Login\Service\AuthPages;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Renderer\TwigRenderer;

/**
 * Display the reset password form (validates token first).
 */
readonly class ResetPasswordAction
{
	public function __construct(
		private PasswordResetService $passwordResetService,
		private TwigRenderer $twigRenderer,
		private PhpSession $session,
		private AuthPages $pages,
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
		$token   = $args['token'] ?? '';
		$carried = AuthPages::carried($request->getQueryParams(), $request->getUri()->getHost());

		$validation = $token === '' ? null : $this->passwordResetService->validateToken($token);

		if ($validation === null || !$validation->success) {
			return $this->askAgain($request, $response, $carried);
		}

		// Token is valid, show reset form
		$collection = (string)($validation->data['collection'] ?? '');
		$redirect   = $carried['redirect'];

		// A custom page gets the link through the session, never its address:
		// the token must not reach that page's analytics or its Referer.
		$page = $this->pages->resetPassword($collection, ['redirect' => $redirect]);
		if ($page !== '') {
			$this->session->set(SessionKeys::PASSWORD_RESET, ['token' => $token, 'collection' => $collection, 'redirect' => $redirect]);

			return $response->withStatus(302)->withHeader('Location', $page);
		}

		return $this->twigRenderer->template($response, 'admin/reset-password.twig', [
			'token'      => $token,
			'email'      => $validation->data['email'] ?? '',
			'collection' => $collection,
			'redirect'   => $redirect,
		]);
	}

	/**
	 * The link is spent or expired: back to the forgot password form of the
	 * collection it was made for, which the dead token can no longer tell.
	 * It says so in the visitor's words and language, and what to do next;
	 * the token service's own message is written for a log.
	 *
	 * @param array{collection: string, redirect: string} $carried
	 */
	private function askAgain(ServerRequestInterface $request, ResponseInterface $response, array $carried): ResponseInterface
	{
		$this->session->delete(SessionKeys::PASSWORD_RESET);
		$this->session->getFlash()->add('error', $this->translator->trans('flash.account_link_ended'));

		$url = RouteContext::fromRequest($request)->getRouteParser()->urlFor(
			'forgot-password',
			$carried['collection'] !== '' ? ['collection' => $carried['collection']] : [],
		);

		return $response->withStatus(302)->withHeader('Location', AuthPages::withQuery($url, ['redirect' => $carried['redirect']]));
	}
}
