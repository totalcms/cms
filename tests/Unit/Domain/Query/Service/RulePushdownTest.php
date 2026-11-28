<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Utilities\CollectionRefiner;
use TotalCMS\Domain\Query\Service\RulePushdown;
use TotalCMS\Domain\Storage\Sqlite\CollectionDatabase;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/*
 * filterCollection rules, split in two: the few written as plain SQL (a
 * boolean, the publish-date operators, an exact text match), and the rest,
 * which CollectionRefiner answers row by row from inside the query.
 */

beforeEach(function (): void {
	$this->layout = new TableLayout(
		[
			'title'    => ColumnKind::Text,
			'draft'    => ColumnKind::Bool,
			'date'     => ColumnKind::Text,
			'price'    => ColumnKind::Number,
			'tags'     => ColumnKind::Json,
			'seo'      => ColumnKind::Json,
			'password' => ColumnKind::Text,
		],
		['id', 'title', 'draft', 'date', 'price', 'tags', 'seo'],
		['title', 'draft', 'date', 'price'],
		['password'],
		dates: ['date'],
	);
});

it('writes these rules as plain SQL', function (array $rule): void {
	$plan = RulePushdown::plan($this->layout, [$rule]);

	expect($plan->conditions)->toHaveCount(1)->and($plan->rest)->toBe([])->and($plan->columns)->toBe([]);
})->with([
	'isfalse'              => [['property' => 'draft', 'operator' => 'isfalse']],
	'istrue'               => [['property' => 'draft', 'operator' => 'istrue']],
	'not-istrue'           => [['property' => 'draft', 'operator' => 'not-istrue']],
	'bool equal false'     => [['property' => 'draft', 'operator' => 'equal', 'value' => false]],
	'bool not-equal 1'     => [['property' => 'draft', 'operator' => 'not-equal', 'value' => '1']],
	'past'                 => [['property' => 'date', 'operator' => 'past']],
	'not-future'           => [['property' => 'date', 'operator' => 'not-future']],
	'pastToday'            => [['property' => 'date', 'operator' => 'pastToday']],
	'futureToday'          => [['property' => 'date', 'operator' => 'futureToday']],
	'today'                => [['property' => 'date', 'operator' => 'today']],
	'after'                => [['property' => 'date', 'operator' => 'after', 'value' => '2026-01-01']],
	'before, no such date' => [['property' => 'date', 'operator' => 'before', 'value' => 'not a date']],
	'text equal'           => [['property' => 'title', 'operator' => 'equal', 'value' => 'Hello']],
	'text not-equal'       => [['property' => 'title', 'operator' => 'not-equal', 'value' => 'Hello']],
	'date equal'           => [['property' => 'date', 'operator' => 'equal', 'value' => '2026-11-27T10:00:00-08:00']],
	'id, no operator'      => [['property' => 'id', 'value' => 'post-1']],
]);

it('leaves these rules to the callback', function (array $rule): void {
	$plan = RulePushdown::plan($this->layout, [$rule]);

	expect($plan->conditions)->toBe([])->and($plan->rest)->toBe([$rule]);
})->with([
	'numeric text'         => [['property' => 'title', 'operator' => 'equal', 'value' => '10']],             // PHP compares loosely
	'padded number'        => [['property' => 'title', 'operator' => 'equal', 'value' => ' 10']],
	'negated by value'     => [['property' => 'title', 'operator' => 'equal', 'value' => '!Hello']],
	'empty value'          => [['property' => 'title', 'operator' => 'equal', 'value' => '']],               // PHP ignores the rule
	'no value'             => [['property' => 'title', 'operator' => 'equal']],
	'case insensitive'     => [['property' => 'title', 'operator' => 'containsCaseInsensitive', 'value' => 'é']],
	'regex'                => [['property' => 'title', 'operator' => 'like', 'value' => '^a']],
	'list of values'       => [['property' => 'title', 'value' => ['a', 'b']]],
	'list property'        => [['property' => 'tags', 'operator' => 'contains', 'value' => 'news']],
	'list equal'           => [['property' => 'tags', 'operator' => 'equal', 'value' => 'news']],
	'nested'               => [['property' => 'seo.title', 'operator' => 'equal', 'value' => 'x']],
	'between'              => [['property' => 'price', 'operator' => 'between', 'value' => '1,5']],
	'number equal'         => [['property' => 'price', 'operator' => 'equal', 'value' => 'abc']],
	'bool equal a word'    => [['property' => 'draft', 'operator' => 'equal', 'value' => 'true']],
	'bool negated value'   => [['property' => 'draft', 'operator' => 'istrue', 'value' => '!x']],
	'date op on text'      => [['property' => 'title', 'operator' => 'past']],
	'date negated value'   => [['property' => 'date', 'operator' => 'past', 'value' => '!x']],
	'after, empty'         => [['property' => 'date', 'operator' => 'after', 'value' => '']],
	'thisYear'             => [['property' => 'date', 'operator' => 'thisYear']],
	'not twice'            => [['property' => 'date', 'operator' => 'not-not-past']],
	'unknown operator'     => [['property' => 'title', 'operator' => 'sortof', 'value' => 'x']],
	'unknown property'     => [['property' => 'nope', 'operator' => 'equal', 'value' => 'x']],
	'password'             => [['property' => 'password', 'operator' => 'starts', 'value' => '$2y']],
	'no property'          => [['operator' => 'equal', 'value' => 'x']],
]);

it('gives the callback only the listed columns its rules read', function (): void {
	$plan = RulePushdown::plan($this->layout, [
		['property' => 'seo.title', 'operator' => 'equal', 'value' => 'x'],
		['property' => 'password', 'operator' => 'starts', 'value' => '$'],
		['property' => 'tags', 'operator' => 'contains', 'value' => 'a'],
		['property' => 'seo.description', 'operator' => 'isnotempty'],
		['property' => 'draft', 'operator' => 'isfalse'],
	]);

	expect($plan->columns)->toBe(['seo', 'tags'])->and($plan->conditions)->toHaveCount(1)->and($plan->fits())->toBeTrue();
});

it('does not fit when the callback would read more columns than SQLite passes', function (): void {
	$columns = [];
	$rules   = [];
	foreach (range(1, CollectionDatabase::MAX_MATCH_COLUMNS + 1) as $n) {
		$columns['p' . $n] = ColumnKind::Json;
		$rules[]           = ['property' => 'p' . $n, 'operator' => 'isnotempty'];
	}

	expect(RulePushdown::plan(new TableLayout($columns, ['id', ...array_keys($columns)], []), $rules)->fits())->toBeFalse();
});

it('answers one record as filter() answers a collection of one', function (): void {
	expect(CollectionRefiner::matchesRecord(['tags' => ['news', 'php']], [['property' => 'tags', 'operator' => 'contains', 'value' => 'new']]))->toBeTrue();
	expect(CollectionRefiner::matchesRecord([], [['property' => 'title', 'operator' => 'not-equal', 'value' => 'x']]))->toBeFalse();
	expect(CollectionRefiner::matchesRecord([], []))->toBeTrue();
	expect(CollectionRefiner::matchesRecord(['draft' => false], [['property' => 'draft', 'operator' => 'equal', 'value' => false]]))->toBeTrue();
});

it('renders a rule value as the filter does', function (): void {
	expect(CollectionRefiner::ruleValue(false))->toBe('0')->and(CollectionRefiner::ruleValue(true))->toBe('1')->and(CollectionRefiner::ruleValue(12))->toBe('12');
});

it('gives the same rows from the query as from the filter', function (array $rules): void {
	$dir = tcmsTestTempDir('rule-pushdown');
	mkdir($dir, 0755, true);
	$db = new CollectionDatabase($dir . '/rules.sqlite', $this->layout);

	$rows = [
		['id' => 'a', 'title' => 'Hello', 'draft' => false, 'date' => '2020-01-01T10:00:00-08:00', 'price' => 3, 'tags' => ['news'], 'seo' => ['title' => 'x']],
		['id' => 'b', 'title' => 'World', 'draft' => true, 'date' => '2999-01-01T10:00:00+01:00', 'price' => 10, 'tags' => [], 'seo' => []],
		['id' => 'c', 'title' => '10', 'draft' => null, 'date' => '', 'price' => null, 'tags' => null, 'seo' => null],
		['id' => 'd', 'title' => '', 'draft' => false, 'date' => date('c'), 'price' => 0, 'tags' => ['old', 'news'], 'seo' => ['title' => '']],
		['id' => 'e', 'title' => null, 'draft' => true, 'date' => null, 'price' => 1.5, 'tags' => ['x'], 'seo' => ['title' => 'y']],
	];
	foreach ($rows as $row) {
		$db->upsert($row);
	}

	$plan = RulePushdown::plan($this->layout, $rules);
	$sql  = array_column($db->find($plan->apply(RowQuery::all()))->rows, 'id');
	$php  = array_column((new CollectionRefiner($db->listed()))->filter($rules), 'id');
	$db->close();
	exec('/bin/rm -rf ' . escapeshellarg($dir));

	expect($sql)->toBe($php);
})->with([
	'isfalse'            => [[['property' => 'draft', 'operator' => 'isfalse']]],
	'not-isfalse'        => [[['property' => 'draft', 'operator' => 'not-isfalse']]],
	'equal true'         => [[['property' => 'draft', 'operator' => 'equal', 'value' => true]]],
	'not-equal 0'        => [[['property' => 'draft', 'operator' => 'not-equal', 'value' => '0']]],
	'past'               => [[['property' => 'date', 'operator' => 'past']]],
	'not-past'           => [[['property' => 'date', 'operator' => 'not-past']]],
	'future'             => [[['property' => 'date', 'operator' => 'future']]],
	'pastToday'          => [[['property' => 'date', 'operator' => 'pastToday']]],
	'futureToday'        => [[['property' => 'date', 'operator' => 'futureToday']]],
	'today'              => [[['property' => 'date', 'operator' => 'today']]],
	'not-today'          => [[['property' => 'date', 'operator' => 'not-today']]],
	'after'              => [[['property' => 'date', 'operator' => 'after', 'value' => '2021-06-01']]],
	'before'             => [[['property' => 'date', 'operator' => 'before', 'value' => '-1 day']]],
	'before nonsense'    => [[['property' => 'date', 'operator' => 'before', 'value' => 'not a date']]],
	'not-after nonsense' => [[['property' => 'date', 'operator' => 'not-after', 'value' => 'not a date']]],
	'title equal'        => [[['property' => 'title', 'operator' => 'equal', 'value' => 'Hello']]],
	'title not-equal'    => [[['property' => 'title', 'operator' => 'not-equal', 'value' => 'Hello']]],
	'title equal 10'     => [[['property' => 'title', 'operator' => 'equal', 'value' => '10.0']]],
	'two plain'          => [[['property' => 'draft', 'operator' => 'isfalse'], ['property' => 'date', 'operator' => 'past']]],
	'plain and callback' => [[['property' => 'draft', 'operator' => 'isfalse'], ['property' => 'tags', 'operator' => 'contains', 'value' => 'news']]],
	'nested'             => [[['property' => 'seo.title', 'operator' => 'equal', 'value' => 'x']]],
	'password'           => [[['property' => 'password', 'operator' => 'starts', 'value' => 's']]],
	'ignored rule'       => [[['property' => 'title', 'operator' => 'equal', 'value' => '']]],
	'no property'        => [[['operator' => 'equal', 'value' => 'x']]],
]);

it('knows when a rule changes the order of the rows it keeps', function (array $rule, bool $reorders): void {
	expect(RulePushdown::plan($this->layout, [$rule])->reorders)->toBe($reorders);
})->with([
	'several values, or'      => [['property' => 'title', 'value' => ['a', 'b']], true],
	'several values, and'     => [['property' => 'title', 'value' => ['a', 'b'], 'logic' => 'and'], false],
	'one value'               => [['property' => 'title', 'value' => ['a']], false],
	'no values'               => [['property' => 'title', 'value' => []], false],
	'a plain value'           => [['property' => 'title', 'value' => 'a'], false],
	'several values, no name' => [['value' => ['a', 'b']], false],
]);

it('puts rows in the order the filter leaves them in', function (): void {
	// "One of these values" keeps the rows of the first value before the
	// rows of the second, whatever order they came in.
	$rules = [['property' => 'title', 'value' => ['World', 'Hello']], ['property' => 'draft', 'operator' => 'isfalse']];
	$rows  = [
		['id' => 'a', 'title' => 'Hello', 'draft' => false],
		['id' => 'b', 'title' => 'World', 'draft' => false],
		['id' => 'c', 'title' => 'Hello', 'draft' => false],
	];

	$plan = RulePushdown::plan($this->layout, $rules);

	expect(array_column($plan->reorder($rows), 'id'))->toBe(['b', 'a', 'c']);
	expect(array_column($plan->reorder($rows), 'id'))->toBe(array_column((new CollectionRefiner($rows))->filter($rules), 'id'));
});
