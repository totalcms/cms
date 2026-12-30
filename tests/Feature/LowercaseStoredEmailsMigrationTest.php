<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Index\Data\RowQuery;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Migration\Migration\LowercaseStoredEmailsMigration;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Schema\Service\SchemaSaver;

// An email is stored in lowercase. An address saved before that keeps its
// case until its object is saved again; this pass rewrites those, once.

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	recursiveDelete(cmsDataDir());
	$this->setUpApp(bootstrap());

	$this->c = $this->app->getContainer();
	$this->c->get(ActorContext::class)->set(Actor::system());

	// A schema whose email keeps its case stores an address as every schema
	// did before; taking the setting away is the update.
	$this->schema = function (bool $keepsCase): void {
		$this->c->get(SchemaSaver::class)->saveSchema([
			'id'         => 'member',
			'properties' => [
				'id'    => ['$ref' => 'https://www.totalcms.co/schemas/properties/slug.json', 'field' => 'slug'],
				'note'  => ['type' => 'string', 'field' => 'text'],
				'email' => ['$ref' => 'https://www.totalcms.co/schemas/properties/email.json', 'field' => 'email', 'unique' => true]
					+ ($keepsCase ? ['settings' => ['lowercase' => false]] : []),
			],
			'required' => ['id'],
			'index'    => ['id', 'email'],
		]);
	};
	($this->schema)(true);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'members', 'schema' => 'member', 'name' => 'Members']);

	$this->stored = fn (string $id, string $email) => $this->c->get(ObjectSaver::class)->saveObject('members', ['id' => $id, 'email' => $email, 'note' => "Note of {$id}"]);
	// What is stored, which is what a lookup and the unique check compare.
	// An object that is read builds its email again, so it always reads in
	// lowercase and shows nothing of this.
	$this->member = fn (string $id): array => $this->c->get(IndexRepository::class)->find('members', RowQuery::all()->where('id', $id)->whole())->rows[0];
});

it('rewrites the addresses that hold a capital, and nothing else of the object', function (): void {
	($this->stored)('ann', 'Ann@Example.com');
	($this->stored)('bob', 'bob@example.com');
	($this->schema)(false);
	$before = ($this->member)('ann');

	$heard = [];
	$this->c->get(EventDispatcher::class)->listen(CoreEvent::OBJECT_UPDATED, function () use (&$heard): void {
		$heard[] = 'updated';
	});

	expect($before['email'])->toBe('Ann@Example.com')
		->and($this->c->get(LowercaseStoredEmailsMigration::class)->run())->toBe(1);

	$after = ($this->member)('ann');
	expect($after['email'])->toBe('ann@example.com')
		->and(array_diff_key($after, ['email' => 1]))->toBe(array_diff_key($before, ['email' => 1]))
		// A lookup finds the object by the address as it is now stored.
		->and($this->c->get(IndexRepository::class)->find('members', RowQuery::holding('email', 'ann@example.com'))->rows)->toHaveCount(1)
		// Nothing changed that a webhook or an automation should hear about.
		->and($heard)->toBe([]);
});

it('has nothing left to do the second time', function (): void {
	($this->stored)('ann', 'Ann@Example.com');
	($this->schema)(false);
	$migration = $this->c->get(LowercaseStoredEmailsMigration::class);

	expect($migration->run())->toBe(1)
		->and($migration->run())->toBe(0);
});

it('leaves the second of two objects whose addresses differ only by case', function (): void {
	($this->stored)('ann', 'ann@example.com');
	($this->stored)('ann2', 'ANN@example.com');
	($this->schema)(false);

	expect($this->c->get(LowercaseStoredEmailsMigration::class)->run())->toBe(0)
		->and(($this->member)('ann')['email'])->toBe('ann@example.com')
		->and(($this->member)('ann2')['email'])->toBe('ANN@example.com');
});

it('leaves a property that keeps its case', function (): void {
	($this->stored)('cara', 'Cara@Example.com');

	expect($this->c->get(LowercaseStoredEmailsMigration::class)->run())->toBe(0)
		->and(($this->member)('cara')['email'])->toBe('Cara@Example.com');
});
