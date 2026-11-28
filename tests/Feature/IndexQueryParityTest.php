<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Data\ReadScope;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Collection\Data\OwnerScope;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Index\Data\IndexData;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Index\Service\IndexFilter;
use TotalCMS\Domain\Index\Service\IndexQueryService;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Query\Service\CollectionTables;
use TotalCMS\Domain\Query\Service\ObjectFilter;
use TotalCMS\Domain\Query\Service\QueryPipeline;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\RowResult;
use TotalCMS\Domain\Storage\Sqlite\TableLayoutFactory;
use TotalCMS\Support\Config;

/*
 * The REST query, MCP query_collection, the CLI and the admin table all ask
 * IndexQueryService. Answered by SQLite it gives exactly what it gives when
 * PHP reads the whole listing, for every caller's read scope.
 */

/** @return array<string,array<string,string>> a name and the query parameters, without sort and paging */
function indexParityParams(): array
{
	return [
		'nothing'                  => [],
		'include a boolean'        => ['include' => 'draft:false'],
		'include, bare field'      => ['include' => 'draft'],
		'include a list value'     => ['include' => 'tags:news'],
		'include, number'          => ['include' => 'price:gte:5'],
		'include, contains'        => ['include' => 'title:contains:a'],
		'include, one of'          => ['include' => 'category:in:a|b'],
		'include, wildcard'        => ['include' => 'title:*pp*'],
		'include, date'            => ['include' => 'date:lt:' . date('Y') . '-01-01'],
		'include, two clauses'     => ['include' => 'draft:false,category:a'],
		'include, not listed'      => ['include' => 'notes:contains:note'],
		'include, no such field'   => ['include' => 'nope:x'],
		'exclude a boolean'        => ['exclude' => 'draft'],
		'exclude false'            => ['exclude' => 'draft:false'],
		'include true'             => ['include' => 'draft:true'],
		'include, text as boolean' => ['include' => 'title:true'],
		'exclude, text as boolean' => ['exclude' => 'category:false'],
		'exclude, not equal'       => ['exclude' => 'category:ne:a'],
		'include and exclude'      => ['include' => 'draft:false', 'exclude' => 'tags:old'],
		'empty include'            => ['include' => ' '],
		'filter'                   => ['filter' => 'news'],
		'filter, accents and case' => ['filter' => 'ÉCOLE'],
		'filter, a number'         => ['filter' => '10'],
		'filter, blank'            => ['filter' => ' '],
		'filter wins over include' => ['filter' => 'hello', 'include' => 'draft:true'],
		'ids'                      => ['ids' => 'p1,p9,missing'],
		'ids, spaces and blanks'   => ['ids' => ' p3 ,,p12'],
		'ids, none named'          => ['ids' => ' , '],
		'ids win over a filter'    => ['ids' => 'p1,p2', 'filter' => 'zzz'],
		'ids win over a search'    => ['ids' => 'p1,p2', 'search' => 'zzz'],
		'ids win over include'     => ['ids' => 'p1,p3', 'include' => 'draft:true'],
	];
}

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();
	saveParityCollection($this->c);

	$this->service = $this->c->get(IndexQueryService::class);
	$this->cache   = $this->c->get(CacheManager::class);

	/** The same query down both paths: [what PHP gave, what SQLite gave]. */
	$this->both = function (array $params, ?ReadScope $scope = null, string $collection = 'parity'): array {
		setQuerySql($this->c, false);
		$php = $this->service->query($collection, $params, $scope);
		$this->cache->bumpQueryVersion('collection:' . $collection);
		setQuerySql($this->c, true);
		$sql = $this->service->query($collection, $params, $scope);
		$this->cache->bumpQueryVersion('collection:' . $collection);

		return [$php, $sql];
	};

	/** An IndexQueryService whose reader counts what is asked of it. */
	$this->counted = function (): array {
		$calls  = new ArrayObject(['fetchIndex' => 0, 'find' => 0, 'totals' => [], 'tests' => []]);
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
				// What the query says it already knows of the total.
				$this->calls['totals'] = [...$this->calls['totals'], $query->total];
				// How many PHP row tests the query carries.
				$this->calls['tests'] = [...$this->calls['tests'], count($query->matchers)];

				return parent::find($collection, $query);
			}
		};

		$service = new IndexQueryService(
			new IndexFilter($reader, $this->c->get(ObjectFilter::class)),
			$this->c->get(QueryPipeline::class),
			$this->cache,
			new CollectionTables($this->c->get(Config::class), $this->c->get(TableLayoutFactory::class), $reader),
		);

		return [$service, $calls];
	};
});

it('returns from SQLite what it returns from PHP', function (?ReadScope $scope, string $sort): void {
	$pagings = [
		'default page'   => [],
		'a page'         => ['limit' => '5'],
		'too large'      => ['limit' => '500'],
		'a later page'   => ['limit' => '5', 'offset' => '10'],
		'past the end'   => ['offset' => '57'],
	];
	$differences = [];

	foreach (indexParityParams() as $name => $params) {
		foreach ($pagings as $paging => $page) {
			[$php, $sql] = ($this->both)($params + $page + ($sort === '' ? [] : ['sort' => $sort]), $scope);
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
	'no scope'            => [null],
	'published only'      => [ReadScope::publishedOnly()],
	'own and published'   => [new ReadScope(new OwnerScope('category', 'a'), published: true, drafts: false)],
	'own only'            => [new ReadScope(new OwnerScope('category', 'b'), published: false, drafts: false)],
	'own, in a list'      => [new ReadScope(new OwnerScope('tags', 'php'), published: false, drafts: false)],
	'nothing'             => [ReadScope::none()],
])->with([
	'no sort'           => '',
	'date:desc'         => 'date:desc',
	'title:asc:natural' => 'title:asc:natural',
	'a nested property' => 'seo.title:desc',
]);

it('returns the same matches for a shuffle', function (): void {
	[$php, $sql] = ($this->both)(['include' => 'draft:false', 'sort' => 'shuffle', 'limit' => '100'], ReadScope::publishedOnly());

	$phpIds = array_column($php->items, 'id');
	$sqlIds = array_column($sql->items, 'id');
	sort($phpIds);
	sort($sqlIds);

	expect($sqlIds)->toBe($phpIds)->and($sqlIds)->not->toBe([])->and($sql->total)->toBe($php->total);
});

it('reads only the page', function (): void {
	[$service, $calls] = ($this->counted)();

	$result = $service->query('parity', ['include' => 'draft:false', 'sort' => 'date:desc', 'limit' => '5', 'offset' => '5'], ReadScope::publishedOnly());

	expect($result->items)->toHaveCount(5);
	expect($calls['fetchIndex'])->toBe(0)->and($calls['find'])->toBe(1);
});

it('uses the PHP path when there is a search', function (): void {
	[$service, $calls] = ($this->counted)();

	$result = $service->query('parity', ['search' => 'hello']);

	expect($result->total)->toBeGreaterThan(0);
	expect($calls['find'])->toBe(0)->and($calls['fetchIndex'])->toBe(1);
});

it('uses the PHP path when the setting turns SQL off', function (): void {
	[$service, $calls] = ($this->counted)();
	setQuerySql($this->c, false);

	$service->query('parity', ['limit' => '5']);

	expect($calls['find'])->toBe(0)->and($calls['fetchIndex'])->toBe(1);
});

it('uses the PHP path, with the same result, when the listing row has more than 99 properties', function (): void {
	$properties = ['id' => ['type' => 'string', 'field' => 'id'], 'draft' => ['type' => 'boolean', 'field' => 'toggle']];
	foreach (range(1, 100) as $n) {
		$properties['f' . $n] = ['type' => 'string', 'field' => 'text'];
	}
	// No index list: a listing row holds every property.
	$this->c->get(SchemaSaver::class)->saveSchema(['id' => 'widerec', 'type' => 'object', 'properties' => $properties, 'index' => []]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'wide', 'name' => 'Wide', 'schema' => 'widerec']);
	foreach (['one' => 'apple', 'two' => 'pear', 'three' => 'Apple pie'] as $id => $text) {
		$this->c->get(ObjectSaver::class)->saveObject('wide', ['id' => $id, 'f100' => $text, 'draft' => $id === 'two']);
	}

	// The table filter reads every property of the row: more than SQLite
	// passes to a function.
	[$php, $sql] = ($this->both)(['filter' => 'apple'], null, 'wide');
	expect(array_column($sql->items, 'id'))->toBe(['one', 'three'])->and($sql->items)->toBe($php->items)->and($sql->total)->toBe(2);

	[$service, $calls] = ($this->counted)();
	$service->query('wide', ['filter' => 'apple']);
	expect($calls['find'])->toBe(0)->and($calls['fetchIndex'])->toBe(1);

	// A filter that names its property reads one column, and runs in SQL.
	[$php, $sql] = ($this->both)(['include' => 'f100:contains:apple', 'sort' => 'f100:desc'], ReadScope::publishedOnly(), 'wide');
	expect(array_column($sql->items, 'id'))->toBe(['one', 'three'])->and($sql->items)->toBe($php->items);

	$service->query('wide', ['include' => 'f100:contains:apple']);
	expect($calls['find'])->toBe(1);
});

it('never shows a scoped caller a row its scope hides, with ids set', function (): void {
	// p3 is a draft; p1 is published.
	$result = $this->service->query('parity', ['ids' => 'p3'], ReadScope::publishedOnly());
	expect($result->items)->toBe([])->and($result->total)->toBe(0);

	$result = $this->service->query('parity', ['ids' => 'p1,p3'], ReadScope::publishedOnly());
	expect(array_column($result->items, 'id'))->toBe(['p1']);

	$result = $this->service->query('parity', ['ids' => 'p1,p3'], ReadScope::none());
	expect($result->items)->toBe([]);
});

it('keeps a scoped result away from a caller with another scope', function (): void {
	$params = ['limit' => '100'];

	$all       = $this->service->query('parity', $params);
	$published = $this->service->query('parity', $params, ReadScope::publishedOnly());
	$again     = $this->service->query('parity', $params);

	expect($published->total)->toBeLessThan($all->total)->and($again->total)->toBe($all->total);
});

it('names many ids without a statement that old SQLite refuses', function (): void {
	$ids = implode(',', array_map(static fn (int $n): string => 'p' . $n, range(1, 1200)));

	[$php, $sql] = ($this->both)(['ids' => $ids, 'limit' => '100']);

	expect($sql->total)->toBe(60)->and($sql->items)->toBe($php->items);
});

it('counts the matches once for every page of the same query', function (): void {
	[$service, $calls] = ($this->counted)();
	$params            = ['include' => 'draft:false', 'sort' => 'date:desc', 'limit' => '5'];

	$first  = $service->query('parity', $params, ReadScope::publishedOnly());
	$second = $service->query('parity', $params + ['offset' => '5'], ReadScope::publishedOnly());
	$other  = $service->query('parity', ['sort' => 'title:asc', 'offset' => '10'] + $params, ReadScope::publishedOnly());

	expect($calls['totals'])->toBe([null, $first->total, $first->total]);
	expect($second->total)->toBe($first->total)->and($other->total)->toBe($first->total);

	// Another scope is another count, and so is a query that is never cached.
	$service->query('parity', $params + ['offset' => '5']);
	$service->query('parity', ['filter' => 'hello', 'limit' => '5']);
	$service->query('parity', ['filter' => 'hello', 'limit' => '5', 'offset' => '5']);
	expect(array_slice($calls['totals'], 3))->toBe([null, null, null]);
});

it('asks SQLite alone for the commonest questions: published only, and a boolean filter', function (array $params, ?ReadScope $scope, int $tests): void {
	[$service, $calls] = ($this->counted)();

	$service->query('parity', $params + ['limit' => '5'], $scope);

	expect($calls['tests'])->toBe([$tests]);
})->with([
	'published only'                 => [[], ReadScope::publishedOnly(), 0],
	'nothing at all'                 => [[], ReadScope::none(), 0],
	'include a boolean'              => [['include' => 'draft:false'], null, 0],
	'include a bare boolean'         => [['include' => 'draft'], null, 0],
	'exclude a boolean'              => [['exclude' => 'draft'], null, 0],
	'published, and a boolean'       => [['include' => 'draft:false', 'sort' => 'date:desc'], ReadScope::publishedOnly(), 0],
	'a list value needs PHP'         => [['include' => 'tags:news'], null, 1],
	'one clause of two needs PHP'    => [['include' => 'draft:false,tags:news'], null, 1],
	'text is not a boolean'          => [['include' => 'title:true'], null, 1],
	'an owner needs PHP'             => [[], new ReadScope(new OwnerScope('category', 'a'), published: true, drafts: false), 1],
	'an owner and a list, two tests' => [['include' => 'tags:news'], new ReadScope(new OwnerScope('category', 'a'), published: false, drafts: false), 2],
]);

it('applies a read scope the same way when the draft flag is not a listed boolean', function (string $collection, ?ReadScope $scope): void {
	// Three shapes of `draft`: text that only sometimes means "draft", a
	// boolean the listing does not carry (nothing in a listing is then a
	// draft), and no such property at all.
	$schemas = $this->c->get(SchemaSaver::class);
	$text    = ['type' => 'string', 'field' => 'text'];
	$schemas->saveSchema(['id' => 'flagtextrec', 'type' => 'object', 'properties' => ['id' => ['type' => 'string', 'field' => 'id'], 'title' => $text, 'draft' => $text, 'owner' => $text], 'index' => ['id', 'title', 'draft', 'owner']]);
	$schemas->saveSchema(['id' => 'flaghiddenrec', 'type' => 'object', 'properties' => ['id' => ['type' => 'string', 'field' => 'id'], 'title' => $text, 'draft' => ['type' => 'boolean', 'field' => 'toggle'], 'owner' => $text], 'index' => ['id', 'title', 'owner']]);
	$schemas->saveSchema(['id' => 'noflagrec', 'type' => 'object', 'properties' => ['id' => ['type' => 'string', 'field' => 'id'], 'title' => $text, 'owner' => $text], 'index' => ['id', 'title', 'owner']]);

	$collections = $this->c->get(CollectionSaver::class);
	$saver       = $this->c->get(ObjectSaver::class);
	foreach (['flagtext' => 'flagtextrec', 'flaghidden' => 'flaghiddenrec', 'noflag' => 'noflagrec'] as $id => $schema) {
		$collections->saveCollection(['id' => $id, 'name' => $id, 'schema' => $schema]);
		foreach (['true', '1', '', 'false', 'yes', '0'] as $n => $flag) {
			$saver->saveObject($id, ['id' => 'o' . $n, 'title' => 'Object ' . $n, 'owner' => $n % 2 === 0 ? 'ann' : 'bob'] + ($id === 'noflag' ? [] : ['draft' => $id === 'flaghidden' ? in_array($flag, ['true', '1'], true) : $flag]));
		}
	}

	foreach ([[], ['ids' => 'o0,o1,o2,o3'], ['include' => 'owner:ann'], ['filter' => 'object'], ['sort' => 'title:desc', 'limit' => '2', 'offset' => '1']] as $params) {
		[$php, $sql] = ($this->both)($params, $scope, $collection);

		expect($sql->items)->toBe($php->items)->and($sql->total)->toBe($php->total);
	}

	// And the answer is not simply "everything" or "nothing" where it should not be.
	$total = $this->service->query($collection, [], $scope)->total;
	expect($total)->toBe(match (true) {
		$scope === null                              => 6,
		!$scope->published && !$scope->drafts
			&& $scope->owner === null                => 0,
		default                                      => $total,
	});
})->with(['flagtext', 'flaghidden', 'noflag'])->with([
	'no scope'            => [null],
	'published only'      => [ReadScope::publishedOnly()],
	'drafts only'         => [new ReadScope(null, published: false, drafts: true)],
	'nothing'             => [ReadScope::none()],
	'own and published'   => [new ReadScope(new OwnerScope('owner', 'ann'), published: true, drafts: false)],
	'own only'            => [new ReadScope(new OwnerScope('owner', 'bob'), published: false, drafts: false)],
]);

it('hides text drafts from a published-only caller, and shows only them to a drafts-only one', function (): void {
	$text = ['type' => 'string', 'field' => 'text'];
	$this->c->get(SchemaSaver::class)->saveSchema(['id' => 'flagtextrec', 'type' => 'object', 'properties' => ['id' => ['type' => 'string', 'field' => 'id'], 'draft' => $text], 'index' => ['id', 'draft']]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'flagtext', 'name' => 'flagtext', 'schema' => 'flagtextrec']);
	foreach (['a' => 'true', 'b' => '1', 'c' => '', 'd' => 'false', 'e' => 'yes'] as $id => $flag) {
		$this->c->get(ObjectSaver::class)->saveObject('flagtext', ['id' => $id, 'draft' => $flag]);
	}

	expect(array_column($this->service->query('flagtext', [], ReadScope::publishedOnly())->items, 'id'))->toBe(['c', 'd', 'e']);
	expect(array_column($this->service->query('flagtext', [], new ReadScope(null, published: false, drafts: true))->items, 'id'))->toBe(['a', 'b']);
});

it('pages through text that mixes numbers and words without losing or repeating an object', function (string $sort): void {
	// The codes of the parity collection: numbers, versions, sizes.
	$seen = [];
	foreach (range(0, 5) as $page) {
		[$php, $sql] = ($this->both)(['sort' => $sort, 'limit' => '10', 'offset' => (string)($page * 10)]);
		expect(array_column($sql->items, 'id'))->toBe(array_column($php->items, 'id'));
		$seen = [...$seen, ...array_column($sql->items, 'id')];
	}

	expect($seen)->toHaveCount(60)->and(array_unique($seen))->toHaveCount(60);
})->with(['code:asc', 'code:desc', 'draft:asc,code:asc']);
