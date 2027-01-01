<?php

declare(strict_types=1);

namespace TotalCMS\Action\Commerce;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;
use TotalCMS\Domain\Commerce\Checkout\Service\AccountLink;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Translation\TranslationService;

/**
 * GET /commerce/account/{token}: the link in the email a guest buyer gets
 * about the account their order made.
 *
 * A live link sends the buyer to the site's reset password page, with a
 * reset token made now, to choose their password. A link that has run out,
 * or whose account already has a password of its owner's choosing, sends
 * them to "Forgot password" for the store's accounts, which mails a new one.
 *
 * It signs nobody in and changes nothing but that token. Not behind the
 * Commerce gate: the account is the buyer's whatever becomes of the store.
 */
final readonly class AccountLinkAction
{
	public function __construct(
		private AccountLink $links,
		private CommerceSettings $settings,
		private PhpSession $session,
		private TranslationService $translator,
	) {
	}

	/**
	 * @param array<string,string> $args
	 */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		$router = RouteContext::fromRequest($request)->getRouteParser();
		$reset  = $this->links->open($args['token'] ?? '');
		if ($reset !== null) {
			return $response->withStatus(302)->withHeader('Location', $router->urlFor('reset-password', ['token' => $reset]));
		}

		$this->session->getFlash()->add('error', $this->translator->trans('flash.account_link_ended'));
		$collection = $this->settings->customerCollection();

		return $response->withStatus(302)->withHeader('Location', $router->urlFor('forgot-password', $collection !== '' ? ['collection' => $collection] : []));
	}
}
