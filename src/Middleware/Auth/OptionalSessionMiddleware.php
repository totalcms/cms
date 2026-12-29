<?php

declare(strict_types=1);

namespace TotalCMS\Middleware\Auth;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TotalCMS\Domain\Auth\Access\Service\AccessManager;
use TotalCMS\Domain\Auth\Login\Service\PersistentLoginService;
use TotalCMS\Domain\Auth\Login\Service\SessionActivityTracker;
use TotalCMS\Domain\Security\CSRF\CSRFRequestValidator;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Support\Config;

/**
 * For a route a visitor and a signed-in member may both call, such as
 * posting a comment.
 *
 * A visitor passes as nobody: no credential is asked for, and nobody is ever
 * sent to the login page. A visitor's write is refused only when the browser
 * says a page of another site sent it. A request that arrives with a signed-in session
 * (or a persistent-login cookie that restores one) is acting as that member,
 * so it must show it came from this site, as on every other session route;
 * it then carries `authMethod = session`.
 *
 * API keys and bearer tokens are not looked at: the routes behind this are
 * for people.
 */
readonly class OptionalSessionMiddleware implements MiddlewareInterface
{
	public const string OTHER_SITE_MESSAGE = 'This request must come from a page of this site.';

	public function __construct(
		private Config $config,
		private AccessManager $accessManager,
		private PersistentLoginService $persistentLogin,
		private CSRFRequestValidator $csrf,
		private SessionActivityTracker $activity,
		private JsonRenderer $json,
		private ResponseFactoryInterface $responses,
	) {
	}

	#[\Override]
	public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		if (!$this->config->authEnabled() || !$this->signedIn()) {
			// A visitor has no session to protect, but a hidden form on
			// another site would write as each of its visitors, each from
			// their own address and so past the limit per address.
			return $this->csrf->fromAnotherSite($request) ? $this->refused(self::OTHER_SITE_MESSAGE) : $handler->handle($request);
		}

		// A browser sends the session cookie with a request another site
		// made, so the session alone does not show the member meant it.
		if (!$this->csrf->passes($request)) {
			return $this->refused(DualAuthMiddleware::CSRF_MESSAGE);
		}

		return $handler->handle($request->withAttribute('authMethod', 'session'));
	}

	private function refused(string $message): ResponseInterface
	{
		return $this->json->json(
			$this->responses->createResponse()->withStatus(403),
			['error' => ['message' => $message]]
		);
	}

	private function signedIn(): bool
	{
		if ($this->accessManager->sessionHasUser()) {
			// Ends a session left idle past its lifetime, as the other
			// session routes do.
			$this->activity->touch();

			return $this->accessManager->sessionHasUser();
		}

		// True only when a persistent-login cookie put its member in the session.
		return $this->persistentLogin->restoreFromPersistentToken();
	}
}
