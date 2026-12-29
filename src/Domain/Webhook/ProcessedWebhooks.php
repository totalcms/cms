<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Webhook;

use TotalCMS\Domain\Storage\AtomicJsonStore;
use TotalCMS\Domain\Storage\CorruptPolicy;

/**
 * Remembers which incoming webhooks were handled, so one that is sent again
 * is not handled again.
 *
 * A sender repeats a webhook when it gets no answer, and sometimes when it
 * does. Stripe and PayPal keep trying for three days; a webhook is remembered
 * for seven, then forgotten. It is remembered by the id the sender gave it.
 *
 * Two ways to use it:
 *
 * - {@see firstSeen()} checks and remembers in one locked step. Use it when
 *   handling a webhook twice would only waste work.
 * - {@see seen()} first, then {@see remember()} once the webhook was handled.
 *   Use it when the work must not be lost: if handling fails, the webhook is
 *   not remembered and the sender's retry gets another go.
 *
 * It lives in `.system/processed-webhooks.json`. A file that cannot be read
 * counts as empty: handling a webhook twice is safer than refusing them all.
 *
 * "Event" is not in the name on purpose: in webhook code it means one of
 * Total CMS's own events going out, which is the WebhookSubscription domain.
 */
final readonly class ProcessedWebhooks
{
	public const RETENTION = 7 * 86400;

	private const string FILE = '.system/processed-webhooks.json';

	/** A longer key is stored as a hash: a sender's id is short, and the file stays small. */
	private const int MAX_KEY = 200;

	public function __construct(private AtomicJsonStore $store)
	{
	}

	/** @param string $key the sender and the id it gave the webhook, such as `stripe:evt_123` */
	public function seen(string $key): bool
	{
		$key = $this->key($key);

		return $key !== '' && $this->fresh($this->store->load(self::FILE, CorruptPolicy::TreatAsEmpty)[$key] ?? null);
	}

	/** Remember a webhook that has now been handled. */
	public function remember(string $key): void
	{
		$key = $this->key($key);
		if ($key === '') {
			return;
		}

		$this->store->mutate(self::FILE, fn (array $events): array => $this->put($events, $key), CorruptPolicy::TreatAsEmpty, lock: true);
	}

	/**
	 * True the first time a webhook is seen, false every time after. The check
	 * and the remembering are one locked step, so two deliveries at the same
	 * moment cannot both be first.
	 */
	public function firstSeen(string $source, string $eventId): bool
	{
		$key = $this->key($source . ':' . $eventId);
		if ($key === '') {
			return false;
		}

		$first = false;
		$this->store->mutate(self::FILE, function (array $events) use ($key, &$first): array {
			if ($this->fresh($events[$key] ?? null)) {
				return $events;
			}
			$first = true;

			return $this->put($events, $key);
		}, CorruptPolicy::TreatAsEmpty, lock: true);

		return $first;
	}

	/**
	 * The remembered webhooks with this one added at the end, and the expired ones gone.
	 *
	 * @param array<string,mixed> $events
	 *
	 * @return array<string,int>
	 */
	private function put(array $events, string $key): array
	{
		unset($events[$key]);

		$kept = [];
		foreach ($events as $known => $at) {
			if (is_int($at) && $this->fresh($at)) {
				$kept[(string)$known] = $at;
			}
		}
		$kept[$key] = time();

		return $kept;
	}

	private function fresh(mixed $at): bool
	{
		return is_int($at) && $at > time() - self::RETENTION;
	}

	private function key(string $key): string
	{
		return strlen($key) > self::MAX_KEY ? 'sha256:' . hash('sha256', $key) : $key;
	}
}
