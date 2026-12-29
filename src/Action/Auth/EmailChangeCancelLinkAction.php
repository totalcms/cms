<?php

declare(strict_types=1);

namespace TotalCMS\Action\Auth;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Account\Repository\PendingEmailChanges;
use TotalCMS\Domain\Auth\Account\Service\EmailChangeService;

/**
 * The cancel link of an email change, in the notice mailed to the account's
 * current address: how the owner stops a change they did not ask for.
 *
 * GET  /admin/cancel-email-change/{token}   shows the pending address and one button
 * POST /admin/cancel-email-change/{token}   drops the pending change
 *
 * Two steps for the same reason as {@see EmailChangeConfirmAction}: a mail
 * scanner opening the link must not cancel a change the member wants.
 */
readonly class EmailChangeCancelLinkAction
{
	public function __construct(
		private EmailChangeService $emailChanges,
		private PendingEmailChanges $pending,
		private EmailChangeResponder $responder,
	) {
	}

	/**
	 * @param array<string,string> $args
	 */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		$token = $args['token'] ?? '';

		if ($request->getMethod() !== 'POST') {
			$link = $this->pending->fromCancelToken($token);

			return $link->success
				? $this->responder->page($response, 'cancel', $token, (string)$link->data['email'], (string)$link->data['collection'])
				: $this->responder->leave($request, $response, 'error', 'flash.email_change_cancel_failed');
		}

		$result = $this->emailChanges->cancelByToken($token);

		return $result->success
			? $this->responder->leave($request, $response, 'success', 'flash.email_change_canceled', (string)($result->data['collection'] ?? ''))
			: $this->responder->leave($request, $response, 'error', 'flash.email_change_cancel_failed');
	}
}
