<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Builder\Service;

use TotalCMS\Domain\Builder\Data\PageData;
use TotalCMS\Domain\Builder\Data\RouteMatch;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Collection\Service\ObjectUrlBuilder;
use TotalCMS\Domain\Index\Data\RowQuery;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Object\Service\ObjectFetcher;

readonly class PageRouter
{
	public function __construct(
		private BuilderConfigService $builderConfig,
		private IndexReader $indexReader,
		private CollectionLister $collectionLister,
		private ObjectUrlBuilder $urlBuilder,
		private ObjectFetcher $objectFetcher,
		private IndexRepository $index,
	) {
	}

	/**
	 * Match a request URI against builder page routes and collection URLs.
	 */
	/**
	 * Resolve a request path to the builder page or collection object that
	 * routes it.
	 *
	 * `$requireTemplate` is on for rendering: a page with no template has
	 * nothing to render, so the middleware treats it as no page at all and
	 * a collection URL underneath can still win. A lookup that only wants
	 * the record (`cms.builder.page()`) turns it off — on a site the router
	 * never serves, a page record is a metadata carrier and needs no template.
	 */
	public function match(string $requestUri, bool $requireTemplate = true): ?RouteMatch
	{
		$path = $this->normalizePath($requestUri);

		// 1. Try builder page routes (highest priority)
		$match = $this->matchBuilderPage($path, $requireTemplate);
		if ($match instanceof RouteMatch) {
			return $match;
		}

		// 2. Try collection URL patterns
		return $this->matchCollectionUrl($path);
	}

	/**
	 * The match for one page record, for previewing it (the Share Cards
	 * utility): built the way a request to its route is, but without the
	 * published check, so a draft can be previewed before it goes live.
	 */
	public function matchForPage(PageData $page): RouteMatch
	{
		return $this->buildPageMatch($page);
	}

	/**
	 * The match for one collection object, for previewing it: the same match
	 * a request to its URL gets, found by id rather than by path. Null when
	 * the object cannot be read.
	 */
	public function matchForObject(CollectionData $collection, string $id): ?RouteMatch
	{
		return $this->buildCollectionMatch($collection, $id, ['id' => $id]);
	}

	/**
	 * Find a builder page configured as the universal 404 fallback. Any
	 * published page whose status is 404 is treated as the not-found page —
	 * the same field that drives the response code also marks the page as the
	 * fallback target. Renders for any URL that doesn't match a builder page
	 * or collection route, giving users a styled custom 404 from the admin
	 * instead of Slim's plain default.
	 *
	 * If multiple pages have status 404 (uncommon), the first one wins.
	 */
	public function fallback404(): ?RouteMatch
	{
		$collectionId = $this->builderConfig->getPagesCollectionId();
		if (!$this->builderConfig->pagesCollectionExists()) {
			return null;
		}

		try {
			$index = $this->indexReader->fetchIndex($collectionId);
		} catch (\Throwable) {
			return null;
		}

		foreach ($index->objects as $object) {
			$page = new PageData($object);
			if ($page->status !== 404 || !$page->isPublished() || $page->template === '') {
				continue;
			}

			return $this->buildPageMatch($page);
		}

		return null;
	}

	/**
	 * Match against builder page objects.
	 * Static routes first (exact match), then dynamic routes (pattern match).
	 */
	private function matchBuilderPage(string $path, bool $requireTemplate): ?RouteMatch
	{
		$collectionId = $this->builderConfig->getPagesCollectionId();

		if (!$this->builderConfig->pagesCollectionExists()) {
			return null;
		}

		$index = $this->indexReader->fetchIndex($collectionId);

		$staticRoutes  = [];
		$dynamicRoutes = [];

		/** @var array<string,mixed> $object */
		foreach ($index->objects as $object) {
			$page = new PageData($object);

			if (!$page->isPublished()) {
				continue;
			}

			if ($page->route === '' || ($requireTemplate && $page->template === '')) {
				continue;
			}

			if ($this->isDynamicRoute($page->route)) {
				$dynamicRoutes[] = $page;
			} else {
				$staticRoutes[] = $page;
			}
		}

		// Static routes: exact match
		foreach ($staticRoutes as $page) {
			$route = $this->normalizePath($page->route);
			if ($route === $path) {
				return $this->buildPageMatch($page);
			}
		}

		// Dynamic routes: catch-all (`{name:.*}`) sorted last so more-specific
		// patterns win. Within each group, longer patterns first.
		usort($dynamicRoutes, function (PageData $a, PageData $b): int {
			$aCatchAll = $this->hasCatchAll($a->route);
			$bCatchAll = $this->hasCatchAll($b->route);
			if ($aCatchAll !== $bCatchAll) {
				return $aCatchAll <=> $bCatchAll;
			}

			return strlen($b->route) <=> strlen($a->route);
		});

		foreach ($dynamicRoutes as $page) {
			$params = $this->matchDynamicRoute($path, $page->route);
			if ($params !== null) {
				return $this->buildPageMatch($page, $params);
			}
		}

		return null;
	}

	/**
	 * Match against collection URL patterns.
	 * Checks all collections that have a URL field set.
	 */
	private function matchCollectionUrl(string $path): ?RouteMatch
	{
		$collections = $this->collectionLister->listAllCollections();

		foreach ($collections as $collection) {
			if ($collection->url === '') {
				continue;
			}

			$match = $this->tryCollectionMatch($path, $collection);
			if ($match instanceof RouteMatch) {
				return $match;
			}
		}

		return null;
	}

	/**
	 * Try to match a path against a single collection's URL pattern.
	 */
	private function tryCollectionMatch(string $path, CollectionData $collection): ?RouteMatch
	{
		// Accept either Slim-style `{name}` or Twig-style `{{ name }}`
		// placeholders in the URL field — normalize via the same helper
		// ObjectUrlBuilder uses, so URL routing and URL building stay in sync.
		$url = $this->urlBuilder->normalizeUrlPattern($collection->url);

		// Non-pretty URL: query string format (?id=xxx) — handled by the stub, not the router
		if (!$collection->prettyUrl) {
			return null;
		}

		// Template URL: /blog/{{ category }}/{{ id }}
		if ($this->urlBuilder->isTemplateUrl($url)) {
			return $this->matchTemplateUrl($path, $collection, $url);
		}

		// Simple pretty URL: bare `/blog` (no placeholders). Router auto-
		// appends a captured id segment.
		$baseUrl = rtrim($url, '/');
		$pattern = '/^' . preg_quote($baseUrl, '/') . '\/([^\/]+)$/';

		if (preg_match($pattern, $path, $matches) !== 1) {
			return null;
		}

		$objectId = $matches[1];

		// Populate `params.id` so templates reading `params.id` (the natural
		// way to think about route params) get the captured value, mirroring
		// how the template-URL path works.
		return $this->buildCollectionMatch($collection, $objectId, ['id' => $objectId]);
	}

	/**
	 * Match a template URL pattern (e.g., /blog/{{ category }}/{{ id }}).
	 * Reverses the ObjectUrlBuilder logic to create a matching regex.
	 */
	private function matchTemplateUrl(string $path, CollectionData $collection, string $url): ?RouteMatch
	{
		// A pattern keyed on a unique property (`/@{{ handle }}`) finds its
		// object by that value. The builder decides which patterns are, so
		// the address it prints is the address that is routed.
		$key = $this->urlBuilder->keyOf($collection);
		if ($key !== null) {
			return $this->matchKeyedUrl($path, $collection, $url, $key);
		}

		// Auto-append {{ id }} if not present (same as ObjectUrlBuilder)
		if (!str_contains($url, '{{ id') && !str_contains($url, '{{id')) {
			$url = rtrim($url, '/') . '/{{ id }}';
		}

		$params = $this->capture($path, $url);

		// The object ID should be in the params
		$objectId = $params['id'] ?? '';
		if ($objectId === '') {
			return null;
		}

		return $this->buildCollectionMatch($collection, $objectId, $params ?? []);
	}

	/**
	 * Match a pattern whose object is found by a unique property, not by id.
	 *
	 * The value in the address is looked up as the unique check compares it:
	 * exactly, and by case. Nothing, or more than one object (values saved
	 * before the property was unique), is no page.
	 *
	 * Such a pattern had the id added at its end before it had a key. That
	 * older address still answers, by sending the visitor to the new one.
	 */
	private function matchKeyedUrl(string $path, CollectionData $collection, string $url, string $key): ?RouteMatch
	{
		$params = $this->capture($path, $url);
		if ($params === null) {
			return $this->matchFormerUrl($path, $collection, $url);
		}

		$value = rawurldecode($params[$key] ?? '');
		if ($this->urlBuilder->keySegment($value) === null) {
			return null;
		}

		try {
			$rows = $this->index->find($collection->id, RowQuery::all()->where($key, $value)->limit(2))->rows;
		} catch (\Throwable) {
			return null;
		}

		$objectId = count($rows) === 1 ? ($rows[0]['id'] ?? '') : '';
		if (!is_string($objectId) || $objectId === '') {
			return null;
		}

		return $this->buildCollectionMatch($collection, $objectId, [$key => $value] + $params);
	}

	/**
	 * The address a keyed pattern's object had when the id was still added to
	 * the pattern: a permanent redirect to the address it has now. Null when
	 * the path is not that older form, or the object has no page.
	 */
	private function matchFormerUrl(string $path, CollectionData $collection, string $url): ?RouteMatch
	{
		$params   = $this->capture($path, $this->urlBuilder->withId($url));
		$objectId = $params['id'] ?? '';
		if ($objectId === '') {
			return null;
		}

		$match = $this->buildCollectionMatch($collection, $objectId, $params ?? []);
		$now   = $match instanceof RouteMatch ? $this->urlBuilder->buildUrl($collection, $match->pageData) : '';

		return $match instanceof RouteMatch && $now !== ''
			? new RouteMatch($match->template, $match->pageData, $match->params, $match->collection, 301, $now)
			: null;
	}

	/**
	 * What a path holds for each placeholder of a pattern, or null when the
	 * path is not of that pattern. One placeholder is one path segment.
	 *
	 * @return array<string,string>|null
	 */
	private function capture(string $path, string $url): ?array
	{
		// Extract field names from the template
		$fields = $this->urlBuilder->extractTemplateFields($url);

		// Convert template to regex: replace {{ field }} with capture groups
		$regex = preg_quote($url, '/');
		$regex = (string)preg_replace('/\\\{\\\{\s*\w+(?:\s*\\\|[^}]*)?\s*\\\}\\\}/', '([^\/]+)', $regex);
		$regex = '/^' . $regex . '$/';

		if (preg_match($regex, $path, $matches) !== 1) {
			return null;
		}

		// Map captured groups to field names
		$params = [];
		foreach ($fields as $i => $field) {
			$params[$field] = $matches[$i + 1] ?? '';
		}

		return $params;
	}

	/**
	 * Build a RouteMatch for a collection URL match.
	 *
	 * @param array<string,string> $params
	 */
	private function buildCollectionMatch(CollectionData $collection, string $objectId, array $params = []): ?RouteMatch
	{
		try {
			$object = $this->objectFetcher->fetchObject($collection->id, $objectId);
		} catch (\Throwable) {
			return null;
		}

		// Use the collection's template (stored in builder/templates/)
		// Collection-URL matches render `pages/{collection.id}.twig`. Same
		// folder as builder-page templates — collection objects ARE pages
		// from a rendering POV, just sourced from a collection rather than a
		// builder-page record. The `templates/` folder stays for non-page
		// templates (snippets, includes that aren't full pages).
		$templatePath = 'pages/' . $collection->id . '.twig';

		return new RouteMatch(
			template: $templatePath,
			pageData: $object->toArrayWithoutPasswords(),
			params: $params,
			collection: $collection->id,
		);
	}

	/**
	 * Check if a route contains dynamic parameters like {id}.
	 */
	private function isDynamicRoute(string $route): bool
	{
		return str_contains($route, '{');
	}

	/**
	 * Try to match a path against a dynamic route pattern.
	 *
	 * @return array<string,string>|null
	 */
	private function matchDynamicRoute(string $path, string $routePattern): ?array
	{
		$pattern = $this->routeToRegex($routePattern);
		$names   = $this->extractParamNames($routePattern);

		if (preg_match($pattern, $path, $matches) !== 1) {
			return null;
		}

		$params = [];
		foreach ($names as $i => $name) {
			$params[$name] = $matches[$i + 1] ?? '';
		}

		return $params;
	}

	/**
	 * Convert a route pattern into a regex.
	 *
	 *   /products/{id}            → /^\/products\/([^\/]+)$/
	 *   /products/{cat}/{id}      → /^\/products\/([^\/]+)\/([^\/]+)$/
	 *   /docs/{slug:.*}           → /^\/docs\/(.*)$/
	 *
	 * Default placeholder constraint is `[^\/]+` (single path segment). A
	 * custom regex after `:` lets a placeholder span slashes (`.*`) or apply
	 * other patterns. Literal segments are preg_quoted.
	 */
	private function routeToRegex(string $route): string
	{
		$route = $this->normalizePath($route);
		// A constraint may hold braces of its own, one level deep: the
		// quantifier of `{year:\d{4}}`.
		$parts = preg_split('/(\{\w+(?::(?:[^{}]|\{[^{}]*\})+)?\})/', $route, -1, PREG_SPLIT_DELIM_CAPTURE);
		if ($parts === false) {
			$parts = [$route];
		}

		$regex = '';
		foreach ($parts as $part) {
			if (preg_match('/^\{\w+(?::(.+))?\}$/', $part, $m) === 1) {
				$constraint = $m[1] ?? '[^\/]+';
				$regex .= '(' . $constraint . ')';
			} else {
				$regex .= preg_quote($part, '/');
			}
		}

		return '/^' . $regex . '$/';
	}

	/**
	 * Extract parameter names from a route pattern. Supports both `{name}`
	 * and `{name:regex}` forms.
	 *
	 * @return list<string>
	 */
	private function extractParamNames(string $route): array
	{
		preg_match_all('/\{(\w+)(?::(?:[^{}]|\{[^{}]*\})+)?\}/', $route, $matches);

		return $matches[1];
	}

	/**
	 * Whether the route contains a catch-all placeholder (`{name:.*}`).
	 * Catch-all routes match across slashes and are sorted to lowest priority
	 * so more-specific patterns get matched first.
	 */
	private function hasCatchAll(string $route): bool
	{
		return preg_match('/\{\w+:\.\*\}/', $route) === 1;
	}

	/**
	 * Build a RouteMatch from a matched PageData.
	 *
	 * The index entry doesn't include the `data` JSON blob (it's not indexed
	 * to keep the index lean), so fetch the full object on match to populate
	 * `page.data.*` for the template.
	 *
	 * @param array<string,string> $params
	 */
	private function buildPageMatch(PageData $page, array $params = []): RouteMatch
	{
		// A template-less page only reaches here from a non-rendering lookup;
		// an empty template says so rather than pointing at `pages/.twig`.
		$templatePath = $page->template === '' ? '' : 'pages/' . $page->template . '.twig';
		$fullPage     = $this->hydratePage($page);

		return new RouteMatch(
			template: $templatePath,
			pageData: $fullPage->toArray(),
			params: $params,
			status: $fullPage->status,
			redirectTo: $fullPage->redirectTo,
		);
	}

	/**
	 * Reload the page from the full object record so non-indexed fields
	 * (e.g. `data`) are present. Merges the full object on top of the index
	 * entry so any field missing from the fetch falls back to indexed values,
	 * and a fetch failure leaves the index-level page intact.
	 */
	private function hydratePage(PageData $page): PageData
	{
		$collectionId = $this->builderConfig->getPagesCollectionId();

		try {
			$object = $this->objectFetcher->fetchObject($collectionId, $page->id);
			$merged = array_merge($page->toArray(), $object->toArrayWithoutPasswords());

			return new PageData($merged);
		} catch (\Throwable) {
			return $page;
		}
	}

	/**
	 * Normalize a URL path: strip query string, drop a trailing index file,
	 * trim trailing slash, ensure leading slash.
	 *
	 * `/blog/index.php` and `/blog/` are the same address — the web server
	 * serves the index file for the directory. Stripping it here means a
	 * static route matches under either spelling, and a dynamic route such
	 * as `/blog/{id}` cannot capture `index.php` as an id.
	 */
	private function normalizePath(string $uri): string
	{
		$path = parse_url($uri, PHP_URL_PATH);
		if (!is_string($path)) {
			$path = '/';
		}

		$path = (string)preg_replace('#/index\.(?:php|html?)$#i', '/', $path);
		$path = rtrim($path, '/');

		if ($path === '') {
			return '/';
		}

		return $path;
	}
}
