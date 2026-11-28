<?php

declare(strict_types=1);

use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\DataView\Service\DataViewFetcher;
use TotalCMS\Domain\Index\Data\IndexData;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Index\Service\IndexSearcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Query\Data\QueryResult;
use TotalCMS\Domain\Query\Service\CollectionTables;
use TotalCMS\Domain\Query\Service\TemplateQuery;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\RowResult;
use TotalCMS\Domain\Storage\Sqlite\TableLayoutFactory;
use TotalCMS\Support\Config;

/*
 * cms.collection.query() answered by SQLite gives exactly what it gives when
 * PHP reads the whole listing: the same objects, in the same order, with the
 * same total. Every case here asks one question down both paths.
 */

/** @return array<string,mixed> */
function paritySchema(): array
{
	$ref = 'https://www.totalcms.co/schemas/properties/';

	return [
		'id'         => 'parityrec',
		'type'       => 'object',
		'properties' => [
			'id'       => ['type' => 'string', 'field' => 'id'],
			'title'    => ['type' => 'string', 'field' => 'text'],
			'code'     => ['type' => 'string', 'field' => 'text'],
			'category' => ['type' => 'string', 'field' => 'text'],
			'draft'    => ['type' => 'boolean', 'field' => 'toggle'],
			'date'     => ['$ref' => $ref . 'date.json', 'field' => 'datetime'],
			'price'    => ['type' => 'number', 'field' => 'number'],
			'count'    => ['type' => 'integer', 'field' => 'number'],
			'tags'     => ['$ref' => $ref . 'list.json', 'field' => 'list'],
			'seo'      => ['$ref' => $ref . 'card.json', 'field' => 'card', 'schemaref' => 'https://www.totalcms.co/schemas/seo.json'],
			'notes'    => ['type' => 'string', 'field' => 'textarea'],
			'password' => ['$ref' => $ref . 'password.json', 'field' => 'password'],
		],
		'index' => ['id', 'title', 'code', 'category', 'draft', 'date', 'price', 'count', 'tags', 'seo'],
	];
}

/**
 * Sixty objects, the same every run: titles with accents and an empty one,
 * a text property of numbers only, booleans, dates in the past and the
 * future with two UTC offsets and none at all, whole and decimal prices and
 * none, lists, and a card.
 *
 * @return list<array<string,mixed>>
 */
function parityObjects(): array
{
	$titles = ['Hello', 'World', 'École', 'éclair', 'Apple', 'apple', 'Zebra', 'mango', 'Ångström', 'banana', 'Hello'];
	$tags   = [['news'], ['news', 'php'], [], ['old'], ['old', 'news', 'x'], ['php']];
	$year   = (int)date('Y');

	$objects = [];
	foreach (range(1, 60) as $n) {
		$object = [
			'id'       => 'p' . $n,
			'title'    => $n % 13 === 0 ? '' : $titles[$n % count($titles)],
			'code'     => $n % 11 === 0 ? '' : (string)(($n * 7) % 23),
			'category' => ['a', 'b', 'c'][$n % 3],
			'tags'     => $tags[$n % count($tags)],
			'notes'    => 'note ' . $n,
		];

		if ($n % 3 !== 2) {
			$object['draft'] = $n % 3 === 0;
		}

		$object['date'] = match ($n % 6) {
			0       => sprintf('%d-%02d-%02dT10:00:00-08:00', $year - 2, ($n % 12) + 1, ($n % 27) + 1),
			1       => sprintf('%d-%02d-%02dT19:00:00+01:00', $year + 2, ($n % 12) + 1, ($n % 27) + 1),
			2       => '',
			3       => sprintf('%d-01-%02dT03:00:00+01:00', $year, ($n % 27) + 1),
			4       => date('c', (int)strtotime('today') + 1800),
			default => sprintf('%d-%02d-15T12:00:00-08:00', $year - 1, ($n % 12) + 1),
		};

		if ($n % 5 !== 0) {
			$object['price'] = $n % 4 === 0 ? $n / 8 : (float)($n % 9);
			$object['count'] = $n % 7;
		}
		if ($n % 4 === 1) {
			$object['seo'] = ['title' => $n % 8 === 1 ? 'x' : 'Page ' . $n];
		}

		$objects[] = $object;
	}

	return $objects;
}

/** @return list<array{string, list<array<string,mixed>>}> a name and the filter rules */
function parityFilters(): array
{
	return [
		['none', []],
		['isfalse', [['property' => 'draft', 'operator' => 'isfalse']]],
		['istrue', [['property' => 'draft', 'operator' => 'istrue']]],
		['draft equal false', [['property' => 'draft', 'operator' => 'equal', 'value' => false]]],
		['draft not-equal 1', [['property' => 'draft', 'operator' => 'not-equal', 'value' => '1']]],
		['draft equal true (word)', [['property' => 'draft', 'operator' => 'equal', 'value' => 'true']]],
		['past', [['property' => 'date', 'operator' => 'past']]],
		['not-past', [['property' => 'date', 'operator' => 'not-past']]],
		['not-future', [['property' => 'date', 'operator' => 'not-future']]],
		['pastToday', [['property' => 'date', 'operator' => 'pastToday']]],
		['futureToday', [['property' => 'date', 'operator' => 'futureToday']]],
		['today', [['property' => 'date', 'operator' => 'today']]],
		['after', [['property' => 'date', 'operator' => 'after', 'value' => (date('Y') - 1) . '-06-01']]],
		['before nonsense', [['property' => 'date', 'operator' => 'before', 'value' => 'not a date']]],
		['thisYear', [['property' => 'date', 'operator' => 'thisYear']]],
		['todayMinusDays', [['property' => 'date', 'operator' => 'todayMinusDays', 'value' => 30]]],
		['title equal', [['property' => 'title', 'operator' => 'equal', 'value' => 'Hello']]],
		['title not-equal', [['property' => 'title', 'operator' => 'not-equal', 'value' => 'Hello']]],
		['id', [['property' => 'id', 'value' => 'p7']]],
		['code equal 10', [['property' => 'code', 'operator' => 'equal', 'value' => '10']]],
		['code equal 10.0', [['property' => 'code', 'operator' => 'equal', 'value' => '10.0']]],
		['title equal !Hello', [['property' => 'title', 'operator' => 'equal', 'value' => '!Hello']]],
		['title equal empty', [['property' => 'title', 'operator' => 'equal', 'value' => '']]],
		['case insensitive', [['property' => 'title', 'operator' => 'containsCaseInsensitive', 'value' => 'É']]],
		['like', [['property' => 'title', 'operator' => 'like', 'value' => '^A']]],
		['title one of, or', [['property' => 'title', 'value' => ['World', 'Hello']]]],
		['title one of, and', [['property' => 'title', 'value' => ['Hello', 'World'], 'logic' => 'and']]],
		['title contains one of', [['property' => 'title', 'operator' => 'contains', 'value' => ['an', 'l']]]],
		['tags contains', [['property' => 'tags', 'operator' => 'contains', 'value' => 'news']]],
		['tags hasMin', [['property' => 'tags', 'operator' => 'hasMin', 'value' => 2]]],
		['nested', [['property' => 'seo.title', 'operator' => 'equal', 'value' => 'x']]],
		['between', [['property' => 'price', 'operator' => 'between', 'value' => '1,5']]],
		['title past', [['property' => 'title', 'operator' => 'past']]],
		['unknown property', [['property' => 'nope', 'operator' => 'equal', 'value' => 'x']]],
		['not listed', [['property' => 'notes', 'operator' => 'starts', 'value' => 'note']]],
		['password', [['property' => 'password', 'operator' => 'starts', 'value' => '$2y']]],
		['no property', [['operator' => 'equal', 'value' => 'x']]],
		['unknown operator', [['property' => 'category', 'operator' => 'sortof', 'value' => 'a']]],
		['isfalse and past', [['property' => 'draft', 'operator' => 'isfalse'], ['property' => 'date', 'operator' => 'past']]],
		['isfalse and tags', [['property' => 'draft', 'operator' => 'isfalse'], ['property' => 'tags', 'operator' => 'contains', 'value' => 'news']]],
		['one of and past', [['property' => 'category', 'value' => ['c', 'a']], ['property' => 'date', 'operator' => 'past']]],
	];
}

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();

	$this->c->get(SchemaSaver::class)->saveSchema(paritySchema());
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'parity', 'name' => 'Parity', 'schema' => 'parityrec']);
	$this->saver = $this->c->get(ObjectSaver::class);
	foreach (parityObjects() as $object) {
		$this->saver->saveObject('parity', $object);
	}

	$this->query = $this->c->get(TemplateQuery::class);
	$this->cache = $this->c->get(CacheManager::class);

	/** The same options down both paths: [what PHP gave, what SQLite gave]. */
	$this->both = function (array $options): array {
		setQuerySql($this->c, false);
		$php = $this->query->collection('parity', $options);
		$this->cache->bumpQueryVersion('collection:parity');
		setQuerySql($this->c, true);
		$sql = $this->query->collection('parity', $options);
		$this->cache->bumpQueryVersion('collection:parity');

		return [$php, $sql];
	};

	/** A TemplateQuery whose reader counts what is asked of it. */
	$this->counted = function (): array {
		$calls  = new ArrayObject(['fetchIndex' => 0, 'find' => 0]);
		$reader = new readonly class($this->c->get(IndexRepository::class), $this->c->get(IndexBuilder::class), $calls) extends IndexReader {
			public function __construct(IndexRepository $storage, IndexBuilder $builder, private ArrayObject $calls)
			{
				parent::__construct($storage, $builder);
			}

			public function fetchIndex(string $collection): IndexData
			{
				++$this->calls['fetchIndex'];

				return parent::fetchIndex($collection);
			}

			public function find(string $collection, RowQuery $query): RowResult
			{
				++$this->calls['find'];

				return parent::find($collection, $query);
			}
		};

		$query = new TemplateQuery(
			$reader,
			$this->c->get(IndexSearcher::class),
			$this->c->get(DataViewFetcher::class),
			$this->cache,
			new CollectionTables($this->c->get(Config::class), $this->c->get(TableLayoutFactory::class), $reader),
		);

		return [$query, $calls];
	};
});

it('has a collection that exercises the filters: dates with two offsets, empty values, lists, a card', function (): void {
	$rows = $this->c->get(IndexReader::class)->fetchIndex('parity')->objects->all();

	expect($rows)->toHaveCount(60);
	expect(array_filter(array_column($rows, 'date'), static fn (string $date): bool => str_ends_with($date, '+01:00')))->not->toBe([]);
	expect(array_filter(array_column($rows, 'date'), static fn (string $date): bool => str_ends_with($date, '-08:00')))->not->toBe([]);
	expect(in_array('', array_column($rows, 'date'), true))->toBeTrue();
	expect(in_array('', array_column($rows, 'title'), true))->toBeTrue();
	expect($this->query->collection('parity', ['filter' => [['property' => 'seo.title', 'operator' => 'equal', 'value' => 'x']]])->total)->toBeGreaterThan(0);
	expect($this->query->collection('parity', ['filter' => [['property' => 'date', 'operator' => 'today']]])->total)->toBeGreaterThan(0);
});

it('returns from SQLite what it returns from PHP', function (string $sort): void {
	$pagings = [
		'everything'  => [],
		'a page'      => ['limit' => 5],
		'page 3'      => ['limit' => 5, 'page' => 3],
		'past offset' => ['limit' => 5, 'offset' => 58],
		'offset only' => ['offset' => 7],
	];
	$differences = [];

	foreach (parityFilters() as [$name, $filter]) {
		foreach ($pagings as $paging => $page) {
			[$php, $sql] = ($this->both)(['filter' => $filter, 'sort' => $sort] + $page);
			$case        = $name . ' (' . $paging . ')';

			if (array_column($sql->items, 'id') !== array_column($php->items, 'id')) {
				$differences[] = sprintf('%s: ids %s, expected %s', $case, implode(',', array_column($sql->items, 'id')), implode(',', array_column($php->items, 'id')));
			} elseif ($sql->items !== $php->items) {
				$differences[] = $case . ': the same ids, other values';
			} elseif ([$sql->total, $sql->limit, $sql->offset] !== [$php->total, $php->limit, $php->offset]) {
				$differences[] = sprintf('%s: total/limit/offset %s, expected %s', $case, json_encode([$sql->total, $sql->limit, $sql->offset]), json_encode([$php->total, $php->limit, $php->offset]));
			}
		}
	}

	expect($differences)->toBe([]);
})->with([
	'no sort'           => '',
	'date:desc'         => 'date:desc',
	'title:asc'         => 'title:asc',
	'title:asc:natural' => 'title:asc:natural',
	'code:desc'         => 'code:desc',
	'price:desc'        => 'price:desc',
	'date, then title'  => 'date:desc,title:asc',
	'a nested property' => 'seo.title:asc',
]);

it('takes sort rules as a list, as it takes them as text', function (): void {
	[$php, $sql] = ($this->both)(['sort' => [['property' => 'price', 'reverse' => true], ['property' => 'title', 'natural' => true]], 'limit' => 20]);

	expect(array_column($sql->items, 'id'))->toBe(array_column($php->items, 'id'));
});

it('returns the same matches for a shuffle', function (): void {
	[$php, $sql] = ($this->both)(['filter' => [['property' => 'draft', 'operator' => 'isfalse'], ['property' => 'tags', 'operator' => 'contains', 'value' => 'news']], 'sort' => 'shuffle']);

	$phpIds = array_column($php->items, 'id');
	$sqlIds = array_column($sql->items, 'id');
	sort($phpIds);
	sort($sqlIds);

	expect($sqlIds)->toBe($phpIds)->and($sqlIds)->not->toBe([])->and($sql->total)->toBe($php->total);
});

it('fails as it did for a filter that cannot be run, and answers the next query', function (): void {
	// An invalid regex raises a PHP warning. With warnings thrown, as a
	// strict site has them, the page fails: on the SQL path that happens
	// inside SQLite's call into PHP, and must come out the same.
	$options = ['filter' => [['property' => 'title', 'operator' => 'like', 'value' => '(']], 'limit' => 5];
	$outcome = function () use ($options): string {
		set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message, 0, $level));

		try {
			return 'total ' . $this->query->collection('parity', $options)->total;
		} catch (Throwable $throwable) {
			return $throwable::class;
		} finally {
			restore_error_handler();
			$this->cache->bumpQueryVersion('collection:parity');
		}
	};

	setQuerySql($this->c, false);
	$php = $outcome();
	setQuerySql($this->c, true);

	expect($php)->toBe(ErrorException::class)->and($outcome())->toBe($php);
	expect($this->query->collection('parity', ['limit' => 5])->total)->toBe(60);
});

it('reads only the page', function (): void {
	[$query, $calls] = ($this->counted)();

	$result = $query->collection('parity', ['filter' => [['property' => 'draft', 'operator' => 'isfalse']], 'sort' => 'date:desc', 'limit' => 5, 'page' => 2]);

	expect($result->items)->toHaveCount(5);
	expect($calls['fetchIndex'])->toBe(0)->and($calls['find'])->toBe(1);
});

it('uses the PHP path when there is a search', function (): void {
	[$query, $calls] = ($this->counted)();

	$result = $query->collection('parity', ['search' => 'hello', 'limit' => 5]);

	expect($result->total)->toBeGreaterThan(0);
	expect($calls['find'])->toBe(0)->and($calls['fetchIndex'])->toBe(1);
});

it('uses the PHP path when the setting turns SQL off', function (): void {
	[$query, $calls] = ($this->counted)();
	setQuerySql($this->c, false);

	$query->collection('parity', ['limit' => 5]);

	expect($calls['find'])->toBe(0)->and($calls['fetchIndex'])->toBe(1);
});

it('runs queries in SQL unless the setting says otherwise', function (): void {
	expect($this->c->get(Config::class)->query)->toBe(['sql' => true]);
});

it('shows a new object on the next query after a save', function (): void {
	$options = ['filter' => [['property' => 'category', 'operator' => 'equal', 'value' => 'a']], 'sort' => 'title:asc', 'limit' => 100];
	$before  = $this->query->collection('parity', $options);

	$this->saver->saveObject('parity', ['id' => 'fresh', 'title' => 'Aardvark', 'category' => 'a']);
	$after = $this->query->collection('parity', $options);

	expect($after->total)->toBe($before->total + 1);
	expect(array_column($after->items, 'id'))->toContain('fresh');
	expect($after)->toBeInstanceOf(QueryResult::class);
});

it('answers a repeat of the same page from the cache', function (): void {
	[$query, $calls] = ($this->counted)();
	$options         = ['sort' => 'date:desc', 'limit' => 5];

	$first  = $query->collection('parity', $options);
	$second = $query->collection('parity', $options);

	expect($second->items)->toBe($first->items);
	expect($calls['find'])->toBe(1);
});
