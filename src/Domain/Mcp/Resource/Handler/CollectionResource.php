<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mcp\Resource\Handler;

use Mcp\Server\Exception\ToolCallException;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Mcp\Auth\Data\McpPersona;
use TotalCMS\Domain\Mcp\Auth\Service\PersonaContext;
use TotalCMS\Domain\Mcp\Content\Service\McpObjectShaper;
use TotalCMS\Domain\Mcp\Content\Service\McpSchemaResolver;

/**
 * Handler for `resources/read tcms://{collection}/`.
 *
 * Returns the collection's most-recent items as a JSON resource body. Caps
 * output at 50 items and emits a `truncated` flag + pointer to `query_collection`
 * when the collection holds more than that. Persona check + field-expose
 * stripping mirror QueryCollectionTool so the resource surface and tool
 * surface stay consistent.
 *
 * **Group-authority read gate (Task 10, corrected Task 10b).** A resource
 * read is a bulk-browse surface: an AUTHENTICATED caller must pass
 * PersonaContext::canReadCollection($collection) — their access groups grant
 * `read` on $collection, OR $collection's `mcp.access` is `'public'` — or the
 * whole read is denied, not just its drafts. ADMIN is unaffected
 * (canReadCollection() always true for ADMIN); PUBLIC_ is unaffected (the
 * check only runs for AUTHENTICATED; PUBLIC_ never reaches an
 * `'authenticated'`-exposed collection at all via the isAccessibleTo() check
 * above it).
 *
 * Task 10 originally gated this with PersonaContext::canReadDrafts(), which
 * has NO public-collection carve-out — an AUTHENTICATED caller without a
 * group grant was denied even on a `mcp.access: 'public'` collection that an
 * ANONYMOUS caller could read freely (a privilege inversion: authenticating
 * reduced reach). Task 10b's canReadCollection() is the fix, and is now the
 * single home for this exact rule — also used by query_collection/get_object/
 * search_collection's call-time guard and by McpResourceDefinition::
 * authorizedFor() below.
 *
 * Mounted into ResourceRegistry by CollectionResourceRegistrar (Task A6); this
 * class never registers itself.
 */
readonly class CollectionResource
{
	private const int MAX_ITEMS = 50;

	public function __construct(
		private CollectionFetcher $collectionFetcher,
		private IndexReader $indexReader,
		private McpSchemaResolver $schemaResolver,
		private McpObjectShaper $shaper,
		private PersonaContext $personaContext,
	) {
	}

	/**
	 * @return array<string,mixed> Flat resource content: {text, mimeType} — the SDK wraps it
	 */
	public function read(string $collection): array
	{
		$collectionData = $this->collectionFetcher->fetchCollection($collection);
		if (!$collectionData instanceof CollectionData) {
			throw new ToolCallException(\sprintf(
				'Collection "%s" not found. Use list_collections to see available collections.',
				$collection,
			));
		}

		$persona = $this->personaContext->current();
		if (!$this->schemaResolver->isAccessibleTo($collectionData, $persona->value, $this->personaContext->getLimitedKey() instanceof ApiKeyData)) {
			throw new ToolCallException(\sprintf(
				'Resource tcms://%s/ is not accessible to this caller. Use list_collections to see available collections.',
				$collection,
			));
		}

		// AUTHENTICATED callers must additionally hold `read` on this specific
		// collection per their resolved access-group authority — UNLESS the
		// collection is `mcp.access: 'public'` (canReadCollection()'s carve-out;
		// see class docblock) — same message as the mcp.access denial above
		// (existing idiom: opaque "not accessible", no separate error shape for
		// "access-group denied" vs "mcp.access denied"). ADMIN and PUBLIC_
		// never reach this branch.
		if ($persona === McpPersona::AUTHENTICATED && !$this->personaContext->canReadCollection($collection, $collectionData)) {
			throw new ToolCallException(\sprintf(
				'Resource tcms://%s/ is not accessible to this caller. Use list_collections to see available collections.',
				$collection,
			));
		}

		$index = $this->indexReader->fetchIndex($collection);
		$items = $index->objects->all();

		// Only what the caller's read scope allows (PersonaContext::readScope()):
		// everything for ADMIN and a group grant on an unowned collection;
		// a member's own objects (plus published ones when the collection is
		// public) on an owned collection; published objects for everyone else.
		// Deliberately NOT canReadCollection(): an AUTHENTICATED caller with
		// no grant reaches this line when the collection is mcp.access:'public',
		// and still sees no drafts.
		$items = $this->personaContext->readScope($collection, $collectionData)->filter($items);

		// `total` is intentionally the post-filter count — it reflects what
		// the persona can see, not the raw index size. Public callers see
		// `total: 55` for a 60-item collection with 5 drafts.
		$total      = count($items);
		$truncated  = $total > self::MAX_ITEMS;
		$displayed  = array_slice($items, 0, self::MAX_ITEMS);

		foreach ($displayed as $idx => $item) {
			$item              = $this->shaper->shape($item, $collectionData, null);
			$displayed[$idx]   = $item;
		}

		$payload = [
			'items'     => $displayed,
			'total'     => $total,
			'truncated' => $truncated,
		];
		if ($truncated) {
			$payload['hint'] = \sprintf(
				'Showing %d of %d items. Call query_collection({name: "%s", ...}) with filters or paging for the rest.',
				self::MAX_ITEMS,
				$total,
				$collection,
			);
		}

		$json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
		if ($json === false) {
			throw new \RuntimeException('Failed to encode resource payload.');
		}

		// Flat {text, mimeType} — NOT a {contents: [...]} envelope. The SDK
		// builds the ReadResourceResult itself; returning a pre-built one made
		// it the *text* of the SDK's own envelope, burying the payload two
		// levels deep. See ResourceResultFormatter::format().
		return [
			'text'     => $json,
			'mimeType' => 'application/json',
		];
	}
}
