<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Extension\Data\CollectionInstall;
use TotalCMS\Domain\Extension\Data\ExtensionManifest;
use TotalCMS\Domain\Extension\ExtensionContext;
use TotalCMS\Domain\Extension\Service\ExtensionSettingsManager;

// An extension that owns data asks core for its collection, instead of
// driving the collection services itself.

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());

	$container     = $this->app->getContainer();
	$this->context = new ExtensionContext(
		ExtensionManifest::fromArray(['id' => 'acme/ledger', 'name' => 'Ledger', 'version' => '1.0.0']),
		'/tmp',
		$container,
		$container->get(ExtensionSettingsManager::class),
		new NullLogger(),
	);
	$this->collections = $container->get(CollectionFetcher::class);
});

it('creates the collection once, with the settings given', function (): void {
	$settings = ['id' => 'ledger-entries', 'schema' => 'feed', 'name' => 'Ledger Entries', 'category' => 'Ledger', 'publicOperations' => []];

	expect($this->context->installCollection($settings))->toBe(CollectionInstall::Created);

	$this->collections->clearCache('ledger-entries');
	$collection = $this->collections->fetchCollection('ledger-entries');

	expect($collection?->schema)->toBe('feed')
		->and($collection?->name)->toBe('Ledger Entries')
		->and($this->context->installCollection($settings))->toBe(CollectionInstall::Existing);
});

it('leaves a collection that is there as its owner has it', function (): void {
	$this->app->getContainer()->get(CollectionSaver::class)->saveCollection(['id' => 'ledger-entries', 'schema' => 'feed', 'name' => 'Renamed by the owner']);

	expect($this->context->installCollection(['id' => 'ledger-entries', 'schema' => 'feed', 'name' => 'Ledger Entries']))->toBe(CollectionInstall::Existing);

	$this->collections->clearCache('ledger-entries');
	expect($this->collections->fetchCollection('ledger-entries')?->name)->toBe('Renamed by the owner');
});

it('refuses an id the site already uses on another schema', function (): void {
	$this->app->getContainer()->get(CollectionSaver::class)->saveCollection(['id' => 'ledger-entries', 'schema' => 'blog', 'name' => 'The site\'s own']);

	expect(fn () => $this->context->installCollection(['id' => 'ledger-entries', 'schema' => 'feed']))
		->toThrow(DomainException::class, "exists on the schema 'blog'");
});

it('refuses a collection stored in another format than the one it names', function (): void {
	$this->app->getContainer()->get(CollectionSaver::class)->saveCollection(['id' => 'ledger-entries', 'schema' => 'feed', 'name' => 'Ledger', 'format' => 'json']);

	// No format named: any is taken. The same one: taken. Another: refused.
	expect($this->context->installCollection(['id' => 'ledger-entries', 'schema' => 'feed']))->toBe(CollectionInstall::Existing)
		->and($this->context->installCollection(['id' => 'ledger-entries', 'schema' => 'feed', 'format' => 'json']))->toBe(CollectionInstall::Existing)
		->and(fn () => $this->context->installCollection(['id' => 'ledger-entries', 'schema' => 'feed', 'format' => 'sqlite']))
		->toThrow(DomainException::class, "is stored as 'json'");
});

it('tells a collection it can use from one the site cannot have', function (): void {
	expect(CollectionInstall::Created->created())->toBeTrue()
		->and(CollectionInstall::Existing->created())->toBeFalse()
		->and(CollectionInstall::Existing->available())->toBeTrue()
		->and(CollectionInstall::Skipped->available())->toBeFalse();
});

it('creates nothing when the schema is not on the site', function (): void {
	expect($this->context->installCollection(['id' => 'ledger-entries', 'schema' => 'acme-ledger-entry']))->toBe(CollectionInstall::Skipped)
		->and($this->collections->collectionExists('ledger-entries'))->toBeFalse();
});

it('needs an id and a schema', function (): void {
	expect(fn () => $this->context->installCollection(['id' => 'ledger-entries']))->toThrow(InvalidArgumentException::class);
});
