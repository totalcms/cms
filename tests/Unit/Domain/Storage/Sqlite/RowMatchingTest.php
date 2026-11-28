<?php

declare(strict_types=1);

use TotalCMS\Domain\Storage\Sqlite\CollectionDatabase;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/*
 * PHP inside the query: SQLite calls back for a row test and for the order
 * of text, so the filter and sort code that already exists decides which
 * rows match and how they are ordered, and only the page is read.
 */

beforeEach(function (): void {
	$this->dir = tcmsTestTempDir('sqlite-matching');
	mkdir($this->dir, 0755, true);

	$this->layout = new TableLayout(
		[
			'title'  => ColumnKind::Text,
			'status' => ColumnKind::Text,
			'draft'  => ColumnKind::Bool,
			'tags'   => ColumnKind::Json,
			'price'  => ColumnKind::Number,
			'secret' => ColumnKind::Text,
		],
		['id', 'title', 'status', 'draft', 'tags', 'price'],
		['title'],
		['secret'],
	);

	$this->db = new CollectionDatabase($this->dir . '/matching.sqlite', $this->layout);

	/** Replace the table's rows with one row per title, ids a, b, c… */
	$this->titled = function (array $titles): void {
		foreach ($this->db->ids() as $id) {
			$this->db->delete($id);
		}
		foreach (array_values($titles) as $index => $title) {
			$this->db->upsert(['id' => chr(97 + $index), 'title' => $title, 'status' => 'same']);
		}
	};

	$this->titles = fn (RowQuery $query): array => array_column($this->db->find($query)->rows, 'title');
	$this->ids    = fn (RowQuery $query): array => array_column($this->db->find($query)->rows, 'id');

	foreach ([
		['id' => 'a', 'title' => 'alpha', 'status' => 'same', 'draft' => false, 'tags' => ['x', 'y'], 'price' => null, 'secret' => 's'],
		['id' => 'b', 'title' => 'beta', 'status' => 'same', 'draft' => true, 'tags' => [], 'price' => 5],
		['id' => 'c', 'title' => 'gamma', 'status' => 'same', 'draft' => null, 'tags' => null, 'price' => 2.5],
		['id' => 'd', 'title' => 'row', 'status' => 'same', 'draft' => false, 'tags' => ['z'], 'price' => 0],
	] as $row) {
		$this->db->upsert($row);
	}
});

afterEach(function (): void {
	$this->db->close();
	exec('/bin/rm -rf ' . escapeshellarg($this->dir));
});

it('hands the predicate the named columns, decoded', function (): void {
	$seen = [];
	$this->db->find(RowQuery::all()->matching(['draft', 'tags', 'price'], function (array $record) use (&$seen): bool {
		$seen[] = $record;

		return true;
	}));

	expect($seen[0])->toBe(['draft' => false, 'tags' => ['x', 'y'], 'price' => null]);
	expect($seen[2])->toBe(['draft' => null, 'tags' => null, 'price' => 2.5]);
});

it('keeps the rows the predicate accepts, and counts them past the limit', function (): void {
	$result = $this->db->find(RowQuery::all()->matching(['title'], fn (array $record): bool => str_contains((string)$record['title'], 'a'))->limit(1));

	expect($result->rows)->toHaveCount(1)->and($result->total)->toBe(3);
	expect($result->rows[0]['id'])->toBe('a');
});

it('applies a predicate together with plain conditions and other predicates', function (): void {
	$query = RowQuery::all()
		->where('draft', false)
		->matching(['title'], fn (array $record): bool => $record['title'] !== 'alpha')
		->matching(['price'], fn (array $record): bool => $record['price'] === 0);

	expect(($this->ids)($query))->toBe(['d']);
});

it('orders text as PHP compares it', function (): void {
	($this->titled)(['100', '9', '10']);

	expect(($this->titles)(RowQuery::all()->orderBy('title', compare: 'php')))->toBe(['9', '10', '100']);
	expect(($this->titles)(RowQuery::all()->orderBy('title', desc: true, compare: 'php')))->toBe(['100', '10', '9']);
	expect(($this->titles)(RowQuery::all()->orderBy('title')))->toBe(['10', '100', '9']);
});

it('orders naturally and without case', function (): void {
	($this->titled)(['img12', 'IMG10', 'img2']);

	expect(($this->titles)(RowQuery::all()->orderBy('title', compare: 'natural')))->toBe(['img2', 'IMG10', 'img12']);
});

it('puts empty and null values last in both directions', function (): void {
	($this->titled)(['b', '', null, 'a']);

	// '' before null: the two are equally empty, and the id breaks the tie.
	expect(($this->titles)(RowQuery::all()->orderBy('title', emptyLast: true)))->toBe(['a', 'b', '', null]);
	expect(($this->titles)(RowQuery::all()->orderBy('title', desc: true, emptyLast: true)))->toBe(['b', 'a', '', null]);
	expect(($this->titles)(RowQuery::all()->orderBy('title', compare: 'php', emptyLast: true)))->toBe(['a', 'b', '', null]);
});

it('puts a missing number last, and a zero where it belongs', function (): void {
	expect(($this->ids)(RowQuery::all()->orderBy('price', emptyLast: true)))->toBe(['d', 'c', 'b', 'a']);
	expect(($this->ids)(RowQuery::all()->orderBy('price', desc: true, emptyLast: true)))->toBe(['b', 'c', 'd', 'a']);
});

it('breaks ties by id', function (): void {
	expect(($this->ids)(RowQuery::all()->orderBy('status', compare: 'php', emptyLast: true)))->toBe(['a', 'b', 'c', 'd']);
	expect(($this->ids)(RowQuery::all()->orderBy('status', desc: true)))->toBe(['a', 'b', 'c', 'd']);
});

it('rethrows what the predicate threw, and works again afterwards', function (): void {
	expect(fn () => $this->db->find(RowQuery::all()->matching(['title'], fn () => throw new RuntimeException('bad rule'))))
		->toThrow(RuntimeException::class, 'bad rule');
	expect(fn () => $this->db->find(RowQuery::all()->matching(['title'], fn () => throw new RuntimeException('bad rule'))->limit(2)))
		->toThrow(RuntimeException::class, 'bad rule');

	expect($this->db->find(RowQuery::all())->total)->toBe(4);
	expect($this->db->find(RowQuery::all()->matching(['title'], fn (): bool => true))->total)->toBe(4);
});

it('stops asking the predicate once it has thrown', function (): void {
	$calls = 0;

	try {
		$this->db->find(RowQuery::all()->matching(['title'], function () use (&$calls): bool {
			++$calls;

			throw new RuntimeException('bad rule');
		}));
	} catch (RuntimeException) {
	}

	expect($calls)->toBe(1);
});

it('refuses more than 99 columns for the predicate', function (): void {
	RowQuery::all()->matching(array_map(static fn (int $n): string => 'c' . $n, range(1, 100)), fn (): bool => true);
})->throws(LengthException::class);

it('never hands a predicate a password, or a column the layout does not have', function (string $column): void {
	expect(fn () => $this->db->find(RowQuery::all()->matching([$column], fn (): bool => true)))->toThrow(InvalidArgumentException::class);
})->with(['secret', 'nope']);

it('refuses to order anything but text by a PHP comparison', function (string $compare): void {
	expect(fn () => $this->db->find(RowQuery::all()->orderBy('price', compare: $compare)))->toThrow(InvalidArgumentException::class);
})->with(['php', 'natural']);

it('refuses a comparison it does not know', function (): void {
	RowQuery::all()->orderBy('title', compare: 'fuzzy');
})->throws(InvalidArgumentException::class);
