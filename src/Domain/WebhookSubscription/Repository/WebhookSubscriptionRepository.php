<?php

declare(strict_types=1);

namespace TotalCMS\Domain\WebhookSubscription\Repository;

use TotalCMS\Domain\Storage\AtomicJsonStore;
use TotalCMS\Domain\Storage\CorruptPolicy;
use TotalCMS\Domain\WebhookSubscription\Data\WebhookSubscriptionData;

/**
 * The registered webhooks, in one file. It is read on every object write, so
 * a damaged file reads as no webhooks instead of failing the save, and is
 * never written over.
 */
class WebhookSubscriptionRepository
{
	private const string FILE_PATH = '.system/webhooks.json';

	/** Deliveries failed in a row before a webhook is switched off. */
	public const int MAX_FAILURES = 10;

	public function __construct(private readonly AtomicJsonStore $store)
	{
	}

	/**
	 * @return list<WebhookSubscriptionData>
	 */
	public function getAll(): array
	{
		return array_map(
			static fn (array $row): WebhookSubscriptionData => new WebhookSubscriptionData($row),
			$this->rowsOf($this->store->load(self::FILE_PATH, CorruptPolicy::RefuseWrites)),
		);
	}

	public function findById(string $id): ?WebhookSubscriptionData
	{
		return array_find($this->getAll(), static fn (WebhookSubscriptionData $webhook): bool => $webhook->id === $id);
	}

	public function save(WebhookSubscriptionData $webhook): void
	{
		$this->mutate(static fn (array $rows): array => [...$rows, $webhook->toArray()]);
	}

	public function delete(string $id): bool
	{
		$deleted = false;
		$this->mutate(static function (array $rows) use ($id, &$deleted): array {
			$kept    = array_values(array_filter($rows, static fn (array $row): bool => ($row['id'] ?? '') !== $id));
			$deleted = count($kept) !== count($rows);

			return $kept;
		});

		return $deleted;
	}

	/**
	 * Count a delivery: a success clears the failures, and a failure that
	 * reaches {@see MAX_FAILURES} in a row switches the webhook off.
	 */
	public function recordDelivery(string $id, bool $delivered): void
	{
		$this->mutate(static function (array $rows) use ($id, $delivered): array {
			foreach ($rows as $index => $row) {
				if (($row['id'] ?? '') !== $id) {
					continue;
				}
				$failures                  = $delivered ? 0 : (int)($row['failures'] ?? 0) + 1;
				$rows[$index]['failures']  = $failures;
				if ($failures >= self::MAX_FAILURES) {
					$rows[$index]['enabled'] = false;
				}
			}

			return $rows;
		});
	}

	/**
	 * @param callable(list<array<string,mixed>>): list<array<string,mixed>> $change
	 */
	private function mutate(callable $change): void
	{
		$ok = $this->store->mutate(
			self::FILE_PATH,
			fn (array $data): array => ['webhooks' => $change($this->rowsOf($data))],
			CorruptPolicy::RefuseWrites,
			lock: true,
			secret: true,
		);
		if (!$ok) {
			throw new \RuntimeException('Unable to write the webhooks file: ' . self::FILE_PATH);
		}
	}

	/**
	 * @param array<mixed> $data
	 *
	 * @return list<array<string,mixed>>
	 */
	private function rowsOf(array $data): array
	{
		$rows = $data['webhooks'] ?? [];

		return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
	}
}
