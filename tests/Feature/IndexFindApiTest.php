<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Index\Data\RowQuery;
use TotalCMS\Domain\Index\Data\RowResult;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Schema\Service\SchemaSaver;

/*
 * IndexReader::find() with a RowQuery is the lookup the docs give an
 * extension (apis/php-api): these are the calls shown there, on a collection
 * of files and on a sqlite collection. A change that breaks one of them
 * breaks extensions.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$container = $this->app->getContainer();

	$container->get(SchemaSaver::class)->saveSchema([
		'id'         => 'ticket',
		'type'       => 'object',
		'properties' => [
			'id'     => ['type' => 'string', 'field' => 'id'],
			'status' => ['type' => 'string', 'field' => 'text'],
			'total'  => ['type' => 'number', 'field' => 'number'],
			'email'  => ['type' => 'string', 'field' => 'email'],
			'notes'  => ['type' => 'string', 'field' => 'textarea'],
		],
		'index' => ['id', 'status', 'total', 'email'],
	]);

	$collections = $container->get(CollectionSaver::class);
	$collections->saveCollection(['id' => 'tickets', 'name' => 'Tickets', 'schema' => 'ticket']);
	$collections->saveCollection(['id' => 'sqltickets', 'name' => 'SQL Tickets', 'schema' => 'ticket', 'format' => 'sqlite']);

	$saver = $container->get(ObjectSaver::class);
	foreach (['tickets', 'sqltickets'] as $collection) {
		$saver->saveObject($collection, ['id' => 'a', 'status' => 'paid', 'total' => 250, 'email' => 'ann@example.com', 'notes' => 'first']);
		$saver->saveObject($collection, ['id' => 'b', 'status' => 'paid', 'total' => 40, 'email' => 'bob@example.com', 'notes' => 'second']);
		$saver->saveObject($collection, ['id' => 'c', 'status' => 'open', 'total' => 900, 'email' => 'cy@example.com', 'notes' => 'third']);
		$saver->saveObject($collection, ['id' => 'd', 'status' => 'paid', 'total' => 100, 'email' => 'Ann@example.com', 'notes' => 'fourth']);
	}

	$this->index = $container->get(IndexReader::class);
});

dataset('both formats', ['a collection of files' => ['tickets'], 'a sqlite collection' => ['sqltickets']]);

it('finds by conditions, in an order, one page at a time', function (string $collection): void {
	$query = RowQuery::all()
		->where('status', 'paid')
		->where('total', 100, '>=')
		->orderBy('total', desc: true);

	$first = $this->index->find($collection, $query->limit(1));
	$next  = $this->index->find($collection, $query->limit(1, 1));

	expect($first)->toBeInstanceOf(RowResult::class)
		->and($first->total)->toBe(2)
		->and(array_column($first->rows, 'id'))->toBe(['a'])
		->and(array_column($next->rows, 'id'))->toBe(['d'])
		->and(array_column($this->index->find($collection, $query)->rows, 'id'))->toBe(['a', 'd']);
})->with('both formats');

it('gives each row the properties of the index', function (string $collection): void {
	$row = $this->index->find($collection, RowQuery::all()->where('id', 'b'))->rows[0];

	expect($row)->toBe(['id' => 'b', 'status' => 'paid', 'total' => 40.0, 'email' => 'bob@example.com']);
})->with('both formats');

it('compares with every operator the docs list', function (string $collection): void {
	$ids = fn (RowQuery $query): array => array_column($this->index->find($collection, $query->orderBy('id'))->rows, 'id');

	expect($ids(RowQuery::all()->where('status', 'paid', '!=')))->toBe(['c'])
		->and($ids(RowQuery::all()->where('total', 100, '<')))->toBe(['b'])
		->and($ids(RowQuery::all()->where('total', 100, '<=')))->toBe(['b', 'd'])
		->and($ids(RowQuery::all()->where('total', 250, '>')))->toBe(['c'])
		->and($ids(RowQuery::all()->where('id', ['a', 'c', 'zz'], 'in')))->toBe(['a', 'c'])
		->and($ids(RowQuery::all()->where('email', 'bob@', 'prefix')))->toBe(['b'])
		->and($ids(RowQuery::all()->where('email', 'ann@example.com')))->toBe(['a'])
		->and($ids(RowQuery::all()))->toBe(['a', 'b', 'c', 'd']);
})->with('both formats');

it('finds the one other object that holds a value', function (string $collection): void {
	expect(array_column($this->index->find($collection, RowQuery::holding('email', 'bob@example.com'))->rows, 'id'))->toBe(['b'])
		->and($this->index->find($collection, RowQuery::holding('email', 'bob@example.com', 'b'))->rows)->toBe([])
		->and($this->index->find($collection, RowQuery::holding('email', 'nobody@example.com'))->total)->toBe(0);
})->with('both formats');

it('refuses a property the collection does not have', function (string $collection): void {
	expect(fn () => $this->index->find($collection, RowQuery::all()->where('nope', 1)))->toThrow(InvalidArgumentException::class);
})->with('both formats');
