<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\Table;

use TotalCMS\Domain\Auth\Access\Service\AccessControlService;
use TotalCMS\Domain\Auth\Login\Service\ImpersonationServiceInterface;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\ObjectUrlBuilder;
use TotalCMS\Domain\Query\Data\QueryResult;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Domain\Twig\Service\TwigEngine;

/**
 * Renders admin table rows for collection query results.
 *
 * Enriches query results with collection/schema context
 * and renders each row via the internal Twig template.
 */
readonly class AdminTableRenderer
{
	public function __construct(
		private TwigEngine $twigEngine,
		private CollectionFetcher $collectionFetcher,
		private SchemaFetcher $schemaFetcher,
		private ObjectUrlBuilder $objectUrlBuilder,
		private AccessControlService $accessControl,
		private PhpSession $session,
		private CardSummary $cardSummary,
		private ImpersonationServiceInterface $impersonation,
		private StarColumn $starColumn,
	) {
	}

	/**
	 * Render query results as admin table rows with an optional HTMX sentinel.
	 *
	 * @param array<string,string> $params  Query parameters (must include _collection)
	 * @param string               $baseUrl Full base URL for pagination links
	 *
	 * @throws \RuntimeException If _collection is missing or collection not found
	 */
	public function render(
		QueryResult $result,
		array $params,
		string $baseUrl,
	): string {
		$collection = $params['_collection'] ?? '';
		if ($collection === '') {
			throw new \RuntimeException('The "_collection" parameter is required for table format.');
		}

		$collectionData = $this->collectionFetcher->fetchCollection($collection);
		if (!$collectionData instanceof CollectionData) {
			throw new \RuntimeException("Collection '{$collection}' not found.");
		}

		$schemaData    = $this->schemaFetcher->fetchSchema($collectionData->schema);
		$labelSingular = $collectionData->labelSingular !== '' ? $collectionData->labelSingular : 'Object';
		$collectionUrl = $collectionData->url;

		// A column carries the inline-edit pencil only when the field type
		// supports it AND this user may inline-edit this collection at all —
		// the same question AdminCellAction enforces on the round trip, so the
		// pencil is never shown for an edit that would come back 403.
		$currentUserId     = (string)($this->session->get(SessionKeys::AUTH_USER) ?? '');
		$userMayInlineEdit = $this->accessControl->canInlineEdit($currentUserId, $collection);

		// Build columns array from what a listing returns
		$columns = [];
		foreach ($schemaData->listed() as $property) {
			$type      = $this->getPropertyType($schemaData, $property);
			$columns[] = [
				'name'     => $property,
				'type'     => $type,
				'editable' => InlineEditable::allows($schemaData->properties[$property] ?? []) && $userMayInlineEdit,
				// The sub-field a card cell leads with; null falls back to a join
				'summary'  => $type === 'card' ? $this->cardSummary->field($schemaData->properties[$property] ?? []) : null,
				// A review's own value, drawn as that many stars
				'stars'    => $this->starColumn->applies($collection, $property),
			];
		}

		// Asked once for the table; each row then answers for its own user.
		$offersImpersonate = $this->impersonation->offeredIn($collectionData);

		$html = '';
		foreach ($result->items as $item) {
			$objectUrl = '';
			if ($collectionUrl !== '') {
				$objectUrl = $this->objectUrlBuilder->buildUrl($collectionData, $item);
			}

			$html .= $this->twigEngine->render('admin/collection/table-row.twig', [
				'object'         => $item,
				'_collection'    => $collection,
				'_columns'       => $columns,
				'_labelSingular' => $labelSingular,
				'_collectionUrl' => $collectionUrl,
				'_objectUrl'     => $objectUrl,
				'_impersonate'   => $offersImpersonate
					&& $this->impersonation->canTarget($collection, (string)($item['id'] ?? ''), $item['groups'] ?? null),
			]);
		}

		// Build sentinel <tr> for next page if there are more results
		if ($result->hasMore()) {
			$nextParams             = $params;
			$nextParams['format']   = 'table';
			$nextParams['offset']   = (string)$result->nextOffset();
			$nextParams['limit']    = (string)$result->limit;
			$sentinelUrl            = $baseUrl . '?' . http_build_query($nextParams);
			$colspan                = (string)(count($columns) + 1);
			$html .= '<tr class="htmx-sentinel" hx-get="' . htmlspecialchars($sentinelUrl) . '" hx-trigger="revealed" hx-swap="outerHTML">';
			$html .= '<td colspan="' . $colspan . '"><span class="loading-dots"></span></td>';
			$html .= '</tr>';
		}

		return $html;
	}

	/**
	 * Determine the property type from schema definition.
	 */
	private function getPropertyType(SchemaData $schemaData, string $property): string
	{
		if (isset($schemaData->properties[$property])) {
			$propertyData = $schemaData->properties[$property];
			if (isset($propertyData['type'])) {
				return $propertyData['type'];
			}
			if (isset($propertyData['$ref'])) {
				return basename((string)$propertyData['$ref'], '.json');
			}
		}

		return 'string';
	}
}
