<?php

declare(strict_types=1);

namespace TotalCMS\Action\Webhook;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\WebhookSubscription\Service\WebhookSubscriber;
use TotalCMS\Renderer\JsonRenderer;

/**
 * POST /api/webhooks: register a webhook. The answer is the only time the
 * signing secret is shown.
 */
readonly class WebhookSubscribeAction
{
	public function __construct(
		private WebhookSubscriber $subscriber,
		private JsonRenderer $jsonRenderer,
	) {
	}

	public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$apiKey = $request->getAttribute('apiKey');

		try {
			$webhook = $this->subscriber->subscribe((array)$request->getParsedBody(), $apiKey instanceof ApiKeyData ? $apiKey : null);
		} catch (\InvalidArgumentException $e) {
			return $this->jsonRenderer->json($response, ['error' => ['message' => $e->getMessage()]], 400);
		} catch (\DomainException $e) {
			return $this->jsonRenderer->json($response, ['error' => ['message' => $e->getMessage()]], 403);
		}

		return $this->jsonRenderer->json($response, ['data' => [...$webhook->toPublicArray(), 'secret' => $webhook->secret]], 201);
	}
}
