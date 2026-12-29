<?php

declare(strict_types=1);

namespace TotalCMS\Action\Auth;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Account\Repository\PendingEmailChanges;
use TotalCMS\Domain\Auth\Account\Service\EmailChangeHold;
use TotalCMS\Domain\Auth\Account\Service\EmailChangeService;

/**
 * The confirm link of an email change, mailed to the new address.
 *
 * GET  /admin/confirm-email/{token}   shows the new address and one button
 * POST /admin/confirm-email/{token}   makes it the account's address
 *
 * The token in the URL is the authority; nobody needs to be signed in. Two
 * steps where the registration link needs one, because confirming here must
 * prove a person reads the new mailbox: a mail scanner that opens the link
 * on arrival would otherwise confirm an address its owner never agreed to
 * ({@see EmailChangeHold} for why that matters).
 *
 * Afterwards the member lands on the page they asked from (kept on the
 * token), or the login page of their collection.
 */
readonly class EmailChangeConfirmAction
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
			$link = $this->pending->fromConfirmToken($token);

			return $link->success
				? $this->responder->page($response, 'confirm', $token, (string)$link->data['email'], (string)$link->data['collection'])
				: $this->responder->leave($request, $response, 'error', 'flash.email_change_failed');
		}

		$result     = $this->emailChanges->confirm($token);
		$collection = (string)($result->data['collection'] ?? '');
		$redirect   = (string)($result->data['redirect'] ?? '');

		if (!$result->success) {
			$message = ($result->data['reason'] ?? '') === 'taken' ? 'flash.email_change_taken' : 'flash.email_change_failed';

			return $this->responder->leave($request, $response, 'error', $message, $collection, $redirect);
		}

		return $this->responder->leave($request, $response, 'success', 'flash.email_change_confirmed', $collection, $redirect);
	}
}
