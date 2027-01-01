<?php

declare(strict_types=1);

namespace TotalCMS\Action\Auth;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Access\Service\AccessManager;
use TotalCMS\Domain\Auth\Account\Repository\PendingEmailChanges;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Support\SameOriginRedirect;

/**
 * The signed-in member cancels their own pending email change, from their
 * account page (`cms.auth.cancelEmailChange()` is this route's address).
 *
 * POST /admin/email-change/cancel[?redirect=/account]
 *
 * Answers JSON to a client that asks for it, else goes back to `redirect`
 * (query or body) or the page the form was on, same-origin only.
 */
readonly class EmailChangeCancelAction
{
	public function __construct(
		private AccessManager $accessManager,
		private PendingEmailChanges $pending,
		private PhpSession $session,
		private TranslationService $translator,
		private JsonRenderer $renderer,
	) {
	}

	public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$user      = $this->accessManager->publicUserData();
		$canceled = $this->pending->drop(
			is_string($user['collection'] ?? null) ? $user['collection'] : '',
			is_string($user['email'] ?? null) ? $user['email'] : '',
		);

		if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
			return $this->renderer->json($response, ['success' => true, 'canceled' => $canceled]);
		}

		if ($canceled) {
			$this->session->getFlash()->add('success', $this->translator->trans('flash.email_change_canceled'));
		}

		$body      = (array)$request->getParsedBody();
		$query     = $request->getQueryParams();
		$candidate = $query['redirect'] ?? $body['redirect'] ?? $request->getHeaderLine('Referer');

		return $response->withStatus(302)->withHeader(
			'Location',
			SameOriginRedirect::resolve(is_string($candidate) ? $candidate : '', $request->getUri()->getHost(), '/'),
		);
	}
}
