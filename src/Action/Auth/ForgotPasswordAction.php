<?php

declare(strict_types=1);

namespace TotalCMS\Action\Auth;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Login\Service\AuthPages;
use TotalCMS\Renderer\TwigRenderer;
use TotalCMS\Support\Config;

/**
 * Display the forgot password form.
 */
readonly class ForgotPasswordAction
{
	public function __construct(
		private TwigRenderer $twigRenderer,
		private Config $config,
		private AuthPages $pages,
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
		// Get collection from URL or use default
		$collection = $args['collection'] ?? $this->config->auth['collection'] ?? 'auth';

		$query = $request->getQueryParams();
		// Where the visitor started, carried on to the reset email. Same
		// origin only; the reset form checks it again.
		$redirect = AuthPages::carried($query, $request->getUri()->getHost())['redirect'];

		$page = $this->pages->forgotPassword($collection, [
			'redirect' => $redirect,
			'email'    => is_string($query['email'] ?? null) ? $query['email'] : '',
		]);
		if ($page !== '') {
			return $response->withStatus(302)->withHeader('Location', $page);
		}

		return $this->twigRenderer->template($response, 'admin/forgot-password.twig', [
			'collection' => $collection,
			'redirect'   => $redirect,
		]);
	}
}
