<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Utilities\CollectionSorter;
use TotalCMS\Domain\Collection\Utilities\SortRuleParser;
use TotalCMS\Domain\Query\Service\SortPushdown;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabase;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/*
 * Sort rules as an ORDER BY that gives the order CollectionSorter gives:
 * text as PHP compares it, rows without a value last in both directions,
 * and rows that compare equal in id order.
 */

beforeEach(function (): void {
	$this->dir = tcmsTestTempDir('sort-pushdown');
	mkdir($this->dir, 0755, true);

	$this->layout = new TableLayout(
		[
			'title'    => ColumnKind::Text,
			'code'     => ColumnKind::Text,
			'date'     => ColumnKind::Text,
			'price'    => ColumnKind::Real,
			'count'    => ColumnKind::Number,
			'draft'    => ColumnKind::Bool,
			'tags'     => ColumnKind::Json,
			'seo'      => ColumnKind::Json,
			'hidden'   => ColumnKind::Text,
			'password' => ColumnKind::Text,
		],
		['id', 'title', 'code', 'date', 'price', 'count', 'draft', 'tags', 'seo'],
		['title', 'date'],
		['password'],
		dates: ['date'],
	);

	$this->db = new CollectionDatabase($this->dir . '/sort.sqlite', $this->layout);

	// No text column mixes numbers and words: PHP's comparison is not a
	// consistent order there, so no two sorts of it need agree.
	foreach ([
		['id' => 'p01', 'title' => 'banana', 'code' => '9', 'date' => '2026-11-27T10:00:00-08:00', 'price' => 5.0, 'count' => 3, 'draft' => false],
		['id' => 'p02', 'title' => 'Apple', 'code' => '10', 'date' => '2026-11-27T19:00:00+01:00', 'price' => 12.5, 'count' => 10, 'draft' => true],
		['id' => 'p03', 'title' => 'apple', 'code' => '100', 'date' => '2025-03-01T00:00:00-07:00', 'price' => 0.0, 'count' => 0, 'draft' => false],
		['id' => 'p04', 'title' => 'Éclair', 'code' => '007', 'date' => '2027-01-15T08:30:00-08:00', 'price' => 99.99, 'count' => -4, 'draft' => null],
		['id' => 'p05', 'title' => '', 'code' => '', 'date' => '', 'price' => null, 'count' => null, 'draft' => true],
		['id' => 'p06', 'title' => null, 'code' => null, 'date' => null, 'price' => 5.0, 'count' => 3, 'draft' => false],
		['id' => 'p07', 'title' => 'cherry', 'code' => '7', 'date' => '2026-11-27T10:00:00-08:00', 'price' => 5.0, 'count' => 2.5, 'draft' => true],
		['id' => 'p08', 'title' => 'Banana', 'code' => '1.5', 'date' => '2024-06-30T23:59:59+00:00', 'price' => 1.25, 'count' => 100, 'draft' => false],
		['id' => 'p09', 'title' => 'zebra', 'code' => '-2', 'date' => '2026-01-01T00:00:00-08:00', 'price' => 7.0, 'count' => 7, 'draft' => null],
		['id' => 'p10', 'title' => 'apple', 'code' => '10', 'date' => '2026-11-27T10:00:00-08:00', 'price' => 12.5, 'count' => 10, 'draft' => true],
		['id' => 'p11', 'title' => 'éclair', 'code' => '55', 'date' => '2026-07-04T12:00:00-07:00', 'price' => 3.0, 'count' => 1, 'draft' => false],
		['id' => 'p12', 'title' => 'date', 'code' => '0', 'date' => '', 'price' => null, 'count' => 5, 'draft' => false],
	] as $row) {
		$this->db->upsert($row);
	}
});

afterEach(function (): void {
	$this->db->close();
	exec('/bin/rm -rf ' . escapeshellarg($this->dir));
});

it('sorts these in SQL', function (string $sort): void {
	expect(SortPushdown::plan($this->layout, SortRuleParser::parse($sort)))->not->toBeNull();
})->with(['date:desc', 'title:asc', 'title:asc:natural', 'price:desc', 'count:asc', 'draft:asc', 'date:desc,title:asc', '-date', 'id:desc', '']);

it('leaves these to PHP', function (string $sort): void {
	expect(SortPushdown::plan($this->layout, SortRuleParser::parse($sort)))->toBeNull();
})->with(['shuffle', 'date:desc,shuffle', 'seo.title:asc', 'tags:asc', 'price:asc:natural', 'draft:asc:natural', 'nope:asc', 'hidden:asc', 'password:asc', 'title:asc,nope:desc']);

it('orders as CollectionSorter does', function (string $sort): void {
	$rules = SortRuleParser::parse($sort);
	$sql   = array_column($this->db->find(SortPushdown::plan($this->layout, $rules)->apply(RowQuery::all()))->rows, 'id');
	$php   = array_column((new CollectionSorter($this->db->listed()))->sortByRules($rules), 'id');

	expect($sql)->toBe($php);
})->with([
	'', 'date:desc', 'date:asc', 'title:asc', 'title:desc', 'title:asc:natural', 'title:desc:natural', 'code:asc', 'code:desc',
	'price:desc', 'price:asc', 'count:asc', 'count:desc', 'draft:desc', 'draft:asc', 'id:desc', 'id:asc',
	'date:desc,title:asc', 'draft:asc,price:desc', 'price:asc,title:desc:natural,date:desc', '-date',
]);

it('skips a rule with no property, as the sorter does', function (): void {
	$rules = [['reverse' => true], ['property' => 'title', 'reverse' => true]];
	$sql   = array_column($this->db->find(SortPushdown::plan($this->layout, $rules)->apply(RowQuery::all()))->rows, 'id');
	$php   = array_column((new CollectionSorter($this->db->listed()))->sortByRules($rules), 'id');

	expect($sql)->toBe($php)->and($sql[0])->toBe('p11');
});

it('keeps the page and the conditions of the query it is applied to', function (): void {
	$query  = SortPushdown::plan($this->layout, SortRuleParser::parse('price:desc'))->apply(RowQuery::all()->where('draft', false)->limit(2, 1));
	$result = $this->db->find($query);

	expect(array_column($result->rows, 'id'))->toBe(['p06', 'p11'])->and($result->total)->toBe(6);
});
