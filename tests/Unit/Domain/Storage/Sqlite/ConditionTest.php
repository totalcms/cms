<?php

declare(strict_types=1);

use TotalCMS\Domain\Storage\Sqlite\CollectionDatabase;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\Condition;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/*
 * One plain-SQL test on a column, written so that it answers as the PHP
 * filter does: a date is an instant whatever offset it was stored with, an
 * empty date is never past or future, and "not" follows CollectionRefiner (a
 * property with no value never matches, an empty one does).
 */

beforeEach(function (): void {
	$this->dir = tcmsTestTempDir('sqlite-condition');
	mkdir($this->dir, 0755, true);

	$this->layout = new TableLayout(
		['date' => ColumnKind::Text, 'draft' => ColumnKind::Bool, 'tags' => ColumnKind::Json, 'secret' => ColumnKind::Text],
		['id', 'date', 'draft', 'tags'],
		['date'],
		['secret'],
	);

	$this->db = new CollectionDatabase($this->dir . '/condition.sqlite', $this->layout);

	// a and b are the same instant, 1795802400, written with two offsets.
	foreach ([
		['id' => 'a', 'date' => '2026-11-27T10:00:00-08:00', 'draft' => false],
		['id' => 'b', 'date' => '2026-11-27T19:00:00+01:00', 'draft' => true],
		['id' => 'c', 'date' => '2026-03-01T00:00:00-07:00', 'draft' => null],
		['id' => 'd', 'date' => '', 'draft' => false],
	] as $row) {
		$this->db->upsert($row);
	}

	$this->ids = fn (Condition $condition): array => array_column($this->db->find(RowQuery::all()->whereCondition($condition))->rows, 'id');
});

afterEach(function (): void {
	$this->db->close();
	exec('/bin/rm -rf ' . escapeshellarg($this->dir));
});

it('compares dates as instants, whatever their offset', function (): void {
	expect(($this->ids)(Condition::time('date', '<', 1795802400)))->toBe(['c']);
	expect(($this->ids)(Condition::time('date', '<=', 1795802400)))->toBe(['a', 'b', 'c']);
	expect(($this->ids)(Condition::time('date', '>=', 1795802400)))->toBe(['a', 'b']);
	expect(($this->ids)(Condition::time('date', '>', 1795802400)))->toBe([]);
});

it('never matches an empty date', function (): void {
	expect(($this->ids)(Condition::time('date', '>', 0)))->toBe(['a', 'b', 'c']);
});

it('negates as the filter does: a null value never matches, an empty one does', function (): void {
	expect(($this->ids)(Condition::not('date', Condition::time('date', '<', 1795802400))))->toBe(['a', 'b', 'd']);
	expect(($this->ids)(Condition::not('draft', Condition::compare('draft', '=', true))))->toBe(['a', 'd']);   // c is null
});

it('joins conditions with AND', function (): void {
	expect(($this->ids)(Condition::all(Condition::time('date', '>=', 1795802400), Condition::compare('draft', '=', false))))->toBe(['a']);
	expect(($this->ids)(Condition::all()))->toBe(['a', 'b', 'c', 'd']);
});

it('matches nothing for none()', function (): void {
	expect(($this->ids)(Condition::none()))->toBe([]);
});

it('keeps every rule of where() when the comparison is written as a condition', function (): void {
	expect(($this->ids)(Condition::compare('draft', '!=', true)))->toBe(['a', 'c', 'd']);              // a null is not equal to anything
	expect(($this->ids)(Condition::compare('id', 'in', ['a', 'd', 'zz'])))->toBe(['a', 'd']);
	expect(($this->ids)(Condition::compare('date', 'prefix', '2026-11')))->toBe(['a', 'b']);
	expect(array_column($this->db->find(RowQuery::all()->where('draft', false))->rows, 'id'))->toBe(['a', 'd']);
});

it('refuses a column the layout does not have', function (): void {
	Condition::time('nope', '<', 1)->toSql($this->layout);
})->throws(InvalidArgumentException::class);

it('refuses a column that may not be filtered on', function (string $column): void {
	expect(fn () => Condition::compare($column, '=', 'x')->toSql($this->layout))->toThrow(InvalidArgumentException::class, 'Cannot filter');
	expect(fn () => Condition::not($column, Condition::none())->toSql($this->layout))->toThrow(InvalidArgumentException::class, 'Cannot filter');
})->with(['tags', 'secret']);

it('refuses to read a column that is not text as a date', function (): void {
	Condition::time('draft', '<', 1)->toSql($this->layout);
})->throws(InvalidArgumentException::class, 'not text');

it('refuses an operator a date comparison does not have', function (): void {
	Condition::time('date', '=', 1);
})->throws(InvalidArgumentException::class);

it('binds every value and writes none into the statement', function (): void {
	[$sql, $values] = Condition::all(
		Condition::compare('id', '=', "x' OR 1=1 --"),
		Condition::time('date', '<', 5),
	)->toSql($this->layout);

	expect($sql)->not->toContain('OR 1=1')->and($values[0])->toBe("x' OR 1=1 --")->and(end($values))->toBe(5);
	expect(substr_count($sql, '?'))->toBe(count($values));
});

it('answers as the clock does for dates near the moment, whatever offset they carry', function (string $op): void {
	// Dates within a day either side of the moment, written with every kind
	// of offset: where the text of a date and its instant disagree most.
	$moment  = 1795802400;
	$offsets = ['-12:00', '-08:00', '-03:30', '+00:00', '+01:00', '+05:45', '+09:00', '+14:00'];
	$dates   = ['far-past' => '1999-12-31T23:59:59+00:00', 'far-future' => '2999-01-01T00:00:00-08:00', 'year-10000' => '10000-01-01T00:00:00+00:00'];

	foreach ([-90000, -54001, -54000, -50400, -43200, -3600, -1, 0, 1, 3600, 43200, 50400, 54000, 54001, 90000] as $shift) {
		foreach ($offsets as $offset) {
			$zone                          = new DateTimeZone($offset);
			$dates[$shift . '@' . $offset] = (new DateTimeImmutable('@' . ($moment + $shift)))->setTimezone($zone)->format('c');
		}
	}

	$dir = tcmsTestTempDir('sqlite-condition-clock');
	mkdir($dir, 0755, true);
	$db = new CollectionDatabase($dir . '/clock.sqlite', $this->layout);
	foreach ($dates as $id => $date) {
		$db->upsert(['id' => (string)$id, 'date' => $date]);
	}

	$expected = [];
	foreach ($dates as $id => $date) {
		$time = strtotime($date);
		if ($time !== false && match ($op) {
			'<'  => $time < $moment,
			'<=' => $time <= $moment,
			'>'  => $time > $moment,
			'>=' => $time >= $moment,
		}) {
			$expected[] = (string)$id;
		}
	}
	sort($expected, SORT_STRING);

	$found = array_column($db->find(RowQuery::all()->whereCondition(Condition::time('date', $op, $moment)))->rows, 'id');
	$db->close();
	exec('/bin/rm -rf ' . escapeshellarg($dir));

	expect($found)->toBe($expected)->and(count($expected))->toBeGreaterThan(40);
})->with(['<', '<=', '>', '>=']);

it('reads text that is not a stored date exactly as the filter reads it', function (string $op): void {
	// A property that was text and is now a date keeps its old values
	// until each object is saved again. The filter reads them with
	// strtotime(), and so must the query.
	$moment = strtotime('2026-11-27T18:00:00+00:00');
	$texts  = [
		'no-t'       => '2026-11-27 10:00:00',
		'words'      => 'March 1, 2024',
		'slashes'    => '11/27/2026',
		'25-letters' => 'see you later, alligator!',
		'25-no-t'    => '2026-11-27 23:00:00+00:00',
		't-in-place' => 'abcdefghijTklmnopqrstuvwx',
		'zulu'       => '2026-11-27T17:59:59Z',
		'fraction'   => '2026-11-27T18:00:00.500+00:00',
		'bare-date'  => '2026-11-28',
		'tomorrow'   => 'tomorrow',
		'nonsense'   => 'not a date',
		'blank'      => '',
	];

	$dir = tcmsTestTempDir('sqlite-condition-text');
	mkdir($dir, 0755, true);
	$db = new CollectionDatabase($dir . '/text.sqlite', $this->layout);
	foreach ($texts as $id => $text) {
		$db->upsert(['id' => $id, 'date' => $text]);
	}

	$expected = [];
	foreach ($texts as $id => $text) {
		$time = strtotime($text);
		if ($time !== false && match ($op) {
			'<'  => $time < $moment,
			'<=' => $time <= $moment,
			'>'  => $time > $moment,
			'>=' => $time >= $moment,
		}) {
			$expected[] = $id;
		}
	}
	sort($expected, SORT_STRING);

	$found = array_column($db->find(RowQuery::all()->whereCondition(Condition::time('date', $op, $moment)))->rows, 'id');
	$db->close();
	exec('/bin/rm -rf ' . escapeshellarg($dir));

	expect($found)->toBe($expected);
})->with(['<', '<=', '>', '>=']);
