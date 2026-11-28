<?php

declare(strict_types=1);

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\CLI\Command\DeployCommand;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\JobQueue\Service\JobQueuer;
use TotalCMS\TotalCMS;

/*
 * A deploy is how files changed in git arrive on a server. A save writes its
 * own row, but nothing writes a row for a file that git put there, so a
 * deploy queues a rebuild of each collection's table.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	$this->setUpApp(bootstrap());
	$container = $this->app->getContainer();

	$collections = $container->get(CollectionSaver::class);
	$collections->saveCollection(['id' => 'deploynotes', 'name' => 'Notes', 'schema' => 'blog']);
	$collections->saveCollection(['id' => 'deploydocs', 'name' => 'Docs', 'schema' => 'blog', 'format' => 'markdown']);

	$this->queued = [];
	$queuer       = $this->createMock(JobQueuer::class);
	$queuer->method('queueBuildIndex')->willReturnCallback(function (string $collection): void {
		$this->queued[] = $collection;
	});
	$container->set(JobQueuer::class, $queuer);

	$totalcms = $this->createMock(TotalCMS::class);
	$totalcms->method('container')->willReturn($container);

	$app = new Application();
	$app->addCommand(new DeployCommand($totalcms));
	$this->deploy = new CommandTester($app->find('deploy'));
});

it('queues a rebuild of every collection\'s table', function (): void {
	$code = $this->deploy->execute(['--skip-container' => true, '--skip-cache' => true, '--skip-migrations' => true]);

	expect($code)->toBe(0);
	expect($this->queued)->toContain('deploynotes')->toContain('deploydocs');
	expect($this->deploy->getDisplay())->toContain('Collection tables')->toContain('Queued ' . count($this->queued));
});

it('queues nothing with --skip-index', function (): void {
	$code = $this->deploy->execute(['--skip-container' => true, '--skip-cache' => true, '--skip-migrations' => true, '--skip-index' => true]);

	expect($code)->toBe(0);
	expect($this->queued)->toBe([]);
	expect($this->deploy->getDisplay())->not->toContain('Collection tables');
});

it('says how many rebuilds it queued in --json', function (): void {
	$this->deploy->execute(['--skip-container' => true, '--skip-cache' => true, '--skip-migrations' => true, '--json' => true]);

	$data = json_decode($this->deploy->getDisplay(), true);
	expect($data['index']['queued'])->toBe(count($this->queued))->toBeGreaterThanOrEqual(2);
});
