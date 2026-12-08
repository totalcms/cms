<?php

declare(strict_types=1);

namespace TotalCMS\Action\Webhook;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\WebhookSubscription\Data\WebhookSubscriptionData;
use TotalCMS\Domain\WebhookSubscription\Service\WebhookSubscriber;
use TotalCMS\Renderer\JsonRenderer;

/**
 * GET /api/webhooks: the webhooks the caller may see, without their secrets.
 */
readonly class WebhookListAction
{
	public function __construct(
		private WebhookSubscriber $subscriber,
		private JsonRenderer $jsonRenderer,
	) {
	}

	public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$apiKey = $request->getAttribute('apiKey');

		return $this->jsonRenderer->json($response, ['data' => array_map(
			static fn (WebhookSubscriptionData $webhook): array => $webhook->toPublicArray(),
			$this->subscriber->list($apiKey instanceof ApiKeyData ? $apiKey : null),
		)]);
	}
}
