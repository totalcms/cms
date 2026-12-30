<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Account\Listener\PasswordChangeListener;
use TotalCMS\Domain\Auth\Account\Service\AuthMailer;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Property\Data\StringData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Support\Config;

// The cases the feature test cannot reach through a route: an account that
// had no password, a collection that holds no accounts, a write with no
// earlier state. Each must send nothing.

/** @param array<string,string> $values */
function accountState(array $values): ObjectData
{
	return new ObjectData('sam', array_map(static fn (string $value): StringData => new StringData($value), $values));
}

beforeEach(function (): void {
	$this->mailer = $this->createMock(AuthMailer::class);

	$collection         = (new ReflectionClass(CollectionData::class))->newInstanceWithoutConstructor();
	$collection->schema = 'member';
	$collections        = $this->createStub(CollectionFetcher::class);
	$collections->method('fetchCollection')->willReturn($collection);

	$this->accounts = true;
	$schemas        = $this->createStub(SchemaFetcher::class);
	$schemas->method('isOrInherits')->willReturnCallback(fn (): bool => $this->accounts);

	$config       = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->auth = [];

	$this->listener = new PasswordChangeListener($this->mailer, $collections, $schemas, $config);
	$this->before   = accountState(['email' => 'sam@example.test', 'name' => 'Sam', 'password' => '$2y$10$old']);
	$this->after    = accountState(['email' => 'sam@example.test', 'name' => 'Sam', 'password' => '$2y$10$new']);
});

test('a changed password on an account collection sends the notice once', function (): void {
	$this->mailer->expects($this->once())->method('sendPasswordChanged')->with('sam@example.test', 'members', 'Sam');

	$this->listener->onObjectUpdated(['collection' => 'members', 'id' => 'sam', 'object' => $this->after, 'previous' => $this->before]);
});

test('the first password of an account that had none sends nothing', function (): void {
	$this->mailer->expects($this->never())->method('sendPasswordChanged');

	$guest = accountState(['email' => 'sam@example.test', 'name' => 'Sam', 'password' => '']);
	$this->listener->onObjectUpdated(['collection' => 'members', 'id' => 'sam', 'object' => $this->after, 'previous' => $guest]);
});

test('a password property on a collection that holds no accounts sends nothing', function (): void {
	$this->accounts = false;
	$this->mailer->expects($this->never())->method('sendPasswordChanged');

	$this->listener->onObjectUpdated(['collection' => 'vault', 'id' => 'sam', 'object' => $this->after, 'previous' => $this->before]);
});

test('an update with no earlier state sends nothing', function (): void {
	$this->mailer->expects($this->never())->method('sendPasswordChanged');

	$this->listener->onObjectUpdated(['collection' => 'members', 'id' => 'sam', 'object' => $this->after]);
});
