<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Query\Service;

use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Collection\Utilities\CollectionSorter;
use TotalCMS\Domain\Collection\Utilities\SortRuleParser;
use TotalCMS\Domain\Query\Data\QueryResult;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\Condition;
use TotalCMS\Domain\Storage\Sqlite\InconsistentOrderException;
use TotalCMS\Domain\Storage\Sqlite\RowMatchers;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\RowResult;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/**
 * Shared query pipeline for paginated queries.
 *
 * Handles searching, filtering, sorting, pagination, and caching.
 * Used by both IndexQueryService and DataViewQueryService. execute() works on
 * a list of items in PHP; executeSql() asks a collection's table the same
 * question and gives the same answer.
 */
readonly class QueryPipeline
{
	private const int MAX_LIMIT     = 100;
	private const int DEFAULT_LIMIT = 20;

	/** More ids than this are matched by a row test: old SQLite builds bind at most 999 values. */
	private const int MAX_IDS_IN_SQL = 500;

	public function __construct(
		private ObjectFilter $objectFilter,
		private ObjectSearcher $objectSearcher,
		private CacheManager $cacheManager,
	) {
	}

	/**
	 * Execute a query pipeline.
	 *
	 * Pass a loader rather than the items when loading them is expensive: it
	 * runs only on a cache miss, so a hit never decodes the index.
	 *
	 * @param array<int,array<string,mixed>>|\Closure(): array<int,array<string,mixed>> $items       Items to query, or a loader for them
	 * @param array<string,string>                                                   $params      Query parameters (limit, offset, sort, include, exclude, search)
	 * @param string                                                                 $cachePrefix Cache key prefix (e.g. "collection-query:blog@{version}"); it must change whenever the items do
	 */
	public function execute(array|\Closure $items, array $params, string $cachePrefix): QueryResult
	{
		$limit  = $this->clampInt($params['limit'] ?? '', 1, self::MAX_LIMIT, self::DEFAULT_LIMIT);
		$offset = max(0, (int)($params['offset'] ?? 0));
		$sort   = $params['sort'] ?? '';
		$search = $params['search'] ?? '';
		$filter = $params['filter'] ?? '';
		$ids    = $params['ids'] ?? '';

		// Check cache (skip for search, filter, and explicit-id queries)
		$useCache = $search === '' && $filter === '' && $ids === '';
		if ($useCache) {
			$cached = $this->cacheManager->getApiResponse($cachePrefix, $params);
			if ($cached instanceof QueryResult) {
				return $cached;
			}
		}

		if ($items instanceof \Closure) {
			$items = $items();
		}

		// An explicit id set takes precedence over the filter, the filter
		// over a search, and a search over include/exclude (see matcher()).
		if ($ids === '' && $filter === '' && $search !== '') {
			$items = $this->objectSearcher->search($items, $search);
		} else {
			$matcher = $this->matcher($params);
			if ($matcher instanceof \Closure) {
				$items = array_values(array_filter($items, $matcher));
			}
		}

		// Sort
		if ($sort !== '') {
			$rules = SortRuleParser::parse($sort);
			if ($rules !== []) {
				$items = new CollectionSorter($items)->sortByRules($rules);
			}
		}

		// Paginate
		$total  = count($items);
		$sliced = array_slice($items, $offset, $limit);
		$result = new QueryResult($sliced, $total, $limit, $offset);

		// Cache
		if ($useCache) {
			$this->cacheManager->storeApiResponse($cachePrefix, $params, $result);
		}

		return $result;
	}

	/**
	 * The test one item must pass, for whichever of these the parameters
	 * carry, in this order of precedence:
	 *
	 * - `ids`: an explicit set of ids (comma-separated). The collection
	 *   table's "show selected" view uses it to render only the rows the
	 *   operator ticked, whatever filter is active;
	 * - `filter`: the table's filter box (see containsTerm()), within
	 *   `include` / `exclude` when they are given too;
	 * - `include` / `exclude`: the ObjectFilter grammar.
	 *
	 * Null when the parameters filter nothing. A search is not part of it: it
	 * ranks its matches, which one item's test cannot do.
	 *
	 * @param array<string,string> $params
	 *
	 * @return (\Closure(array<string,mixed>): bool)|null
	 */
	public function matcher(array $params): ?\Closure
	{
		$ids    = $params['ids'] ?? '';
		$filter = $params['filter'] ?? '';

		if ($ids !== '') {
			$lookup = array_flip(self::wantedIds($ids));

			return static fn (array $item): bool => isset($item['id']) && isset($lookup[(string)$item['id']]);
		}

		if ($filter !== '') {
			$term = mb_strtolower(trim($filter));
			if ($term === '') {
				return null;
			}

			// The box narrows what include/exclude already keep to (the
			// reviews of one object, the ones still waiting): it never
			// widens it.
			$options = $this->objectFilter->extractFilterOptions($params);

			return $options === []
				? static fn (array $item): bool => self::containsTerm($item, $term)
				: fn (array $item): bool => self::containsTerm($item, $term) && $this->objectFilter->matchesFilter($item, $options);
		}

		if (($params['search'] ?? '') !== '') {
			return null;
		}

		$options = $this->objectFilter->extractFilterOptions($params);

		return $options === [] ? null : fn (array $item): bool => $this->objectFilter->matchesFilter($item, $options);
	}

	/**
	 * The same query answered by a collection's table: the test, the sort
	 * and the page run in SQLite, and only the page's rows are read. The
	 * result, the limit and the cache are those of execute().
	 *
	 * @param \Closure(RowQuery): RowResult $find   runs a query on the collection's table
	 * @param array<string,string>          $params as for execute()
	 * @param RowQuery|null                 $within the rows the caller may see at all (its read scope), which
	 *                                              nothing in the parameters can widen: their tests are added
	 *                                              to it
	 *
	 * @return QueryResult|null null when the query is PHP's to answer: it has a search, or its test reads more
	 *                          properties of a row than SQLite passes to a function
	 */
	public function executeSql(\Closure $find, TableLayout $layout, array $params, string $cachePrefix, ?RowQuery $within = null): ?QueryResult
	{
		$limit  = $this->clampInt($params['limit'] ?? '', 1, self::MAX_LIMIT, self::DEFAULT_LIMIT);
		$offset = max(0, (int)($params['offset'] ?? 0));
		$sort   = $params['sort'] ?? '';
		$search = $params['search'] ?? '';
		$filter = $params['filter'] ?? '';
		$ids    = $params['ids'] ?? '';

		if ($ids === '' && $filter === '' && $search !== '') {
			return null;
		}

		$query = $this->tableQuery($layout, $params, $within);
		if (!$query instanceof RowQuery) {
			return null;
		}

		$useCache = $search === '' && $filter === '' && $ids === '';
		if ($useCache) {
			$cached = $this->cacheManager->getApiResponse($cachePrefix, $params);
			if ($cached instanceof QueryResult) {
				return $cached;
			}
		}

		$rules = $sort !== '' ? SortRuleParser::parse($sort) : [];
		$order = SortPushdown::plan($layout, $rules);

		$result = $order instanceof SortPushdown
			? $this->pageInOrder($find, $order->apply($query)->limit($limit, $offset), $useCache ? $cachePrefix . ':total' : null, $params)
			: null;

		if (!$result instanceof QueryResult) {
			// An order SQL cannot give exactly (a shuffle, a nested or list
			// property, text PHP has no consistent order for): only the
			// matches are read, and PHP orders them.
			$items  = new CollectionSorter($find($query)->rows)->sortByRules($rules);
			$result = new QueryResult(array_slice($items, $offset, $limit), count($items), $limit, $offset);
		}

		if ($useCache) {
			$this->cacheManager->storeApiResponse($cachePrefix, $params, $result);
		}

		return $result;
	}

	/**
	 * One page, sorted by SQLite, or null when the sort is on text that PHP
	 * has no consistent order for.
	 *
	 * The total belongs to the matches, not to the sort or the page: kept
	 * under the other parameters, it spares every later page the count, the
	 * one part of a page that reads every row.
	 *
	 * @param \Closure(RowQuery): RowResult $find
	 * @param RowQuery                      $page     the query, with its order and its limit
	 * @param string|null                   $totalKey where the total is kept; null for a query that is never cached
	 * @param array<string,string>          $params
	 */
	private function pageInOrder(\Closure $find, RowQuery $page, ?string $totalKey, array $params): ?QueryResult
	{
		$matches = array_diff_key($params, ['sort' => true, 'limit' => true, 'offset' => true]);
		$total   = $totalKey !== null ? $this->cacheManager->getApiResponse($totalKey, $matches) : null;
		$limit   = (int)$page->limit;

		try {
			$found = $find($page->limit($limit, $page->offset, is_int($total) ? $total : null));
		} catch (InconsistentOrderException) {
			return null;
		}

		if ($totalKey !== null && !is_int($total)) {
			$this->cacheManager->storeApiResponse($totalKey, $matches, $found->total);
		}

		return new QueryResult($found->rows, $found->total, $limit, $page->offset);
	}

	/**
	 * The parameters' test as a query on the table, within the rows the
	 * caller may see. Null when the test reads more columns than a row test
	 * can be given.
	 *
	 * SQLite answers by itself what it can: a short list of ids, and an
	 * include/exclude made only of boolean tests (`draft:false`, the
	 * commonest filter there is). Anything else is the PHP test of
	 * matcher(), handed only the properties it reads, and only those a
	 * listing row holds: that is all it could see in a row of the listing.
	 *
	 * @param array<string,string> $params
	 */
	private function tableQuery(TableLayout $layout, array $params, ?RowQuery $within): ?RowQuery
	{
		$query  = $within ?? RowQuery::all();
		$ids    = $params['ids'] ?? '';
		$wanted = $ids !== '' ? self::wantedIds($ids) : null;

		if ($wanted !== null && count($wanted) <= self::MAX_IDS_IN_SQL) {
			return $query->where(TableLayout::ID, $wanted, 'in');
		}

		$matcher = $this->matcher($params);
		if (!$matcher instanceof \Closure) {
			return $query;
		}

		$plain = $ids === '' && ($params['filter'] ?? '') === '' ? $this->booleanClauses($layout, $params) : null;
		if ($plain !== null) {
			foreach ($plain as $condition) {
				$query = $query->whereCondition($condition);
			}

			return $query;
		}

		$columns = array_values(array_intersect($layout->listed, $this->matcherColumns($layout, $params)));

		return count($columns) > RowMatchers::MAX_COLUMNS ? null : $query->matching($columns, $matcher);
	}

	/**
	 * The include/exclude filters as SQL, when every clause of them tests a
	 * boolean property for true or false; null otherwise.
	 *
	 * ObjectFilter includes an object whose property is exactly the boolean
	 * asked for (a property with no value is neither), and excludes one whose
	 * property is exactly it (so one with no value stays).
	 *
	 * @param array<string,string> $params
	 *
	 * @return list<Condition>|null
	 */
	private function booleanClauses(TableLayout $layout, array $params): ?array
	{
		$conditions = [];

		foreach ($this->objectFilter->extractFilterOptions($params) as $kind => $clauses) {
			foreach ($this->objectFilter->parseFilterString($clauses) as $clause) {
				$field = $clause['field'];
				if ($clause['op'] !== 'eq' || !is_bool($clause['value']) || !in_array($field, $layout->listed, true) || $layout->kind($field) !== ColumnKind::Bool) {
					return null;
				}

				$conditions[] = Condition::compare($field, $kind === 'include' ? '=' : '!=', $clause['value']);
			}
		}

		return $conditions;
	}

	/**
	 * The properties matcher()'s test reads for these parameters.
	 *
	 * @param array<string,string> $params
	 *
	 * @return list<string>
	 */
	private function matcherColumns(TableLayout $layout, array $params): array
	{
		if (($params['ids'] ?? '') !== '') {
			return [TableLayout::ID];
		}
		if (($params['filter'] ?? '') !== '') {
			// The filter box looks in every property of the row.
			return $layout->listed;
		}

		$columns = [];
		foreach ($this->objectFilter->extractFilterOptions($params) as $clauses) {
			foreach ($this->objectFilter->parseFilterString($clauses) as $clause) {
				$columns[] = $clause['field'];
			}
		}

		return $columns;
	}

	/**
	 * @return list<string>
	 */
	private static function wantedIds(string $ids): array
	{
		return array_values(array_filter(array_map(trim(...), explode(',', $ids)), static fn (string $id): bool => $id !== ''));
	}

	/**
	 * The table's filter box: whether any scalar field of the item contains
	 * the term (lowercase already), ignoring case.
	 *
	 * List-shaped fields (`tags`, `categories`, and any other `list` property —
	 * a sequential array) are matched item by item, so filtering for a known tag
	 * finds the objects carrying it. Associative composites (image, card, color,
	 * file) are skipped: their internal metadata is not what the operator sees in
	 * the table, and matching it would make terms like "png" hit every row.
	 *
	 * @param array<string,mixed> $item
	 */
	private static function containsTerm(array $item, string $term): bool
	{
		foreach ($item as $value) {
			if (is_scalar($value)) {
				if (str_contains(mb_strtolower((string)$value), $term)) {
					return true;
				}

				continue;
			}

			if (!is_array($value) || !array_is_list($value)) {
				continue;
			}

			foreach ($value as $listItem) {
				if (is_scalar($listItem) && str_contains(mb_strtolower((string)$listItem), $term)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Clamp an integer value within bounds with a default.
	 */
	private function clampInt(string $value, int $min, int $max, int $default): int
	{
		if ($value === '') {
			return $default;
		}

		$int = (int)$value;

		return max($min, min($max, $int));
	}
}
