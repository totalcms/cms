<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Automation;

use PHPUnit\Framework\TestCase;
use Tests\Fakes\InMemoryFilesystem;
use TotalCMS\Domain\Automation\Service\AutomationStateStore;

final class AutomationStateStoreTest extends TestCase
{
	public function testRecordsAndReadsPerTriggerLastFire(): void
	{
		$store = new AutomationStateStore(new InMemoryFilesystem());

		expect($store->lastFire('daily', 't0'))->toBeNull();

		$store->recordFire('daily', 't0', '2026-05-31T01:00:00+00:00');

		expect($store->lastFire('daily', 't0'))->toBe('2026-05-31T01:00:00+00:00');
		expect($store->lastFire('daily', 't1'))->toBeNull();
	}

	public function testTracksConsecutiveFailureCountsAndResets(): void
	{
		$store = new AutomationStateStore(new InMemoryFilesystem());

		expect($store->incrementFailures('daily'))->toBe(1);
		expect($store->incrementFailures('daily'))->toBe(2);
		expect($store->failures('daily'))->toBe(2);

		$store->resetFailures('daily');
		expect($store->failures('daily'))->toBe(0);
	}

	public function testKeepsWhenTheCronJobLastCameBy(): void
	{
		$fs    = new InMemoryFilesystem();
		$store = new AutomationStateStore($fs);

		expect($store->lastTick())->toBeNull();

		$store->recordTick('2027-01-01T10:00:00+00:00');
		$store->recordTick('2027-01-01T10:01:00+00:00');

		expect($store->lastTick())->toBe('2027-01-01T10:01:00+00:00');
		// Beside the automations' own state, under a name no automation id can take.
		expect($fs->fileExists('.system/automations/.runner.json'))->toBeTrue();
	}

	public function testMalformedStateReadsAsEmptyAndIsNotOverwritten(): void
	{
		$fs = new InMemoryFilesystem();
		$fs->write('.system/automations/daily.state.json', '{"failures": ');
		$store = new AutomationStateStore($fs);

		expect($store->failures('daily'))->toBe(0);
		expect($store->incrementFailures('daily'))->toBe(1);
		expect($fs->read('.system/automations/daily.state.json'))->toBe('{"failures": ');
	}
}
