<?php

declare(strict_types=1);

namespace TotalCMS\Action\Webhook;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\WebhookSubscription\Service\WebhookSubscriber;
use TotalCMS\Renderer\JsonRenderer;

/**
 * DELETE /api/webhooks/{id}: remove a webhook the caller may see.
 */
readonly class WebhookUnsubscribeAction
{
	public function __construct(
		private WebhookSubscriber $subscriber,
		private JsonRenderer $jsonRenderer,
	) {
	}

	/**
	 * @param array<string,string> $args
	 */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		$apiKey = $request->getAttribute('apiKey');

		if (!$this->subscriber->unsubscribe((string)($args['id'] ?? ''), $apiKey instanceof ApiKeyData ? $apiKey : null)) {
			return $this->jsonRenderer->json($response, ['error' => ['message' => 'Webhook not found']], 404);
		}

		return $this->jsonRenderer->json($response, ['deleted' => true]);
	}
}
