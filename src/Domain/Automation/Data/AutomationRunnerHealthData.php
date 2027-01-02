<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Automation\Data;

/**
 * Whether the automations cron job is doing its work, as the dashboard
 * shows it.
 */
final readonly class AutomationRunnerHealthData
{
	/**
	 * @param bool $stalled     automations are waiting and nothing runs them
	 * @param int  $waiting     how many enabled automations need the cron job
	 * @param ?int $idleMinutes minutes since it last came by; null when it never has
	 */
	public function __construct(
		public bool $stalled,
		public int $waiting,
		public ?int $idleMinutes,
	) {
	}
}
