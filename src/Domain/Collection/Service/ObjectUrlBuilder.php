<?php

namespace TotalCMS\Domain\Collection\Service;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;
use TotalCMS\Domain\Storage\Sqlite\TableLayoutFactory;

/**
 * Builds object URLs with support for Twig-like template syntax.
 *
 * Allows collection URLs to contain templates like:
 * /campsites/{{ region }}/{{ county | slug | lower }}/{{ id }}
 *
 * Supports filters: slug, lower, upper, trim
 *
 * One placeholder is the key: the value the object is found by when the
 * address is requested. It is `{id}` in most patterns. A pattern without
 * `{id}` that names a unique text property, as in `/@{handle}`, is keyed on
 * that property ({@see keyOf()}): the address holds the value itself, an
 * object without a value has no address, and no id is added. A pattern with
 * neither gets the id added at its end, as it always has.
 */
readonly class ObjectUrlBuilder
{
	public function __construct(
		private SchemaFetcher $schemaFetcher,
		private TableLayoutFactory $layouts,
	) {
	}

	/**
	 * Build the URL for an object, supporting template syntax.
	 *
	 * Templated URLs (containing `{id}` / `{{ id }}` placeholders) are always
	 * rendered as pretty URLs — the `prettyUrl` flag is ignored for them. A
	 * `?id=` form can't meaningfully embed placeholders, so writing a template
	 * and leaving the flag off would silently produce broken URLs.
	 *
	 * For non-templated URLs (plain prefixes like `/blog`), the `prettyUrl`
	 * flag still chooses between `/blog/{id}` (true) and `/blog?id={id}` (false).
	 *
	 * @param CollectionData $collectionData The collection configuration
	 * @param array<string,mixed> $object The object data (must include 'id')
	 *
	 * @return string The rendered URL
	 */
	public function buildUrl(CollectionData $collectionData, array $object): string
	{
		// Accept either Slim-style `{id}` or Twig-style `{{ id }}` placeholders
		// in the stored URL. Normalize once here so everything downstream sees
		// the canonical Twig form.
		$url = $this->normalizeUrlPattern($collectionData->url);

		if ($url === '') {
			return '';
		}

		$id = (string)($object['id'] ?? '');

		// Templated URLs are implicitly pretty — the presence of placeholders is
		// the user's declaration of intent. Render the template regardless of
		// the `prettyUrl` flag.
		if ($this->isTemplateUrl($url)) {
			$key = $this->keyIn($url, $collectionData->schema);
			if ($key !== null) {
				// Found by a unique property: its value is the address, and
				// an object without one has no page.
				$segment = $this->keySegment($object[$key] ?? null);

				return $segment === null ? '' : $this->renderUrlTemplate($url, $object, $key, $segment);
			}

			// Auto-append {{ id }} if not present in template
			if (!$this->containsIdTemplate($url)) {
				$url = $this->withId($url);
			}

			return $this->renderUrlTemplate($url, $object);
		}

		// Non-templated URL — respect the `prettyUrl` flag.
		if (!$collectionData->prettyUrl) {
			return sprintf('%s?id=%s', $url, $id);
		}

		return sprintf('%s/%s', CollectionData::prettyUrlBase($url), $id);
	}

	/**
	 * The unique property a collection's URL finds its object by, or null
	 * when that is the id.
	 *
	 * It is the id for a plain prefix, for a pattern that has `{id}`, and for
	 * a pattern none of whose placeholders can be a key. A property can be a
	 * key when the schema marks it `unique` and its values are plain text the
	 * collection can look up: the unique check and the router then compare
	 * the same way, exactly and by case, so one address is never two objects.
	 * The first such placeholder is the key; the others stay decoration.
	 */
	public function keyOf(CollectionData $collection): ?string
	{
		$url = $this->normalizeUrlPattern($collection->url);

		return $this->isTemplateUrl($url) ? $this->keyIn($url, $collection->schema) : null;
	}

	/**
	 * A key's value as one segment of an address, or null for a value that
	 * has no address: nothing, or text that cannot be one segment.
	 */
	public function keySegment(mixed $value): ?string
	{
		if (!is_string($value) || $value === '' || $value === '.' || $value === '..' || str_contains($value, '/')) {
			return null;
		}

		return rawurlencode($value);
	}

	/**
	 * The pattern with the id at its end: what a pattern with no key is
	 * routed as, and what a keyed pattern was routed as before it had a key.
	 *
	 * @param string $url a normalized pattern
	 */
	public function withId(string $url): string
	{
		return rtrim($url, '/') . '/{{ id }}';
	}

	/**
	 * @param string $url a normalized pattern with placeholders
	 */
	private function keyIn(string $url, string $schemaId): ?string
	{
		if ($this->containsIdTemplate($url)) {
			return null;
		}

		try {
			$schema = $this->schemaFetcher->fetchSchema($schemaId);
			$layout = $this->layouts->forSchema($schema);
		} catch (\Throwable) {
			return null;
		}

		foreach ($this->extractTemplateFields($url) as $field) {
			$unique = ($schema->properties[$field]['unique'] ?? false) === true;
			if ($unique && $layout->isFilterable($field) && $layout->kind($field) === ColumnKind::Text) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * Convert any Slim-style `{name}` placeholders in a URL pattern to
	 * Twig-style `{{ name }}`. Lets users type either form in the collection
	 * URL field; both produce identical URL building and routing.
	 */
	public function normalizeUrlPattern(string $url): string
	{
		// Skip URLs already using Twig syntax — replacing `{name}` inside
		// `{{ name }}` would corrupt the pattern.
		if (str_contains($url, '{{')) {
			return $url;
		}

		return (string)preg_replace('/\{(\w+)\}/', '{{ $1 }}', $url);
	}

	/**
	 * Render a URL template with object data.
	 * Supports basic Twig-like syntax: {{ field }} and {{ field | filter | filter }}
	 * All values are automatically slugified for URL safety unless 'raw' filter is used.
	 * Available filters: lower, upper, trim, raw (skip auto-slugify).
	 *
	 * @param string $template The URL template
	 * @param array<string,mixed> $data The object data
	 * @param string|null $key The placeholder the object is found by, when it is not the id
	 * @param string $segment What that placeholder prints: its value as it is, so the router finds it again
	 *
	 * @return string The rendered URL
	 */
	private function renderUrlTemplate(string $template, array $data, ?string $key = null, string $segment = ''): string
	{
		// Match {{ field }} or {{ field | filter | filter }}
		return (string)preg_replace_callback(
			'/\{\{\s*(\w+)(\s*\|[^}]*)?\s*\}\}/',
			function (array $matches) use ($data, $key, $segment): string {
				$field   = $matches[1];
				$filters = isset($matches[2]) ? trim($matches[2]) : '';

				// The key is never changed on its way into the address: a
				// slug or a filter would make it a value nothing is saved as.
				if ($field === $key) {
					return $segment;
				}

				// Get the value from data
				$value = $data[$field] ?? '';

				// Convert to string
				$value = is_array($value) ? '' : (string)$value;

				// Check for 'raw' filter which skips auto-slugify
				$skipSlugify = str_contains($filters, 'raw');

				// Apply explicit filters if present
				if ($filters !== '') {
					$value = $this->applyFilters($value, $filters);
				}

				// Always slugify for URL safety (unless raw filter was used)
				if (!$skipSlugify) {
					return $this->slugify($value);
				}

				return $value;
			},
			$template
		);
	}

	/**
	 * Apply Twig-like filters to a value.
	 * Note: 'raw' filter is handled separately and skips auto-slugify.
	 *
	 * @param string $value The value to filter
	 * @param string $filterString Filters like "| lower | trim"
	 *
	 * @return string The filtered value
	 */
	private function applyFilters(string $value, string $filterString): string
	{
		// Parse filters: "| lower | trim" -> ['lower', 'trim']
		$filters = array_filter(array_map(trim(...), explode('|', $filterString)));

		foreach ($filters as $filter) {
			$value = match ($filter) {
				'lower' => strtolower($value),
				'upper' => strtoupper($value),
				'trim'  => trim($value),
				'raw'   => $value, // No-op, handled separately for skip-slugify flag
				default => $value,
			};
		}

		return $value;
	}

	/**
	 * Convert a string to a URL-friendly slug.
	 */
	private function slugify(string $text): string
	{
		// Convert to lowercase
		$text = strtolower($text);

		// Replace non-alphanumeric characters with hyphens
		$text = (string)preg_replace('/[^a-z0-9]+/', '-', $text);

		// Remove leading/trailing hyphens
		return trim($text, '-');
	}

	/**
	 * Check if a URL string contains Twig template syntax.
	 */
	public function isTemplateUrl(string $url): bool
	{
		return str_contains($url, '{{');
	}

	/**
	 * Check if a rendered URL has empty segments (indicates missing data).
	 *
	 * Empty segments appear as // in the URL path.
	 */
	public function hasEmptySegments(string $url): bool
	{
		// Match consecutive slashes (empty segment)
		return (bool)preg_match('#//+#', $url);
	}

	/**
	 * Extract field names from a Twig template string.
	 *
	 * @param string $template The Twig template string
	 *
	 * @return array<string> Field names found in template
	 */
	public function extractTemplateFields(string $template): array
	{
		$fields = [];

		// Match {{ fieldName }} or {{ fieldName | filter | filter }}
		if (preg_match_all('/\{\{\s*(\w+)(?:\s*\|[^}]*)?\s*\}\}/', $template, $matches)) {
			$fields = array_unique($matches[1]);
		}

		return array_values($fields);
	}

	/**
	 * Validate a URL template against schema index and required fields.
	 *
	 * Returns information about fields that may cause issues:
	 * - notIndexed: Fields not in schema index (won't be available in sitemap/RSS)
	 * - notRequired: Fields not marked as required (may be empty, causing broken URLs).
	 *   The key is never listed: an object without its key has no page, by design.
	 * - notKey: Unique fields that cannot be the key (their values are not plain
	 *   text), in a pattern that has no key, so the id is added at its end.
	 *
	 * @param string $urlTemplate The URL template string
	 * @param string $schemaId The schema ID to check against
	 *
	 * @return array{notIndexed: array<string>, notRequired: array<string>, notKey: array<string>}
	 */
	public function validateTemplateFields(string $urlTemplate, string $schemaId): array
	{
		$result = [
			'notIndexed'  => [],
			'notRequired' => [],
			'notKey'      => [],
		];

		$urlTemplate    = $this->normalizeUrlPattern($urlTemplate);
		$templateFields = $this->extractTemplateFields($urlTemplate);
		$key            = $this->keyIn($urlTemplate, $schemaId);
		$hasId          = $this->containsIdTemplate($urlTemplate);

		try {
			$schema = $this->schemaFetcher->fetchSchema($schemaId);
		} catch (\Exception) {
			// Schema not found, can't validate
			return $result;
		}

		// 'id' is always available and required
		$templateFields = array_filter($templateFields, fn (string $f): bool => $f !== 'id');

		foreach ($templateFields as $field) {
			if (!$schema->lists($field)) {
				$result['notIndexed'][] = $field;
			}
			if ($field !== $key && !in_array($field, $schema->required, true)) {
				$result['notRequired'][] = $field;
			}
			if ($key === null && !$hasId && ($schema->properties[$field]['unique'] ?? false) === true) {
				$result['notKey'][] = $field;
			}
		}

		return $result;
	}

	/**
	 * Check if URL template contains an id reference.
	 */
	private function containsIdTemplate(string $url): bool
	{
		// Check for {{ id }} with optional whitespace
		return (bool)preg_match('/\{\{\s*id\s*(?:\|[^}]*)?\}\}/', $url);
	}
}
