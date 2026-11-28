<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Utilities\CollectionSorter;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabase;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\Condition;
use TotalCMS\Domain\Storage\Sqlite\Connection;
use TotalCMS\Domain\Storage\Sqlite\InconsistentOrderException;
use TotalCMS\Domain\Storage\Sqlite\OrderProbe;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/*
 * How a page is found cheaply: a PHP row test runs once per row, a total
 * that is already known is not counted again, and the first sort is left to
 * the column's index wherever that gives the very same order.
 */

beforeEach(function (): void {
	$this->dir = tcmsTestTempDir('sqlite-finding');
	mkdir($this->dir, 0755, true);

	$this->layout = new TableLayout(
		[
			'title'  => ColumnKind::Text,
			'date'   => ColumnKind::Text,
			'note'   => ColumnKind::Text,
			'price'  => ColumnKind::Real,
			'draft'  => ColumnKind::Bool,
			'tags'   => ColumnKind::Json,
		],
		['id', 'title', 'date', 'note', 'price', 'draft', 'tags'],
		['title', 'date', 'price', 'draft'],
		dates: ['date'],
	);

	$this->open = function (array $rows): CollectionDatabase {
		static $n = 0;
		$db       = new CollectionDatabase($this->dir . '/finding' . ++$n . '.sqlite', $this->layout);
		foreach ($rows as $row) {
			$db->upsert($row);
		}

		return $db;
	};

	/** Rows p01… with the given values of one column, and the same of everything else. */
	$this->column = fn (string $column, array $values): array => array_map(
		static fn (int $index, mixed $value): array => ['id' => sprintf('p%02d', $index + 1), 'title' => 'same', 'draft' => false, $column => $value],
		array_keys($values),
		$values,
	);

	$this->ids = static fn (CollectionDatabase $db, RowQuery $query): array => array_column($db->find($query)->rows, 'id');
});

afterEach(function (): void {
	exec('/bin/rm -rf ' . escapeshellarg($this->dir));
});

describe('a PHP row test on a page', function (): void {
	beforeEach(function (): void {
		$this->db = ($this->open)(($this->column)('note', ['a1', 'b', 'a2', 'c', 'a3', 'a4', 'd', 'a5']));
	});

	it('runs once for each row, not once for the page and again for the count', function (): void {
		$calls  = 0;
		$result = $this->db->find(RowQuery::all()->matching(['note'], function (array $record) use (&$calls): bool {
			++$calls;

			return str_starts_with((string)$record['note'], 'a');
		})->limit(2, 1));

		expect($calls)->toBe(8);
		expect(array_column($result->rows, 'id'))->toBe(['p03', 'p05'])->and($result->total)->toBe(5);
	});

	it('returns the page in the order of the query, with every listed column', function (): void {
		$query  = RowQuery::all()->matching(['note'], fn (array $record): bool => $record['note'] !== 'b')->orderBy('note', desc: true)->limit(3, 1);
		$result = $this->db->find($query);

		expect(array_column($result->rows, 'note'))->toBe(['c', 'a5', 'a4'])->and($result->total)->toBe(7);
		expect(array_keys($result->rows[0]))->toBe($this->layout->listed);
	});

	it('returns nothing, and the total, for a page past the end', function (): void {
		$result = $this->db->find(RowQuery::all()->matching(['note'], fn (): bool => true)->limit(5, 50));

		expect($result->rows)->toBe([])->and($result->total)->toBe(8);
	});

	it('fetches a page of many rows in several statements', function (): void {
		$db = ($this->open)(($this->column)('note', array_map(static fn (int $n): string => 'n' . $n, range(1, 1300))));

		$result = $db->find(RowQuery::all()->matching(['note'], fn (): bool => true)->limit(1200, 50));

		// Ids are text: p1000 comes before p11.
		$ids = array_map(static fn (int $n): string => sprintf('p%02d', $n), range(1, 1300));
		sort($ids, SORT_STRING);

		expect($result->total)->toBe(1300);
		expect(array_column($result->rows, 'id'))->toBe(array_slice($ids, 50, 1200));
	});
});

describe('a total that is already known', function (): void {
	it('is given back and not counted', function (): void {
		$db = ($this->open)(($this->column)('note', ['a', 'b', 'c']));

		$result = $db->find(RowQuery::all()->limit(2, total: 99));

		expect($result->rows)->toHaveCount(2)->and($result->total)->toBe(99);
	});

	it('lets a row test stop at the end of the page', function (): void {
		$db    = ($this->open)(($this->column)('note', array_map(static fn (int $n): string => 'n' . $n, range(1, 200))));
		$calls = 0;

		$result = $db->find(RowQuery::all()->matching(['note'], function () use (&$calls): bool {
			++$calls;

			return true;
		})->limit(5, total: 200));

		expect($result->rows)->toHaveCount(5)->and($result->total)->toBe(200);
		expect($calls)->toBeLessThan(200);
	});

	it('is carried by the page, whatever is added to the query afterwards', function (): void {
		$db = ($this->open)(($this->column)('note', ['a', 'b', 'c']));

		expect($db->find(RowQuery::all()->limit(2, total: 99)->whereCondition(Condition::all()))->total)->toBe(99);
		expect($db->find(RowQuery::all())->total)->toBe(3);
	});
});

describe('the first sort', function (): void {
	it('gives the order CollectionSorter gives, whatever is empty', function (string $column, array $values, bool $desc): void {
		$db    = ($this->open)(($this->column)($column, $values));
		$rules = [['property' => $column, 'reverse' => $desc]];

		$sql = ($this->ids)($db, RowQuery::all()->orderBy($column, $desc, emptyLast: true));
		$php = array_column((new CollectionSorter($db->listed()))->sortByRules($rules), 'id');

		expect($sql)->toBe($php);

		// And a page of it, which is where the index is walked.
		expect(($this->ids)($db, RowQuery::all()->orderBy($column, $desc, emptyLast: true)->limit(3, 2)))->toBe(array_slice($php, 2, 3));
	})->with([
		'dates, none empty'      => ['date', ['2026-01-02T00:00:00+00:00', '2025-01-02T00:00:00+00:00', '2027-01-02T00:00:00+00:00', '2026-01-02T00:00:00+00:00', '2024-06-01T00:00:00+00:00', '2026-03-01T00:00:00+00:00']],
		'dates, some blank'      => ['date', ['2026-01-02T00:00:00+00:00', '', '2027-01-02T00:00:00+00:00', '', '2024-06-01T00:00:00+00:00', '2026-03-01T00:00:00+00:00']],
		'dates, some missing'    => ['date', ['2026-01-02T00:00:00+00:00', null, '2027-01-02T00:00:00+00:00', null, '2024-06-01T00:00:00+00:00', '2026-03-01T00:00:00+00:00']],
		'dates, blank and missing' => ['date', [null, '2026-01-02T00:00:00+00:00', '', '2027-01-02T00:00:00+00:00', null, '', '2024-06-01T00:00:00+00:00']],
		'prices, none empty'     => ['price', [5.0, 1.5, 99.0, 5.0, 0.0, 12.0]],
		'prices, some missing'   => ['price', [5.0, null, 99.0, 5.0, null, 0.0]],
		'booleans, some missing' => ['draft', [true, null, false, true, null, false]],
	])->with(['ascending' => false, 'descending' => true]);

	it('gives the order PHP gives for text, with and without numbers in it', function (array $titles, bool $desc): void {
		$db    = ($this->open)(($this->column)('title', $titles));
		$rules = [['property' => 'title', 'reverse' => $desc]];

		$sql = ($this->ids)($db, RowQuery::all()->orderBy('title', $desc, 'php', emptyLast: true));
		$php = array_column((new CollectionSorter($db->listed()))->sortByRules($rules), 'id');

		expect($sql)->toBe($php);
	})->with([
		'words'                 => [['pear', 'Apple', 'apple', 'Zebra', 'éclair', 'mango']],
		'words and one number'  => [['pear', '10', 'apple', 'Zebra', 'éclair', 'mango']],
		'numbers'               => [['9', '10', '100', '007', '1.5', '-2']],
		'numbers, padded'       => [[' 9', '10 ', "\t100", '+7', '.5', 'apple']],
		'words and empties'     => [['pear', '', 'apple', null, 'Zebra', '']],
	])->with(['ascending' => false, 'descending' => true]);
});

describe('whether the index gives the same order', function (): void {
	beforeEach(function (): void {
		$this->plain = function (array $rows, string $column, bool $desc, string $compare = 'native', bool $emptyLast = true): bool {
			$db = ($this->open)($rows);

			return (new OrderProbe($db->connection(), $this->layout))->isPlain(['column' => $column, 'desc' => $desc, 'compare' => $compare, 'emptyLast' => $emptyLast]);
		};
		$this->dates = ['2026-01-02T00:00:00+00:00', '2025-01-02T00:00:00+00:00'];
	});

	it('does for a column with nothing empty, in both directions', function (): void {
		expect(($this->plain)(($this->column)('date', $this->dates), 'date', true))->toBeTrue();
		expect(($this->plain)(($this->column)('date', $this->dates), 'date', false))->toBeTrue();
	});

	it('does downwards when the empty rows are all blank, or all missing: they come last by themselves', function (): void {
		expect(($this->plain)(($this->column)('date', [...$this->dates, '']), 'date', true))->toBeTrue();
		expect(($this->plain)(($this->column)('date', [...$this->dates, null]), 'date', true))->toBeTrue();
	});

	it('does not downwards when some are blank and some missing: the two would not mix by id', function (): void {
		expect(($this->plain)(($this->column)('date', [...$this->dates, '', null]), 'date', true))->toBeFalse();
	});

	it('does not upwards when anything is empty: it would come first', function (): void {
		expect(($this->plain)(($this->column)('date', [...$this->dates, '']), 'date', false))->toBeFalse();
		expect(($this->plain)(($this->column)('date', [...$this->dates, null]), 'date', false))->toBeFalse();
	});

	it('does for numbers downwards whatever is missing, and upwards when nothing is', function (): void {
		expect(($this->plain)(($this->column)('price', [1.0, null]), 'price', true))->toBeTrue();
		expect(($this->plain)(($this->column)('price', [1.0, null]), 'price', false))->toBeFalse();
		expect(($this->plain)(($this->column)('price', [1.0, 2.0]), 'price', false))->toBeTrue();
	});

	it('does for text compared as PHP compares it, unless two values are numbers', function (): void {
		expect(($this->plain)(($this->column)('title', ['pear', 'apple']), 'title', false, 'php'))->toBeTrue();
		expect(($this->plain)(($this->column)('title', ['pear', '10']), 'title', false, 'php'))->toBeTrue();
		// Titles that start with a number are not numbers.
		expect(($this->plain)(($this->column)('title', ['10 tips', '5 ways', '2026 in review']), 'title', false, 'php'))->toBeTrue();
		expect(($this->plain)(($this->column)('title', ['9', '10']), 'title', false, 'php'))->toBeFalse();
		expect(($this->plain)(($this->column)('title', [' 9', '+10']), 'title', false, 'php'))->toBeFalse();
		expect(($this->plain)(($this->column)('title', ['.5', "\t1"]), 'title', true, 'php'))->toBeFalse();
	});

	it('says how text is ordered: by bytes, as numbers, or in no order at all', function (array $titles, string $order): void {
		$db = ($this->open)(($this->column)('title', $titles));

		expect((new OrderProbe($db->connection(), $this->layout))->textOrder('title'))->toBe($order);
	})->with([
		'words'                          => [['pear', 'Apple', 'éclair'], OrderProbe::BYTES],
		'one number among words'         => [['pear', '10', 'apple'], OrderProbe::BYTES],
		'number-leading words'           => [['10 tips', '5 ways', '9a'], OrderProbe::BYTES],
		'one number, number-like words'  => [['10', '10.1.1', '2.5.1', '21A'], OrderProbe::BYTES],
		'numbers'                        => [['9', '10', '1e3', ' 7', '-2', '.5'], OrderProbe::NUMBERS],
		'numbers and words'              => [['9', '10', 'pear', 'Apple'], OrderProbe::NUMBERS],
		'numbers and number-like words'  => [['9', '10', '5x'], OrderProbe::NONE],
		'versions'                       => [['1.0', '2.5', '10.1', '10.1.1'], OrderProbe::NONE],
		'house numbers'                  => [['12', '12A', '7'], OrderProbe::NONE],
		'numbers and a sign'             => [['12', '7', '-'], OrderProbe::NONE],
	]);

	it('never does for a natural order, or a column with no index', function (): void {
		expect(($this->plain)(($this->column)('title', ['pear', 'apple']), 'title', false, 'natural'))->toBeFalse();
		expect(($this->plain)(($this->column)('note', ['pear', 'apple']), 'note', false))->toBeFalse();
	});

	it('does for the id, which is never empty', function (): void {
		expect(($this->plain)(($this->column)('note', ['a', 'b']), 'id', true))->toBeTrue();
	});
});

it('can keep a boolean test from choosing the index', function (): void {
	// An index on a column of two values finds half the table: SQLite takes
	// it all the same, and then sorts what it found instead of walking the
	// index of the sort.
	[$sql]   = Condition::compare('draft', '=', false)->toSql($this->layout, indexBooleans: false);
	[$plain] = Condition::compare('draft', '=', false)->toSql($this->layout);
	[$text]  = Condition::compare('title', '=', 'x')->toSql($this->layout, indexBooleans: false);

	expect($sql)->toStartWith('+')->and($plain)->not->toStartWith('+')->and($text)->not->toStartWith('+');
	expect(Condition::not('draft', Condition::compare('draft', '=', true))->toSql($this->layout, indexBooleans: false)[0])->toContain('+');

	$db = ($this->open)(($this->column)('draft', [true, false, null, false]));
	expect(($this->ids)($db, RowQuery::all()->where('draft', false)->orderBy('date', true, emptyLast: true)->limit(10)))->toBe(['p02', 'p04']);
});

it('reads the page by walking the index of the first sort', function (): void {
	// Three hundred rows, all of them matches. A query that sorted its
	// matches would have to test every row before it could return twenty;
	// one that walks the date index tests rows only until the page is full.
	$db    = ($this->open)(($this->column)('date', array_map(static fn (int $n): string => sprintf('2026-01-%02dT00:00:00+00:00', ($n % 28) + 1), range(1, 300))));
	$calls = 0;
	$query = RowQuery::all()
		->where('draft', false)
		->matching(['title'], function () use (&$calls): bool {
			++$calls;

			return true;
		})
		->orderBy('date', true, emptyLast: true)
		->limit(20, total: 300);

	$result = $db->find($query);

	expect($result->rows)->toHaveCount(20)->and($result->rows[0]['date'])->toBe('2026-01-28T00:00:00+00:00');
	expect($calls)->toBeLessThan(100);
});

it('walks the index of the sort only when matches are common enough to fill the page soon', function (int $total, int $limit, int $offset, bool $walk): void {
	// Walking the index reads rows in sorted order until the page is full.
	// With few matches that is most of the table, one row at a time, where
	// reading the table through and sorting the few is quicker.
	expect(OrderProbe::worthWalking($total, $limit, $offset))->toBe($walk);
})->with([
	'half the table matches'    => [24938, 20, 60, true],
	'a tenth, first page'       => [4993, 20, 0, true],
	'a few rows match'          => [100, 20, 60, false],
	'just enough'               => [161, 20, 60, true],
	'just short'                => [160, 20, 60, false],
	'nothing matches'           => [0, 20, 0, false],
	'a deep page of many'       => [50000, 20, 30000, false],
	'a middling page of many'   => [50000, 20, 20000, true],
]);

it('gives the same page whether it walks the index or sorts the matches', function (int $total): void {
	$db    = ($this->open)(($this->column)('date', array_map(static fn (int $n): string => sprintf('2026-%02d-%02dT00:00:00+00:00', ($n % 12) + 1, ($n % 28) + 1), range(1, 120))));
	$query = RowQuery::all()->matching(['id'], static fn (array $record): bool => (int)substr((string)$record['id'], 1) % 10 === 0)->orderBy('date', true, emptyLast: true);
	$all   = array_column($db->find($query)->rows, 'id');

	// A known total of 12 is too few to walk for; 1,000 is plenty.
	expect(array_column($db->find($query->limit(5, 3, total: $total))->rows, 'id'))->toBe(array_slice($all, 3, 5));
})->with([12, 1000]);

it('refuses to order text that PHP itself has no order for', function (): void {
	// 5x < 9 and 9 < 10 as PHP compares them, and yet 10 < 5x. Any two sorts
	// of such values may differ, so pages made one at a time would not add
	// up to one list: the caller has to sort the whole of it once.
	$db = ($this->open)(($this->column)('title', ['1.0', '2.5', '10.0', '10.1', '10.1.1', '2.5.1', '3.0', '9.4', '11.2', '12.0', '3.0.1', '9.4.2']));

	expect(fn () => $db->find(RowQuery::all()->orderBy('title', compare: 'php', emptyLast: true)->limit(4)))->toThrow(InconsistentOrderException::class);
	expect(fn () => $db->find(RowQuery::all()->orderBy('title', compare: 'php')))->toThrow(InconsistentOrderException::class);
	expect(fn () => $db->find(RowQuery::all()->orderBy('date', true)->orderBy('title', compare: 'php')->limit(4)))->toThrow(InconsistentOrderException::class);

	// By bytes, or naturally, it has an order.
	expect($db->find(RowQuery::all()->orderBy('title')->limit(4))->rows)->toHaveCount(4);
	expect(array_column($db->find(RowQuery::all()->orderBy('title', compare: 'natural')->limit(3))->rows, 'title'))->toBe(['1.0', '2.5', '2.5.1']);
});

it('pages through numbers kept as text without losing or repeating a row', function (bool $desc): void {
	$titles = array_map(static fn (int $n): string => (string)(($n * 37) % 101), range(1, 60));
	$db     = ($this->open)(($this->column)('title', $titles));
	$query  = RowQuery::all()->orderBy('title', $desc, 'php', emptyLast: true);
	$all    = array_column($db->find($query)->rows, 'id');
	$php    = array_column((new CollectionSorter($db->listed()))->sortByRules([['property' => 'title', 'reverse' => $desc]]), 'id');

	$paged = [];
	foreach (range(0, 5) as $page) {
		$paged = [...$paged, ...array_column($db->find($query->limit(10, $page * 10))->rows, 'id')];
	}

	expect($all)->toBe($php)->and($paged)->toBe($php);
})->with(['ascending' => false, 'descending' => true]);
