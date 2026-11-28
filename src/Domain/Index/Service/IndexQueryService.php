<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Index\Service;

use TotalCMS\Domain\Auth\Data\ReadScope;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Collection\Data\OwnerScope;
use TotalCMS\Domain\Query\Data\QueryResult;
use TotalCMS\Domain\Query\Service\CollectionTables;
use TotalCMS\Domain\Query\Service\QueryPipeline;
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
				$scope instanceof ReadScope ? $scope->matches(...) : null,
				$scope instanceof ReadScope ? self::scopeColumns($scope) : [],
			);
			if ($result instanceof QueryResult) {
				return $result;
			}
		}

		return $this->pipeline->execute($load, $params, $cachePrefix);
	}

	/**
	 * The properties a read scope looks at: whether the object is a draft,
	 * and who owns it.
	 *
	 * @return list<string>
	 */
	private static function scopeColumns(ReadScope $scope): array
	{
		return $scope->owner instanceof OwnerScope ? ['draft', $scope->owner->property] : ['draft'];
	}
}
