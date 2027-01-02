<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Automation\Service;

use TotalCMS\Domain\Automation\Data\AutomationDescriptor;
use TotalCMS\Domain\Automation\Data\AutomationRunnerHealthData;

/**
 * Detects automations nobody runs: the site has automations that wait for
 * `tcms automations:process` (or its cron URL), and it does not come by.
 * Surfaced in the dashboard's Needs Attention card.
 *
 * A site sets up that cron line when it writes its first automation, so one
 * that gets an automation another way (a store's, an extension's) may never
 * have set it up: the schedule is there and silently never fires.
 */
readonly class AutomationRunnerHealth
{
	/**
	 * Minutes without a tick before the cron job counts as not running. Two
	 * hours, so that a host whose cron runs once an hour is not warned
	 * between two runs.
	 */
	public const int STALLED_MINUTES = 120;

	public function __construct(
		private AutomationLoader $loader,
		private AutomationStateStore $state,
	) {
	}

	public function status(): AutomationRunnerHealthData
	{
		$waiting = count(array_filter($this->loader->all(), $this->needsRunner(...)));
		$idle    = $this->idleMinutes();

		return new AutomationRunnerHealthData(
			stalled: $waiting > 0 && ($idle === null || $idle > self::STALLED_MINUTES),
			waiting: $waiting,
			idleMinutes: $idle,
		);
	}

	/**
	 * The dashboard's line about it, or null when there is nothing to say.
	 * Never breaks the dashboard: a site whose automations cannot be read
	 * gets no line.
	 *
	 * @return array{level: string, message: string, link: string, linkText: string, critical: bool}|null
	 */
	public function alert(): ?array
	{
		try {
			$health = $this->status();
		} catch (\Throwable) {
			return null;
		}

		if (!$health->stalled) {
			return null;
		}

		$waiting = $health->waiting === 1 ? '1 automation is' : "{$health->waiting} automations are";
		$idle    = $health->idleMinutes;
		$since   = match (true) {
			$idle === null => 'has never run',
			$idle >= 2880  => 'has not run for ' . intdiv($idle, 1440) . ' days',
			default        => 'has not run for ' . intdiv($idle, 60) . ' hours',
		};

		return [
			'level'    => 'warning',
			'message'  => "{$waiting} waiting to run, but the automations cron job {$since}.",
			'link'     => 'docs/automations/overview',
			'linkText' => 'Set up the cron job',
			// The Needs Attention card, not a banner across the home.
			'critical' => false,
		];
	}

	/**
	 * A schedule fires on a tick, and an event or a webhook that is not
	 * synchronous is queued for the next one. Only an automation with nothing
	 * but synchronous webhooks runs without the cron job.
	 */
	private function needsRunner(AutomationDescriptor $automation): bool
	{
		foreach ($automation->triggers as $trigger) {
			$type = (string)($trigger['type'] ?? '');
			if ($type === 'schedule' || $type === 'event') {
				return true;
			}
			if ($type === 'webhook' && !filter_var($trigger['sync'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
				return true;
			}
		}

		return false;
	}

	private function idleMinutes(): ?int
	{
		$last = $this->state->lastTick();
		$time = $last === null ? false : strtotime($last);

		return $time === false ? null : (int)max(0, floor((time() - $time) / 60));
	}
}
