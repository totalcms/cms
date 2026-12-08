<?php

declare(strict_types=1);

namespace TotalCMS\Action\Webhook;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\WebhookSubscription\Service\WebhookSubscriber;
use TotalCMS\Renderer\JsonRenderer;

/**
 * GET /api/webhooks/{id}/secret: the signing secret of one webhook, for the
 * admin's Show Secret button. A signed-in site owner only: an API key was
 * shown the secret when it registered the webhook, and a key that leaks must
 * not be a way to read secrets back.
 */
readonly class WebhookSecretAction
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
		if ($request->getAttribute('apiKey') instanceof ApiKeyData) {
			return $this->jsonRenderer->json($response, ['error' => ['message' => 'A signing secret is shown to an API key once, when it registers the webhook.']], 403);
		}

		$secret = $this->subscriber->secret((string)($args['id'] ?? ''));
		if ($secret === null) {
			return $this->jsonRenderer->json($response, ['error' => ['message' => 'Webhook not found']], 404);
		}

		return $this->jsonRenderer->json($response->withHeader('Cache-Control', 'no-store'), ['data' => ['secret' => $secret]]);
	}
}
