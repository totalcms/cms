<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin\OAuth;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\OAuth\Data\OAuthClientData;
use TotalCMS\Domain\OAuth\Repository\OAuthClientRepository;
use TotalCMS\Domain\OAuth\Repository\OAuthGrantRepository;
use TotalCMS\Domain\OAuth\Service\OAuthActivityLogger;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Renderer\JsonRenderer;

/**
 * DELETE /api/oauth-clients/{id} — delete a client and cascade-revoke its grants.
 */
readonly class OAuthClientDeleteAction
{
	public function __construct(
		private OAuthClientRepository $clients,
		private OAuthGrantRepository $grants,
		private JsonRenderer $jsonRenderer,
		private PhpSession $session,
		private OAuthActivityLogger $activityLogger,
	) {
	}

	/** @param array<string,mixed> $args */
	public function __invoke(
		ServerRequestInterface $request,
		ResponseInterface $response,
		array $args,
	): ResponseInterface {
		$key = trim((string)($args['id'] ?? ''));

		if ($key === '') {
			return $this->jsonRenderer->json($response->withStatus(400), [
				'error' => ['message' => 'Client ID is required'],
			]);
		}

		$client = $this->clients->findByKey($key);
		if (!$client instanceof OAuthClientData) {
			return $this->jsonRenderer->json($response->withStatus(404), [
				'error' => ['message' => 'OAuth client not found'],
			]);
		}

		$id = $client->id;

		// Cascade: revoke all grants for this client, then delete the client.
		$this->grants->deleteByClientId($id);
		$this->clients->delete($id);

		$deletedBy = (string)$this->session->get(SessionKeys::AUTH_USER, 'admin');
		$this->activityLogger->clientDeleted($id, $deletedBy);

		return $this->jsonRenderer->json($response, [
			'success' => true,
			'message' => 'OAuth client deleted',
		]);
	}
}
