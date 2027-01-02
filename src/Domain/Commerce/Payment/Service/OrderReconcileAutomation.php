<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Payment\Service;

use TotalCMS\Domain\Commerce\Store\Service\CommerceGate;
use TotalCMS\Domain\Extension\Data\AutomationDefinition;
use TotalCMS\Support\Config;

/**
 * The automation a store runs every quarter of an hour: the payment provider
 * is asked about the orders still waiting to be paid, so that a missed
 * webhook is mended without a cron line of the store's own.
 *
 * It is what `tcms commerce:reconcile` does, for a few seconds at most: the
 * cron URL runs inside a web request. Core registers it
 * (config/container.php), so the Automations page lists it with its runs and
 * a Run now button, and like any schedule it needs the automations cron job.
 */
readonly class OrderReconcileAutomation
{
	/** It runs, and keeps its history, as `core:commerce-reconcile`. */
	public const string ID = 'commerce-reconcile';

	public const string CRON = '*/15 * * * *';

	/** An order started less than this many minutes ago is left alone: its webhook may be on its way. */
	private const int MINUTES = 10;

	/** The longest one run asks for, in seconds. What it did not reach waits for the next. */
	private const int SECONDS = 10;

	/**
	 * @param \Closure(): CommerceGate    $gate       asked when a run starts
	 * @param \Closure(): OrderReconciler $reconciler built when a run has work to do
	 */
	public function __construct(
		private Config $config,
		private \Closure $gate,
		private \Closure $reconciler,
	) {
	}

	/**
	 * Null on a site with Commerce switched off: no row on the Automations
	 * page, and nothing for the cron job to be missed by.
	 */
	public function definition(): ?AutomationDefinition
	{
		if (($this->config->commerce['enabled'] ?? false) !== true) {
			return null;
		}

		return new AutomationDefinition(
			self::ID,
			'Ask the payment provider about orders still waiting to be paid',
			[['type' => 'schedule', 'cron' => self::CRON]],
			fn (): array => $this->run(),
		);
	}

	/**
	 * What the run's record keeps: how many orders were asked about, how many
	 * of them the provider could not be asked about (the Commerce log says
	 * why), and the ones that were settled: found paid, run out, or held for
	 * review.
	 *
	 * @return array{skipped: string}|array{asked: int, errors: int, settled: list<array{number: int, id: string, result: string}>}
	 */
	public function run(): array
	{
		$status = ($this->gate)()->status();
		if ($status->refusal() !== '') {
			return ['skipped' => $status->refusal()];
		}

		$rows = ($this->reconciler)()->run(self::MINUTES, false, time() + self::SECONDS);

		return [
			'asked'   => count($rows),
			'errors'  => count(array_filter($rows, static fn (array $row): bool => $row['result'] === OrderReconciler::ERROR)),
			'settled' => array_values(array_filter(
				$rows,
				static fn (array $row): bool => in_array($row['result'], [OrderReconciler::PAID, OrderReconciler::EXPIRED, OrderReconciler::REVIEW], true),
			)),
		];
	}
}
