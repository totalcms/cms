<?php

declare(strict_types=1);

namespace TotalCMS\Domain\WebhookSubscription\Service;

use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Repository\ApiKeyRepository;
use TotalCMS\Domain\ApiKey\Service\ApiKeyPermissionChecker;
use TotalCMS\Domain\JobQueue\Data\JobData;
use TotalCMS\Domain\WebhookSubscription\Data\WebhookSubscriptionData;
use TotalCMS\Domain\WebhookSubscription\Repository\WebhookSubscriptionRepository;
use TotalCMS\Support\PublicHttpClient;

/**
 * Sends one queued event to one webhook: a JSON POST signed with the
 * webhook's secret (`X-TotalCMS-Signature: sha256=<hex HMAC of the body>`).
 *
 * Any 2xx is delivered. A 410 means the receiver is gone for good, so the
 * webhook is removed. Everything else (another status, a refused address, a
 * transport failure) counts as a failure and is thrown, so JobRunner retries
 * per its standard policy; enough failures in a row switch the webhook off.
 *
 * An instant webhook is sent by WebhookEventListener during the save, through
 * {@see send()}; it reaches this job only when that attempt failed.
 *
 * A webhook an API key registered ends with that key: once the key is
 * deleted, the webhook is removed instead of sent to. And it sends only what
 * the key can read now: an event from a collection the key has since lost is
 * dropped.
 *
 * It goes through PublicHttpClient because the URL is one somebody else
 * typed: it must never reach this server's own network, but for the hosts
 * the operator named in {@see AllowedWebhookHosts}.
 */
readonly class WebhookDeliveryJob
{
	private const int TIMEOUT_SECONDS = 5;

	public function __construct(
		private WebhookSubscriptionRepository $webhooks,
		private ApiKeyRepository $apiKeys,
		private PublicHttpClient $http,
		private ApiKeyPermissionChecker $permissions,
		private AllowedWebhookHosts $allowedHosts,
	) {
	}

	public function run(JobData $job): void
	{
		$data    = json_decode($job->payload, true);
		$webhook = is_array($data) ? $this->webhooks->findById((string)($data['webhook'] ?? '')) : null;
		if (!$webhook instanceof WebhookSubscriptionData || !$webhook->enabled) {
			return;
		}

		try {
			$this->send($webhook, is_array($data['body'] ?? null) ? $data['body'] : [], self::TIMEOUT_SECONDS);
		} catch (\Throwable $e) {
			$this->webhooks->recordDelivery($webhook->id, false);

			throw $e;
		}
	}

	/**
	 * Send one event now. Throws when it was not delivered, and counts no
	 * failure: that is for the caller, which knows whether a retry follows.
	 *
	 * @param array<mixed> $event
	 */
	public function send(WebhookSubscriptionData $webhook, array $event, int $timeout): void
	{
		$key = $webhook->apiKeyId === '' ? null : $this->apiKeys->findById($webhook->apiKeyId);
		if ($webhook->apiKeyId !== '' && !$key instanceof ApiKeyData) {
			$this->webhooks->delete($webhook->id);

			return;
		}
		if ($key instanceof ApiKeyData && !$this->permissions->allows($key, 'GET', 'collections/' . (string)($event['collection'] ?? ''))) {
			return;
		}

		$body   = json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
		$status = $this->http->post($webhook->url, $body, [
			'timeout'     => $timeout,
			'allow_hosts' => $this->allowedHosts->list(),
			'headers'     => [
				'Content-Type'         => 'application/json',
				'X-TotalCMS-Event'     => (string)($event['event'] ?? ''),
				'X-TotalCMS-Delivery'  => (string)($event['deliveryId'] ?? ''),
				'X-TotalCMS-Signature' => 'sha256=' . hash_hmac('sha256', $body, $webhook->secret),
			],
		])->statusCode;

		if ($status === 410) {
			$this->webhooks->delete($webhook->id);

			return;
		}
		if ($status < 200 || $status >= 300) {
			throw new \RuntimeException(sprintf('Webhook %s returned HTTP %d', $webhook->id, $status));
		}
		if ($webhook->failures > 0) {
			$this->webhooks->recordDelivery($webhook->id, true);
		}
	}
}
