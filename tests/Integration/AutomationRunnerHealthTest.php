<?php

declare(strict_types=1);

use TotalCMS\Domain\Automation\Service\AutomationLoader;
use TotalCMS\Domain\Automation\Service\AutomationRegistry;
use TotalCMS\Domain\Automation\Service\AutomationRunnerHealth;
use TotalCMS\Domain\Automation\Service\AutomationStateStore;
use TotalCMS\Domain\Automation\Service\AutomationTicker;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Extension\Data\AutomationDefinition;
use TotalCMS\Domain\Object\Service\ObjectSaver;

// A site can get an automation without ever writing one (a store's, an
// extension's), and so without ever setting up the automations cron job.
// The dashboard's Needs Attention card reads this to say so.
beforeEach(function (): void {
	recursiveDelete(cmsDataDir());

	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();
	$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('automations');

	$this->health = fn () => $this->c->get(AutomationRunnerHealth::class)->status();
	$this->save   = function (string $id, array $trigger, bool $enabled = true): void {
		$this->c->get(ObjectSaver::class)->saveObject('automations', [
			'id'       => $id,
			'name'     => ucfirst($id),
			'enabled'  => $enabled,
			'triggers' => ['t0' => ['id' => 't0'] + $trigger],
			'handler'  => "<?php\n\nreturn function (\$ctx) { return 1; };\n",
		]);
	};
});

it('says nothing on a site with no automations, whether or not the cron job runs', function (): void {
	$health = ($this->health)();

	expect($health->stalled)->toBeFalse()
		->and($health->waiting)->toBe(0)
		->and($health->idleMinutes)->toBeNull();
});

it('is stalled when an automation waits and the cron job has never come by', function (): void {
	($this->save)('nightly', ['type' => 'schedule', 'cron' => '0 1 * * *']);
	($this->save)('switched-off', ['type' => 'schedule', 'cron' => '0 1 * * *'], enabled: false);

	$health = ($this->health)();

	expect($health->stalled)->toBeTrue()
		->and($health->waiting)->toBe(1)
		->and($health->idleMinutes)->toBeNull();
});

it('is healthy once a tick has run, from the command or the cron URL', function (): void {
	($this->save)('nightly', ['type' => 'schedule', 'cron' => '0 1 * * *']);

	$this->c->get(AutomationTicker::class)->tick();
	$health = ($this->health)();

	expect($health->stalled)->toBeFalse()
		->and($health->idleMinutes)->toBe(0);
});

it('is stalled again when the cron job stopped coming by', function (int $minutesAgo, bool $stalled): void {
	($this->save)('nightly', ['type' => 'schedule', 'cron' => '0 1 * * *']);
	$this->c->get(AutomationStateStore::class)->recordTick(gmdate('c', time() - $minutesAgo * 60));

	$health = ($this->health)();

	expect($health->stalled)->toBe($stalled)
		->and($health->idleMinutes)->toBe($minutesAgo);
})->with([
	'an hourly cron, between two runs' => [61, false],
	'two hours'                        => [120, false],
	'longer than two hours'            => [121, true],
	'days'                             => [4000, true],
]);

it('counts what is queued for the next tick, not what runs in the request', function (array $trigger, int $waiting): void {
	($this->save)('hook', $trigger);

	expect(($this->health)()->waiting)->toBe($waiting);
})->with([
	'an event'              => [['type' => 'event', 'event' => 'object.created'], 1],
	'a webhook, queued'     => [['type' => 'webhook', 'auth' => 'none'], 1],
	'a synchronous webhook' => [['type' => 'webhook', 'auth' => 'none', 'sync' => true], 0],
]);

it('counts the automations core and extensions register, which no one set a cron job up for', function (): void {
	$registry = $this->c->get(AutomationRegistry::class);
	$registry->registerCore(new AutomationDefinition('tidy', 'Tidy', [['type' => 'schedule', 'cron' => '*/15 * * * *']], static fn (): int => 1));
	$registry->register('test-vendor/ext:prune', new AutomationDefinition('prune', 'Prune', [['type' => 'schedule', 'cron' => '30 3 * * *']], static fn (): int => 1));

	$health = ($this->health)();

	expect($health->stalled)->toBeTrue()
		->and($health->waiting)->toBe(2);
});

// The line in the dashboard's Needs Attention card.
it('has nothing to tell the dashboard while the cron job runs, or with nothing waiting', function (): void {
	expect($this->c->get(AutomationRunnerHealth::class)->alert())->toBeNull();

	($this->save)('nightly', ['type' => 'schedule', 'cron' => '0 1 * * *']);
	$this->c->get(AutomationTicker::class)->tick();

	expect($this->c->get(AutomationRunnerHealth::class)->alert())->toBeNull();
});

it('tells the dashboard that the cron job never ran, in the Needs Attention card', function (): void {
	($this->save)('nightly', ['type' => 'schedule', 'cron' => '0 1 * * *']);

	expect($this->c->get(AutomationRunnerHealth::class)->alert())->toBe([
		'level'    => 'warning',
		'message'  => '1 automation is waiting to run, but the automations cron job has never run.',
		'link'     => 'docs/automations/overview',
		'linkText' => 'Set up the cron job',
		'critical' => false,
	]);
});

it('tells the dashboard for how long the cron job has not run', function (int $minutesAgo, string $since): void {
	($this->save)('nightly', ['type' => 'schedule', 'cron' => '0 1 * * *']);
	($this->save)('hourly', ['type' => 'schedule', 'cron' => '0 * * * *']);
	$this->c->get(AutomationStateStore::class)->recordTick(gmdate('c', time() - $minutesAgo * 60));

	expect($this->c->get(AutomationRunnerHealth::class)->alert()['message'])
		->toBe("2 automations are waiting to run, but the automations cron job has not run for {$since}.");
})->with([
	[200, '3 hours'],
	[3 * 1440 + 5, '3 days'],
]);

it('gives the dashboard no line when the automations cannot be read', function (): void {
	$health = new AutomationRunnerHealth(
		(new ReflectionClass(AutomationLoader::class))->newInstanceWithoutConstructor(),
		$this->c->get(AutomationStateStore::class),
	);

	expect($health->alert())->toBeNull();
});

