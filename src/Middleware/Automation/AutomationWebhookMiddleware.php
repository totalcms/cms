<?php

declare(strict_types=1);

namespace TotalCMS\Middleware\Automation;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Service\ApiKeyAuthenticator;
use TotalCMS\Domain\Automation\Service\AutomationResolver;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Security\CSRF\RequestOriginValidator;
use TotalCMS\Domain\Security\Request\ClientIpResolver;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Support\Config;

/**
 * Guards `POST /automations/{id}`. Resolves the automation's webhook trigger,
 * then enforces its `auth` mode: `apiKey` (must carry a key scoped to POST the
 * `/automations` endpoint) or `none` (public, per-IP rate-limited). The
 * resolved trigger is stashed on the request so the action doesn't re-resolve.
 */
final readonly class AutomationWebhookMiddleware implements MiddlewareInterface
{
	public const string ATTRIBUTE = 'automationWebhook';

	private const string RATE_PREFIX = 'auto_rl_';
	private const int WINDOW         = 60;

	public function __construct(
		private AutomationResolver $resolver,
		private ApiKeyAuthenticator $authenticator,
		private CacheManager $cache,
		private JsonRenderer $renderer,
		private ResponseFactoryInterface $responseFactory,
		private Config $config,
		private RequestOriginValidator $originValidator,
		private ClientIpResolver $clientIpResolver,
	) {
	}

	#[\Override]
	public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		// The id is the final path segment (`<base>/automations/<id>`); ids are
		// slug-formatted, so the id never contains a slash.
		$id      = basename($request->getUri()->getPath());
		$webhook = $this->resolver->webhook($id);

		if ($webhook === null) {
			return $this->error(404, 'No enabled webhook automation found for this URL.');
		}

		$auth = (string)($webhook['trigger']['auth'] ?? 'apiKey');

		if ($auth === 'none' || $auth === 'sameOrigin') {
			$denied = $this->rateLimit($request);
			if ($denied instanceof ResponseInterface) {
				return $denied;
			}

			// `sameOrigin`: only browser requests from this site's own host. Stops
			// other origins' JS/forms (the browser stamps a truthful Origin that
			// JS cannot forge), but a non-browser client can spoof it — so this is
			// CSRF-grade, not a substitute for an API key.
			if ($auth === 'sameOrigin' && !$this->originValidator->isSameOrigin($request)) {
				return $this->error(403, 'This webhook only accepts same-origin requests.');
			}
		} else {
			// authenticate() validates the key's method+path scope against the
			// request (via ApiKeyFetcher::validateKey), so a key that isn't scoped
			// to POST /automations is rejected here — same as the REST API.
			$apiKey = $this->authenticator->authenticate($request);
			if (!$apiKey instanceof ApiKeyData) {
				// 403 for a key the site knows that does not grant this call.
				return $this->authenticator->carriesKnownKey($request)
					? $this->error(403, 'This API key is not scoped for the automations endpoint. It needs POST and All Automations in Utilities → API Keys.')
					: $this->error(401, 'API key is missing or invalid.');
			}
		}

		return $handler->handle($request->withAttribute(self::ATTRIBUTE, $webhook));
	}

	/**
	 * Per-IP rate limit for `none`-auth webhooks. Returns a 429 response when
	 * over the limit, or null to proceed.
	 */
	private function rateLimit(ServerRequestInterface $request): ?ResponseInterface
	{
		$limit = (int)($this->config->automations['webhookPublicIpPerMinute'] ?? 60);
		if ($limit <= 0) {
			return null;
		}

		$key   = self::RATE_PREFIX . md5($this->clientIpResolver->resolve($request));
		$count = $this->cache->getData($key);
		$count = is_int($count) ? $count : 0;

		if ($count >= $limit) {
			return $this->error(429, 'Too many requests from this IP. Slow down.')
				->withHeader('Retry-After', (string)self::WINDOW);
		}

		$this->cache->storeData($key, $count + 1, self::WINDOW);

		return null;
	}

	private function error(int $status, string $message): ResponseInterface
	{
		return $this->renderer->json($this->responseFactory->createResponse($status), ['error' => ['message' => $message]]);
	}
}
