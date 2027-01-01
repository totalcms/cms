<?php

declare(strict_types=1);

namespace TotalCMS\Action\Auth;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Renderer\TwigRenderer;
use TotalCMS\Support\Config;
use TotalCMS\Support\SameOriginRedirect;

/**
 * What the email change link actions answer with: the page that asks for
 * the button press, and the redirect with a flash message once the link has
 * been acted on or turned out to be dead.
 */
readonly class EmailChangeResponder
{
	public function __construct(
		private TwigRenderer $twigRenderer,
		private PhpSession $session,
		private TranslationService $translator,
		private Config $config,
	) {
	}

	/**
	 * The page with one button. Opening a link changes nothing: mail scanners
	 * open every link in a message, and only a person presses the button.
	 *
	 * @param string $mode `confirm` or `cancel`
	 */
	public function page(ResponseInterface $response, string $mode, string $token, string $email, string $collection): ResponseInterface
	{
		return $this->twigRenderer->template($response, 'admin/email-change.twig', [
			'mode'       => $mode,
			'token'      => $token,
			'email'      => $email,
			'collection' => $collection === $this->defaultCollection() ? '' : $collection,
		]);
	}

	/**
	 * Leave with a flash message: to $redirect when it stays on this site,
	 * else to the login page of the collection.
	 *
	 * @param string $type    `success` or `error`
	 * @param string $message a key of the `admin` translation catalog
	 */
	public function leave(ServerRequestInterface $request, ResponseInterface $response, string $type, string $message, string $collection = '', string $redirect = ''): ResponseInterface
	{
		$this->session->getFlash()->add($type, $this->translator->trans($message));

		$router = RouteContext::fromRequest($request)->getRouteParser();
		$login  = $collection === '' || $collection === $this->defaultCollection()
			? $router->urlFor('login')
			: $router->urlFor('login', ['collection' => $collection]);

		return $response->withStatus(302)->withHeader('Location', SameOriginRedirect::resolve($redirect, $request->getUri()->getHost(), $login));
	}

	private function defaultCollection(): string
	{
		return (string)($this->config->auth['collection'] ?? 'auth');
	}
}
