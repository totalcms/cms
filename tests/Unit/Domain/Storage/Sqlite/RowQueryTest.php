<?php

declare(strict_types=1);

use TotalCMS\Domain\Storage\Sqlite\CollectionDatabase;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\RowResult;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/*
 * A lookup that PHP code writes by hand: an exact value, a comparison, one of
 * a list, a prefix. The table answers it without reading every row into PHP.
 */

beforeEach(function (): void {
	$this->dir = tcmsTestTempDir('sqlite-query');
	mkdir($this->dir, 0755, true);

	$layout = new TableLayout(
		[
			'status' => ColumnKind::Text,
			'total'  => ColumnKind::Real,
			'sku'    => ColumnKind::Text,
			'paid'   => ColumnKind::Bool,
			'lines'  => ColumnKind::Json,
			'secret' => ColumnKind::Text,
			'note'   => ColumnKind::Text,
		],
		['id', 'status', 'total'],
		['status'],
		['secret'],
	);

	$this->db = new CollectionDatabase($this->dir . '/query.sqlite', $layout);

	foreach ([
		['id' => 'a', 'status' => 'paid', 'total' => 50.0, 'sku' => 'AB1', 'paid' => true, 'lines' => [1], 'secret' => 'x', 'note' => null],
		['id' => 'b', 'status' => 'Paid', 'total' => 100.0, 'sku' => 'ab2', 'paid' => true, 'lines' => [], 'secret' => 'y', 'note' => 'n'],
		['id' => 'c', 'status' => 'paid', 'total' => 250.5, 'sku' => 'B%3', 'paid' => false, 'lines' => [], 'secret' => 'z', 'note' => 'n'],
		['id' => 'd', 'status' => 'pending', 'total' => 10.0, 'sku' => 'A_4', 'paid' => false, 'lines' => [], 'secret' => 'x', 'note' => ''],
		['id' => 'e', 'status' => 'refunded', 'total' => 0.0, 'sku' => '100%', 'paid' => null, 'lines' => [], 'secret' => 'x', 'note' => null],
	] as $row) {
		$this->db->upsert($row);
	}

	$this->ids = fn (RowQuery $query): array => array_column($this->db->find($query)->rows, 'id');
});

afterEach(function (): void {
	$this->db->close();
	exec('/bin/rm -rf ' . escapeshellarg($this->dir));
});

it('returns every row, ordered by id, for an empty query', function (): void {
	$result = $this->db->find(RowQuery::all());

	expect($result)->toBeInstanceOf(RowResult::class);
	expect(array_column($result->rows, 'id'))->toBe(['a', 'b', 'c', 'd', 'e'])->and($result->total)->toBe(5);
});

it('matches exactly and by case', function (): void {
	expect(($this->ids)(RowQuery::all()->where('status', 'paid')))->toBe(['a', 'c']);
});

it('matches every condition it is given', function (): void {
	expect(($this->ids)(RowQuery::all()->where('status', 'paid')->where('paid', true)))->toBe(['a']);
});

it('compares numbers', function (): void {
	expect(($this->ids)(RowQuery::all()->where('total', 100, '>=')))->toBe(['b', 'c']);
	expect(($this->ids)(RowQuery::all()->where('total', 50.0, '<')))->toBe(['d', 'e']);
	expect(($this->ids)(RowQuery::all()->where('total', 10, '<=')))->toBe(['d', 'e']);
	expect(($this->ids)(RowQuery::all()->where('total', 100.0, '>')))->toBe(['c']);
});

it('matches a boolean', function (): void {
	expect(($this->ids)(RowQuery::all()->where('paid', false)))->toBe(['c', 'd']);
});

it('matches a missing value with null, and everything else with not-null', function (): void {
	expect(($this->ids)(RowQuery::all()->where('note', null)))->toBe(['a', 'e']);
	expect(($this->ids)(RowQuery::all()->where('note', null, '!=')))->toBe(['b', 'c', 'd']);
});

it('counts a row with no value as not equal to a value', function (): void {
	expect(($this->ids)(RowQuery::all()->where('note', 'n', '!=')))->toBe(['a', 'd', 'e']);
	expect(($this->ids)(RowQuery::all()->where('id', 'a', '!=')))->toBe(['b', 'c', 'd', 'e']);
});

it('matches any of a list, and nothing for an empty list', function (): void {
	expect(($this->ids)(RowQuery::all()->where('status', ['pending', 'refunded'], 'in')))->toBe(['d', 'e']);
	expect(($this->ids)(RowQuery::all()->where('status', [], 'in')))->toBe([]);
	expect($this->db->find(RowQuery::all()->where('status', [], 'in'))->total)->toBe(0);
});

it('matches a prefix by case, with % and _ as plain characters', function (): void {
	expect(($this->ids)(RowQuery::all()->where('sku', 'A_', 'prefix')))->toBe(['d']);
	expect(($this->ids)(RowQuery::all()->where('sku', 'ab', 'prefix')))->toBe(['b']);
	expect(($this->ids)(RowQuery::all()->where('sku', 'AB', 'prefix')))->toBe(['a']);
	expect(($this->ids)(RowQuery::all()->where('sku', '100%', 'prefix')))->toBe(['e']);
	expect(($this->ids)(RowQuery::all()->where('sku', '%', 'prefix')))->toBe([]);
});

it('sorts, pages and counts the whole match', function (): void {
	$result = $this->db->find(RowQuery::all()->orderBy('total', desc: true)->limit(2, 1));

	expect(array_column($result->rows, 'id'))->toBe(['b', 'a'])->and($result->total)->toBe(5);
});

it('sorts rows with the same value by id', function (): void {
	expect(($this->ids)(RowQuery::all()->orderBy('status')))->toBe(['b', 'a', 'c', 'd', 'e']);
	expect(($this->ids)(RowQuery::all()->orderBy('status', desc: true)))->toBe(['e', 'd', 'a', 'c', 'b']);
});

it('counts only the matching rows when it pages', function (): void {
	$result = $this->db->find(RowQuery::all()->where('status', 'paid')->limit(1));

	expect(array_column($result->rows, 'id'))->toBe(['a'])->and($result->total)->toBe(2);
});

it('returns the listed columns unless the whole row is asked for', function (): void {
	expect($this->db->find(RowQuery::all()->where('id', 'a'))->rows)->toBe([['id' => 'a', 'status' => 'paid', 'total' => 50.0]]);
	expect($this->db->find(RowQuery::all()->where('id', 'a')->whole())->rows)
		->toBe([['id' => 'a', 'status' => 'paid', 'total' => 50.0, 'sku' => 'AB1', 'paid' => true, 'lines' => [1], 'secret' => 'x', 'note' => null]]);
});

it('may filter on a column that is not listed', function (): void {
	expect(($this->ids)(RowQuery::all()->where('sku', 'AB1')))->toBe(['a']);
});

it('does not change the query it was built from', function (): void {
	$base = RowQuery::all()->where('status', 'paid');
	$base->where('paid', true)->limit(1);

	expect(($this->ids)($base))->toBe(['a', 'c']);
});

it('refuses a column the layout does not have', function (): void {
	$this->db->find(RowQuery::all()->where('nope" OR 1=1 --', 1));
})->throws(InvalidArgumentException::class);

it('refuses to sort on a column the layout does not have', function (): void {
	$this->db->find(RowQuery::all()->orderBy('nope'));
})->throws(InvalidArgumentException::class);

it('refuses to filter on a JSON column', function (): void {
	$this->db->find(RowQuery::all()->where('lines', '[]'));
})->throws(InvalidArgumentException::class);

it('refuses to sort on a JSON column', function (): void {
	$this->db->find(RowQuery::all()->orderBy('lines'));
})->throws(InvalidArgumentException::class);

it('refuses to filter on a password column', function (): void {
	$this->db->find(RowQuery::all()->where('secret', 'x'));
})->throws(InvalidArgumentException::class);

it('refuses to sort on a password column', function (): void {
	$this->db->find(RowQuery::all()->orderBy('secret'));
})->throws(InvalidArgumentException::class);

it('refuses an operator it does not know', function (): void {
	$this->db->find(RowQuery::all()->where('status', 'paid', 'LIKE'));
})->throws(InvalidArgumentException::class);

it('refuses a list for an operator that takes one value', function (): void {
	$this->db->find(RowQuery::all()->where('status', ['paid']));
})->throws(InvalidArgumentException::class);
