<?php

declare(strict_types=1);

namespace TotalCMS\Domain\WebhookSubscription\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Collection\Service\SystemCollectionChecker;
use TotalCMS\Domain\JobQueue\Data\JobData;
use TotalCMS\Domain\JobQueue\Service\JobQueuer;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\WebhookSubscription\Data\WebhookSubscriptionData;
use TotalCMS\Domain\WebhookSubscription\Repository\WebhookSubscriptionRepository;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

/**
 * Queues one delivery for every webhook that asked for the event that just
 * fired. Queued, not sent: a save never waits on somebody else's
 * server, and never fails because a webhook could not be queued.
 *
 * A webhook marked instant is the exception: it is sent here, during the
 * save, with a short time limit, so it does not depend on the job queue
 * running. One that fails or runs out of time is queued like the rest.
 * WebhookSubscriber decides which webhooks are instant.
 *
 * The body is fixed here, at event time, so a deleted object and the
 * `previous` of an update still reach the receiver. Objects go out as the
 * REST API returns them, without password fields. Every other event goes
 * out as its payload, under `data`.
 *
 * The store writing its own records (a cart, an order) sends no object
 * event, for the reason AutomationEventSubscriber gives: what happens to an
 * order is told by order.*, subscription.* and stock.*. An import sends no
 * object events either, only import.completed with the ids it wrote.
 */
readonly class WebhookEventListener
{
	/** How long a save waits on one instant webhook before queuing it instead. */
	private const int INSTANT_TIMEOUT_SECONDS = 2;

	private LoggerInterface $logger;

	public function __construct(
		private WebhookSubscriptionRepository $webhooks,
		private JobQueuer $jobs,
		private WebhookDeliveryJob $delivery,
		private SystemCollectionChecker $systemCollections,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::JobRunner);
	}

	/** @param array<string,mixed> $payload */
	public function handle(string $event, array $payload): void
	{
		try {
			$collection = (string)($payload['collection'] ?? '');
			$wanted     = array_filter(
				$this->webhooks->getAll(),
				static fn (WebhookSubscriptionData $webhook): bool => $webhook->wants($event, $collection),
			);
			if ($wanted === [] || $this->systemCollections->isSystemWrite($event, $payload)) {
				return;
			}

			$actor = is_array($payload['actor'] ?? null) ? $payload['actor'] : [];
			$body  = [
				'event'      => $event,
				'collection' => $collection,
				...$this->content($event, $payload),
				'actor'      => [
					'kind'     => (string)($actor['kind'] ?? ''),
					'userId'   => (string)($actor['userId'] ?? ''),
					'apiKeyId' => (string)($actor['apiKeyId'] ?? ''),
				],
				'timestamp'  => gmdate('Y-m-d\TH:i:s\Z'),
				'deliveryId' => bin2hex(random_bytes(8)),
			];

			foreach ($wanted as $webhook) {
				if ($webhook->instant && $this->sentNow($webhook, $body)) {
					continue;
				}
				$this->jobs->queueJob(JobData::TYPE_WEBHOOK, $collection, ['webhook' => $webhook->id, 'body' => $body]);
			}
		} catch (\Throwable $e) {
			$this->logger->error('Could not queue webhook deliveries', ['event' => $event, 'error' => $e->getMessage()]);
		}
	}

	/** @param array<string,mixed> $body */
	private function sentNow(WebhookSubscriptionData $webhook, array $body): bool
	{
		try {
			$this->delivery->send($webhook, $body, self::INSTANT_TIMEOUT_SECONDS);

			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * @param array<string,mixed> $payload
	 *
	 * @return array<string,mixed>
	 */
	private function content(string $event, array $payload): array
	{
		if (!str_starts_with($event, 'object.')) {
			return ['data' => array_diff_key($payload, ['collection' => true, 'actor' => true])];
		}

		return [
			'id'       => (string)($payload['id'] ?? ''),
			'object'   => $this->plain($payload['object'] ?? null),
			'previous' => $this->plain($payload['previous'] ?? null),
		];
	}

	/** @return array<string,mixed>|null */
	private function plain(mixed $object): ?array
	{
		return $object instanceof ObjectData ? $object->toArrayWithoutPasswords() : null;
	}
}
