<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Index\Service;

use TotalCMS\Domain\Auth\Access\Data\ReadScope;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Collection\Data\OwnerScope;
use TotalCMS\Domain\Query\Data\QueryResult;
use TotalCMS\Domain\Query\Service\CollectionTables;
use TotalCMS\Domain\Query\Service\QueryPipeline;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\Condition;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;
use TotalCMS\Domain\Storage\Sqlite\RowResult;
use TotalCMS\Domain\Storage\Sqlite\TableLayout;

/**
 * Orchestrates paginated index queries.
 *
 * Handles filtering, searching, sorting, and pagination of collection
 * index objects. Results are cached when not searching.
 */
readonly class IndexQueryService
{
	public function __construct(
		private IndexFilter $indexFilter,
		private QueryPipeline $pipeline,
		private CacheManager $cacheManager,
		private CollectionTables $tables,
	) {
	}

	/**
	 * Query a collection index with filtering, sorting, and pagination.
	 *
	 * $scope, when given, is applied to the index BEFORE the pipeline runs
	 * (or, when the collection's table answers, as a test of its own on every row),
	 * by exact string equality on the owner property ({@see ReadScope}), not
	 * the `include` filter grammar. The pipeline gives `ids` precedence over
	 * `filter`, `search` and the caller's own include/exclude, so a scope
	 * passed as a parameter could be widened by `?ids=`; applied here, nothing
	 * downstream can see an item the scope removed. CollectionAccessMiddleware
	 * and the MCP query tool use it to limit a non-admin to the objects they
	 * may read.
	 *
	 * @param string               $collection Collection identifier
	 * @param array<string,string> $params     Query parameters (limit, offset, sort, include, exclude, search, filter, ids)
	 * @param ReadScope|null       $scope      The actor's read scope, or null for an unscoped query
	 */
	public function query(string $collection, array $params, ?ReadScope $scope = null): QueryResult
	{
		// An all-access scope filters nothing; treat it as no scope.
		$scope = $scope instanceof ReadScope && !$scope->isAll() ? $scope : null;

		// Loaded only on a cache miss: at 50k objects the index decodes to
		// over 100 MB, which a cached page must not pay for.
		$load = function () use ($collection, $scope): array {
			$items = $this->indexFilter->fetchFilteredIndex($collection, []);

			return $scope?->filter($items) ?? $items;
		};

		// The pipeline caches by prefix + params. The collection's query
		// version retires the entries when it changes. A scoped result must
		// not be served to an unscoped caller (or to a differently scoped
		// one), so the scope is part of the prefix.
		$cachePrefix = 'collection-query:' . $collection . '@' . $this->cacheManager->queryVersion('collection:' . $collection);
		if ($scope instanceof ReadScope) {
			$cachePrefix .= ':' . $scope->cacheKey();
		}

		// The collection's table answers when it can, reading only the page.
		// The scope goes with the query as a test every row must pass, so
		// here too nothing the parameters say can widen it.
		$layout = $this->tables->layout($collection);
		if ($layout instanceof TableLayout) {
			$result = $this->pipeline->executeSql(
				fn (RowQuery $query): RowResult => $this->tables->find($collection, $query),
				$layout,
				$params,
				$cachePrefix,
				$scope instanceof ReadScope ? self::scopeQuery($scope, $layout) : null,
			);
			if ($result instanceof QueryResult) {
				return $result;
			}
		}

		return $this->pipeline->execute($load, $params, $cachePrefix);
	}

	/**
	 * The rows a read scope lets through, as a query on the table.
	 *
	 * Most callers have no owner to match and may see what is published:
	 * that is one test of the `draft` column, which SQLite answers by itself.
	 * A scope with an owner is ReadScope::matches() itself, called for each
	 * row with the two properties it looks at.
	 */
	private static function scopeQuery(ReadScope $scope, TableLayout $layout): RowQuery
	{
		$rows    = RowQuery::all();
		$hasFlag = in_array('draft', $layout->listed, true);

		if (!$scope->owner instanceof OwnerScope && (!$hasFlag || $layout->kind('draft') === ColumnKind::Bool)) {
			// Without a draft property in the listing nothing is a draft.
			$sees = match (true) {
				!$hasFlag          => $scope->published ? null : Condition::none(),
				$scope->published  => Condition::compare('draft', '!=', true),
				$scope->drafts     => Condition::compare('draft', '=', true),
				default            => Condition::none(),
			};

			return $sees instanceof Condition ? $rows->whereCondition($sees) : $rows;
		}

		$reads = $scope->owner instanceof OwnerScope ? ['draft', $scope->owner->property] : ['draft'];

		return $rows->matching(array_values(array_intersect($layout->listed, $reads)), $scope->matches(...));
	}
}
