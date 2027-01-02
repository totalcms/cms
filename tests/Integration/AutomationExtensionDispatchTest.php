<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Automation\Service\AutomationLoader;
use TotalCMS\Domain\Automation\Service\AutomationQueue;
use TotalCMS\Domain\Automation\Service\AutomationRegistry;
use TotalCMS\Domain\Automation\Service\AutomationResolver;
use TotalCMS\Domain\Automation\Service\AutomationRunner;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Extension\Data\AutomationDefinition;
use TotalCMS\Domain\Object\Service\ObjectSaver;

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());

	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$this->app->getContainer()->get(CollectionFetcher::class)->fetchOrCreateReserved('automations');
});

it('merges registered extension automations into the dispatch list and runs them', function (): void {
	$container = $this->app->getContainer();

	$ran = new ArrayObject(['count' => 0]);
	$container->get(AutomationRegistry::class)->register(
		'test-vendor/ext:beat',
		new AutomationDefinition(
			'beat',
			'Heartbeat',
			[['type' => 'event', 'event' => 'object.created']],
			function ($ctx) use ($ran): string {
				$ran['count']++;

				return 'beat';
			},
		),
	);

	$loader = $container->get(AutomationLoader::class);

	// all() exposes the extension automation, tagged isExtension.
	$descriptor = collect($loader->all())->firstWhere('id', 'test-vendor/ext:beat');
	expect($descriptor)->not->toBeNull();
	expect($descriptor->isExtension)->toBeTrue();

	// handler() resolves the in-memory closure for a colon-keyed id.
	expect($loader->handler('test-vendor/ext:beat'))->toBeCallable();

	// the event resolver matches it.
	$matches = $container->get(AutomationResolver::class)->eventTriggers('object.created', 'blog');
	expect(collect($matches)->pluck('id')->all())->toContain('test-vendor/ext:beat');

	// the runner executes the closure and records success.
	$record = $container->get(AutomationRunner::class)
		->run('test-vendor/ext:beat', ['type' => 'event'], [], null, ['event' => 'object.created']);

	expect($record->status)->toBe('success');
	expect($record->return)->toBe('beat');
	expect($ran['count'])->toBe(1);
});

it('runs one of core\'s own automations as core:{id}, beside the extensions\'', function (): void {
	$container = $this->app->getContainer();
	$registry  = $container->get(AutomationRegistry::class);
	// A store's own automation is there only on a site with Commerce on.
	$before = array_keys($registry->core());

	$registry->registerCore(new AutomationDefinition('tidy', 'Tidy up', [['type' => 'schedule', 'cron' => '0 3 * * *']], static fn (): string => 'tidied'));
	$registry->register('test-vendor/ext:beat', new AutomationDefinition('beat', 'Heartbeat', [], static fn (): string => 'beat'));

	expect(array_keys($registry->core()))->toBe([...$before, 'core:tidy'])
		->and(array_keys($registry->all()))->toContain('core:tidy', 'test-vendor/ext:beat');

	$descriptor = collect($container->get(AutomationLoader::class)->all())->firstWhere('id', 'core:tidy');
	expect($descriptor->triggers)->toBe([['type' => 'schedule', 'cron' => '0 3 * * *']])
		// Read-only, as an extension's is: the handler is code.
		->and($descriptor->isExtension)->toBeTrue();

	$record = $container->get(AutomationRunner::class)->run('core:tidy', ['type' => 'manual'], []);

	expect($record->status)->toBe('success')
		->and($record->return)->toBe('tidied')
		->and(glob(cmsDataDir() . '.system/automations/core:tidy/runs/*.json'))->toHaveCount(1);
});

it('does not attempt to disable a failing extension automation', function (): void {
	$container = $this->app->getContainer();

	$container->get(AutomationRegistry::class)->register(
		'test-vendor/ext:bad',
		new AutomationDefinition('bad', 'Bad', [['type' => 'event', 'event' => 'object.created']], function ($ctx): void {
			throw new RuntimeException('boom');
		}),
	);

	// Repeated failures must not throw (disable() would 404 on a non-existent
	// collection record — the runner skips it for colon-keyed ids).
	$runner = $container->get(AutomationRunner::class);
	for ($i = 0; $i < 3; $i++) {
		$record = $runner->run('test-vendor/ext:bad', ['type' => 'event'], [], null, ['event' => 'object.created']);
		expect($record->status)->toBe('failed');
	}
});

it('queues an event without the object\'s password', function (): void {
	$container = $this->app->getContainer();
	$container->get(AutomationRegistry::class)->register(
		'test-vendor/ext:welcome',
		new AutomationDefinition('welcome', 'Welcome', [['type' => 'event', 'event' => 'object.created']], fn ($ctx): string => 'ok'),
	);

	$container->get(ActorContext::class)->set(Actor::system());
	$container->get(ObjectSaver::class)->saveObject('auth', [
		'id' => 'queued', 'name' => 'Queued', 'email' => 'queued@example.test', 'password' => quickPasswordHash(), 'active' => true, 'groups' => [],
	]);

	// The queue is files on disk: what a job carries is what is written there.
	$jobs = [];
	$container->get(AutomationQueue::class)->drain(function (array $job) use (&$jobs): void {
		$jobs[] = $job;
	});
	$queued = collect($jobs)->firstWhere('id', 'test-vendor/ext:welcome');

	expect($queued)->not->toBeNull()
		->and($queued['event']['object']['email'])->toBe('queued@example.test')
		->and($queued['event']['object'])->not->toHaveKey('password')
		->and(json_encode($jobs))->not->toContain(quickPasswordHash());
});
