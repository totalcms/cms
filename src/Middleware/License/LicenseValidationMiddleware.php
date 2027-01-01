<?php

namespace TotalCMS\Middleware\License;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Slim\Interfaces\RouteInterface;
use Slim\Routing\RouteContext;
use TotalCMS\Domain\License\Exception\LicenseException;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Domain\Setup\Service\SetupStateManager;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Renderer\RedirectRenderer;
use TotalCMS\Support\Config;

/**
 * License validation middleware that enforces license checks via JWT token validation.
 */
readonly class LicenseValidationMiddleware implements MiddlewareInterface
{
	/** The License screen's trial registration: never held back by the license it is there to fix. */
	private const array TRIAL_ROUTES = ['api-license-trial-register', 'api-license-trial-verify'];

	private LoggerInterface $logger;

	public function __construct(
		private LicenseValidator $licenseValidator,
		private Config $config,
		private ResponseFactoryInterface $responseFactory,
		private RedirectRenderer $redirectRenderer,
		private PhpSession $session,
		private SetupStateManager $setupState,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::License);
	}

	/**
	 * Process the middleware.
	 */
	#[\Override]
	public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		// The setup wizard must never be gated by license validation. Until
		// setup is complete there is no operator-confirmed license context yet
		// (the wizard's license step submits the key to the license API
		// directly), and a stale or expired trial result cached from a previous
		// install must not block a fresh setup.
		if (!$this->setupState->isSetupComplete()) {
			return $handler->handle($request);
		}

		// AuthLoginSubmitAction sets this flag so the post-login request validates
		// the license once (regardless of method) instead of blocking the login itself.
		$checkDue = (bool)$this->session->get(SessionKeys::LICENSE_CHECK_DUE, false);

		// Skip license validation (unless a deferred post-login check is due)
		if (!$checkDue
			&& (PHP_SAPI === 'cli-server'
				|| $this->config->env === 'test'
				|| $this->isAuthenticationEndpoint($request)
				|| $this->isReadOnlyRequest($request))
		) {
			return $handler->handle($request);
		}

		// Skip license manager page - always allow access so users can fix their license.
		// Its trial registration posts to two API routes, which are let through
		// for the same reason: a site with no license must be able to get one.
		if ($this->isLicenseManagerRoute($request) || $this->isLicenseTrialRoute($request)) {
			return $handler->handle($request);
		}

		// Check if this is an admin route (for redirect behavior)
		$isAdmin = $this->isAdminRoute($request);

		// License validation only — the downstream handler runs OUTSIDE this try
		// so we never swallow (and worse: re-dispatch) exceptions from the action
		// itself. Re-dispatching breaks any action with non-replayable state —
		// e.g. file uploads throw "Uploaded file already moved" because moveTo
		// can only be called once per UploadedFile instance.
		try {
			// Get license data (uses cache if valid, otherwise validates)
			$licenseData = $this->licenseValidator->validateLicense();

			// We've now validated post-login; clear the deferred flag so
			// subsequent requests follow the normal skip rules.
			if ($checkDue) {
				$this->session->delete(SessionKeys::LICENSE_CHECK_DUE);
			}

			// Check if license is valid
			if (!$licenseData->valid) {
				$message = 'Invalid license: ' . $licenseData->message;

				if ($licenseData->trial) {
					$message = 'Trial has expired. Please purchase a license to continue using Total CMS.';
				}

				$this->logger->error($message);

				// Common Docker / reverse-proxy gotcha: the licensing domain is
				// auto-detected from the request Host header, so when Host isn't
				// forwarded it resolves to a loopback/bridge IP (e.g. 127.0.0.1)
				// that has its own — usually trial-expired — license record. Point
				// the operator at the real fix instead of leaving them to guess.
				if (Config::isNonRoutableHost($this->config->domain)) {
					$this->logger->warning(sprintf(
						"Licensing domain resolved to '%s' from the request Host header. Behind "
						. 'Docker or a reverse proxy this is almost certainly not your licensed '
						. 'domain — set `domain` explicitly in config/tcms.php to fix this.',
						$this->config->domain
					));
				}

				// Admin routes: redirect to license manager
				if ($isAdmin) {
					return $this->createLicenseRedirect();
				}

				// Non-admin routes (API): return JSON error
				return $this->createUnauthorizedResponse($message);
			}

			// The answer's token was checked by the validator, fresh or stored.
		} catch (LicenseException $e) {
			$this->logger->error('License exception occurred', [
				'domain' => $this->config->domain,
				'error'  => $e->getMessage(),
				'trace'  => $e->getTraceAsString(),
			]);

			// Admin routes: redirect to license manager
			if ($isAdmin) {
				return $this->createLicenseRedirect();
			}

			return $this->createUnauthorizedResponse('License validation failed: ' . $e->getMessage());
		} catch (\Exception $e) {
			// Fail-open on unexpected validator errors (network blip, cache I/O,
			// etc.) — log and continue rather than blocking every request.
			$this->logger->error('Unexpected license middleware error', [
				'domain' => $this->config->domain,
				'error'  => $e->getMessage(),
				'trace'  => $e->getTraceAsString(),
			]);
		}

		// License is valid (or fail-open path) — let the action run.
		return $handler->handle($request);
	}

	/** Check if this is an authentication endpoint that should always be accessible. */
	private function isAuthenticationEndpoint(ServerRequestInterface $request): bool
	{
		// Try to get route information from route context
		$routeContext = RouteContext::fromRequest($request);
		$route        = $routeContext->getRoute();
		$authRoutes   = ['login', 'logout'];

		if ($route instanceof RouteInterface) {
			$routeName = $route->getName();

			// Allow authentication routes by name
			if (in_array($routeName, $authRoutes, true)) {
				return true;
			}
		}

		// Fallback to URI-based checking if route info not available
		$uri = $request->getUri()->getPath();

		return array_any($authRoutes, fn (string $endpoint): bool => $uri === $endpoint || str_ends_with($uri, $endpoint));
	}

	/** Check if request is read-only (GET, HEAD, OPTIONS). */
	private function isReadOnlyRequest(ServerRequestInterface $request): bool
	{
		$method = strtoupper($request->getMethod());

		return in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
	}

	/** Create unauthorized JSON response. */
	private function createUnauthorizedResponse(string $message): ResponseInterface
	{
		$response      = $this->responseFactory->createResponse(401, 'Unauthorized');
		$errorResponse = ['error' => ['message' => $message]];

		$jsonResponse = json_encode($errorResponse, JSON_THROW_ON_ERROR);
		$response->getBody()->write($jsonResponse);

		return $response->withHeader('Content-Type', 'application/json');
	}

	/** Check if this is an admin route by checking if route name starts with 'admin-'. */
	private function isAdminRoute(ServerRequestInterface $request): bool
	{
		$routeContext = RouteContext::fromRequest($request);
		$route        = $routeContext->getRoute();

		if (!$route instanceof RouteInterface) {
			return false;
		}

		$routeName = $route->getName();

		return $routeName !== null && str_starts_with($routeName, 'admin-');
	}

	/** Check if this is the license manager route. */
	private function isLicenseManagerRoute(ServerRequestInterface $request): bool
	{
		$routeContext = RouteContext::fromRequest($request);
		$route        = $routeContext->getRoute();

		if (!$route instanceof RouteInterface) {
			return false;
		}

		return $route->getName() === 'admin-utils'
			&& $route->getArgument('page') === 'license-manager';
	}

	/** Check if this is one of the License screen's trial registration routes. */
	private function isLicenseTrialRoute(ServerRequestInterface $request): bool
	{
		$route = RouteContext::fromRequest($request)->getRoute();

		return $route instanceof RouteInterface
			&& in_array($route->getName(), self::TRIAL_ROUTES, true);
	}

	/** Create redirect response to license manager. */
	private function createLicenseRedirect(): ResponseInterface
	{
		$response = $this->responseFactory->createResponse();

		return $this->redirectRenderer->redirectFor($response, 'admin-utils', ['page' => 'license-manager']);
	}
}
