<?php

namespace TotalCMS\Action\Auth;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;
use TotalCMS\Domain\Auth\Login\Service\AuthPages;
use TotalCMS\Domain\Auth\Login\Service\FirstLoginChecker;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Renderer\TwigRenderer;
use TotalCMS\Support\SameOriginRedirect;

readonly class AuthLoginAction
{
	public function __construct(
		private TwigRenderer $twigRenderer,
		private FirstLoginChecker $firstLoginChecker,
		private AuthPages $pages,
		private PhpSession $session,
	) {
	}

	/** @param array<string,string> $args The routing arguments */
	public function __invoke(
		ServerRequestInterface $request,
		ResponseInterface $response,
		array $args,
	): ResponseInterface {
		if (isset($args['collection']) && $this->firstLoginChecker->isNewInstallation()) {
			// If this is a new installation, redirect to the default login page
			$router = RouteContext::fromRequest($request)->getRouteParser();
			$url    = $router->urlFor('login');

			return $response->withStatus(302)->withHeader('Location', $url);
		}

		$collection = $args['collection'] ?? '';
		$page       = $this->pages->login($collection, ['redirect' => $this->returnTo($request, $collection)]);
		if ($page !== '') {
			return $response->withStatus(302)->withHeader('Location', $page);
		}

		return $this->twigRenderer->template($response, 'admin/login.twig', $args);
	}

	/**
	 * Where to go after signing in: the query's `redirect`, or the page that
	 * asked for the login and left its address in the session (an AI client
	 * waiting for approval). A custom login page tends to name itself as the
	 * place to return to, which would win over the session, so it has to
	 * travel in the address.
	 *
	 * For the default collection only the address counts. Its login page is
	 * for a visitor a site page sent here just now, and the session may still
	 * hold a page from an earlier visit: that would keep an admin who opens
	 * the built-in login from ever seeing it.
	 */
	private function returnTo(ServerRequestInterface $request, string $collection): string
	{
		$candidate = $request->getQueryParams()['redirect'] ?? '';
		if ($candidate === '' && !$this->pages->isDefault($collection)) {
			$candidate = $this->session->get(SessionKeys::REQUEST_ORIGIN_URL);
		}

		return SameOriginRedirect::resolve(is_string($candidate) ? $candidate : '', $request->getUri()->getHost(), '');
	}
}
