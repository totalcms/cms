<?php

declare(strict_types=1);

namespace TotalCMS\Middleware\Auth;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Service\ApiKeyAuthenticator;
use TotalCMS\Renderer\JsonRenderer;

/**
 * API Key Authentication Middleware.
 *
 * Validates API keys from the Authorization header and checks permissions.
 */
readonly class ApiKeyAuthMiddleware implements MiddlewareInterface
{
	public function __construct(
		private ApiKeyAuthenticator $authenticator,
		private JsonRenderer $jsonRenderer,
		private ResponseFactoryInterface $responseFactory,
	) {
	}

	#[\Override]
	public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		// Check if API key header is present
		if (!$this->authenticator->hasApiKeyHeader($request)) {
			return $this->unauthorizedResponse('API key required. Provide it in the Authorization header as "Bearer {key}" or in the X-API-Key header');
		}

		// Authenticate using API key
		$validatedKey = $this->authenticator->authenticate($request);

		if (!$validatedKey instanceof ApiKeyData) {
			// 403 for a key the site knows that does not grant this call.
			if ($this->authenticator->carriesKnownKey($request)) {
				return $this->jsonRenderer->json(
					$this->responseFactory->createResponse()->withStatus(403),
					['error' => ['message' => ApiKeyAuthenticator::notGrantedMessage($request)]]
				);
			}

			return $this->unauthorizedResponse('Invalid API key');
		}

		// API key is valid, add it to the request attributes for later use
		$request = $request->withAttribute('apiKey', $validatedKey);

		return $handler->handle($request);
	}

	private function unauthorizedResponse(string $message): ResponseInterface
	{
		return $this->jsonRenderer->json(
			$this->responseFactory->createResponse()->withStatus(401),
			['error' => ['message' => $message]]
		);
	}
}
