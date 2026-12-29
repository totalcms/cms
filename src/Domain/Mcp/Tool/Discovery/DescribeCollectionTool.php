<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mcp\Tool\Discovery;

use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Exception\ToolCallException;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Data\OwnerScope;
use TotalCMS\Domain\Mcp\Auth\Service\PersonaContext;
use TotalCMS\Domain\Mcp\Content\Service\McpSchemaResolver;
use TotalCMS\Domain\Mcp\Tool\Data\McpToolDefinition;
use TotalCMS\Domain\Mcp\Tool\Service\MediaMetaEdit;
use TotalCMS\Domain\Mcp\Tool\Service\ToolRegistry;
use TotalCMS\Domain\Property\Service\MediaMetaPolicy;

/**
 * `describe_collection(collection)` — the detail layer in the three-step
 * discovery workflow:
 *
 *   1. `list_collections`     — what collections exist? (lean overview)
 *   2. `describe_collection`  — what's IN this collection? (per-property detail)
 *   3. `query_collection` / `search_collection` / `get_object` — actual data
 *
 * Splitting list and describe keeps the discovery cost proportional to what
 * the agent actually drills into. For a 44-collection site, `list_collections`
 * pays ~6 KB once; each `describe_collection` call adds ~1.5 KB only for the
 * collections the agent cares about. The fat-list alternative pays ~50 KB
 * upfront regardless of usage.
 *
 * The `properties[]` array includes every exposed property (not just the
 * filterable ones) — non-indexed properties appear with `filterable: false`
 * and `sortable: false` so the agent learns they exist on objects but knows
 * to fetch them via `get_object` rather than try to filter on them.
 *
 * **Group-gated, reuses the existing deny path (Task 10b).** Metadata-only
 * (schema/property shape, never object content), so — like list_collections —
 * this declares no ToolRequirement (no separate OAuth scope wall, no
 * call-time-guard logging). Unlike list_collections it targets a single
 * named collection, so "filter" here means extending the accessibility
 * check it already has (isAccessibleTo, below) with the same
 * PersonaContext::canReadCollection() group-grant rule (public-collection
 * carve-out included), reusing the SAME existing "not available" error —
 * no new error shape.
 */
readonly class DescribeCollectionTool
{
	public function __construct(
		private McpSchemaResolver $schemaResolver,
		private PersonaContext $personaContext,
	) {
	}

	public function register(ToolRegistry $registry): void
	{
		$registry->register(new McpToolDefinition(
			name: 'describe_collection',
			description: $this->description(),
			access: 'public',
			handler: $this->handler(...),
			inputSchema: $this->inputSchema(),
			annotations: new ToolAnnotations(
				title: 'Describe Collection',
				readOnlyHint: true,
				destructiveHint: false,
				idempotentHint: true,
				openWorldHint: false,
			),
			outputSchema: $this->outputSchema(),
		));
	}

	/**
	 * @return array<string,mixed>
	 */
	private function outputSchema(): array
	{
		return [
			'type'                 => 'object',
			'required'             => ['id', 'access', 'total_objects', 'properties'],
			'additionalProperties' => false,
			'properties'           => [
				'id'            => ['type' => 'string'],
				'description'   => ['type' => ['string', 'null'], 'description' => 'Collection-level mcp.description, falling back to the schema description.'],
				'url_pattern'   => ['type' => 'string', 'description' => 'URL template for objects, e.g. "/blog/{id}". Empty string when no pattern is configured.'],
				'access'        => ['type' => 'string', 'enum' => ['admin', 'apikey', 'authenticated', 'public'], 'description' => 'Persona that can query this collection.'],
				'total_objects' => ['type' => 'integer'],
				'ownership'     => ['type' => ['string', 'null'], 'description' => 'Set when the collection limits the caller to their own objects, or has fields only the site sets: what the caller sees and may change.'],
				'properties'    => [
					'type'        => 'array',
					'description' => 'One entry per exposed property (mcp.expose:false fields are stripped). Per-property mcp.description is surfaced here when set.',
					'items'       => [
						'type'                 => 'object',
						'required'             => ['name', 'type', 'indexed', 'filterable', 'sortable'],
						'additionalProperties' => false,
						'properties'           => [
							'name'        => ['type' => 'string'],
							'type'        => ['type' => 'string', 'description' => 'Schema field type (text, number, date, toggle, etc.).'],
							'description' => ['type' => ['string', 'null'], 'description' => 'Resolved property description — mcp.description → help → label.'],
							'indexed'     => ['type' => 'boolean', 'description' => 'True when the property appears in query/search results. False = available via get_object only.'],
							'filterable'  => ['type' => 'boolean'],
							'sortable'    => ['type' => 'boolean'],
						],
					],
				],
			],
		];
	}

	/**
	 * @return array<string,mixed>
	 */
	public function handler(string $collection): array
	{
		$collectionData = $this->personaContext->exposedCollection($collection, 'describe');
		if (!$this->personaContext->canReadCollection($collection, $collectionData)) {
			throw new ToolCallException(sprintf(
				'Collection "%s" is not available to the current caller. Use list_collections to see what you can describe.',
				$collection,
			));
		}

		$cfg = $this->schemaResolver->forCollection($collectionData);

		return [
			'id'            => $collectionData->id,
			'description'   => $cfg['description'],
			'url_pattern'   => $collectionData->url,
			'access'        => $cfg['access'],
			'total_objects' => max(0, $collectionData->totalObjects),
			'ownership'     => $this->ownership($collection, $collectionData),
			'properties'    => array_map($this->withMediaHint(...), $this->schemaResolver->describeProperties($collectionData)),
		];
	}

	/**
	 * An image, file, gallery or depot property says how to edit its
	 * metadata over MCP, since its file cannot be written.
	 *
	 * @param array<string,mixed> $property
	 *
	 * @return array<string,mixed>
	 */
	private function withMediaHint(array $property): array
	{
		$type = (string)($property['type'] ?? '');
		if (MediaMetaPolicy::editableKeys($type) === []) {
			return $property;
		}

		$hint                    = 'Put a file here with attach_file_from_url and take one off with remove_file; edit the uploaded file\'s metadata with patch_object as ' . MediaMetaEdit::hint($type) . '.';
		$property['description'] = trim(($property['description'] ?? '') . ' ' . $hint);

		return $property;
	}

	/**
	 * A sentence telling the agent up front what the caller may see and
	 * change here, so it does not learn the limits one refusal at a time.
	 */
	private function ownership(string $collection, CollectionData $collectionData): ?string
	{
		$sentences = [];
		$scope     = $this->personaContext->readScope($collection, $collectionData);
		if ($scope->owner instanceof OwnerScope) {
			$sentences[] = $scope->published
				? 'You see your own objects (drafts included) and everyone else\'s published ones, and you can edit only your own.'
				: 'You see and edit only your own objects.';
			$sentences[] = sprintf('New objects are recorded as yours in "%s".', $scope->owner->property);
		}

		$siteFields = array_diff($this->personaContext->fieldsSetBySite($collection), [$scope->owner?->property]);
		if ($siteFields !== []) {
			$sentences[] = sprintf('The site sets these fields itself; values you send for them are ignored: %s.', implode(', ', $siteFields));
		}

		return $sentences === [] ? null : implode(' ', $sentences);
	}

	private function description(): string
	{
		return implode(' ', [
			'Describe one collection in detail. Returns the collection metadata plus a properties array — each entry is a property with its type, description, and indexed/filterable/sortable flags.',
			'Call list_collections first to find a collection id, then describe_collection to see what is queryable inside it.',
			'`indexed: true` means the property appears in query_collection / search_collection results (and may be filterable/sortable). `indexed: false` means the property exists on objects but is not returned by query/search — retrieve it through get_object instead.',
		]);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function inputSchema(): array
	{
		return [
			'type'                 => 'object',
			'required'             => ['collection'],
			'additionalProperties' => false,
			'properties'           => [
				'collection' => [
					'type'        => 'string',
					'description' => 'Collection id (slug-form). Use list_collections to discover available collections.',
					'examples'    => ['blog', 'products', 'team'],
				],
			],
		];
	}
}
