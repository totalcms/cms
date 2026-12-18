<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mcp\Tool\Admin;

use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Exception\ToolCallException;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Mcp\Auth\Data\McpPersona;
use TotalCMS\Domain\Mcp\Auth\Service\PersonaContext;
use TotalCMS\Domain\Mcp\Tool\Data\McpToolDefinition;
use TotalCMS\Domain\Mcp\Tool\Data\ToolRequirement;
use TotalCMS\Domain\Mcp\Tool\Service\ToolRegistry;

/**
 * Admin tool family for collection management. Currently ships `create_collection`.
 *
 * Listing collections is handled by the public `list_collections` tool — the
 * admin caller already sees every collection through it (the persona filter
 * passes everything for admin), so a separate admin-only list tool would just
 * be redundant noise on the agent's surface.
 *
 * Delete is intentionally omitted — deleting a collection destroys all its
 * objects (high blast radius). Adding it would require extra safety nets
 * (explicit confirmation, dry-run mode) that aren't worth the cost yet.
 * Operators delete via the admin UI for now.
 *
 * `create_collection` carries a `ToolRequirement` (Phase 4) alongside
 * `access: 'admin'`: the requirement doesn't loosen the base persona gate (an
 * ADMIN-only tool stays hidden from AUTHENTICATED unless requires is
 * satisfied — access: 'authenticated' would short-circuit tools/list
 * visibility BEFORE requires is ever consulted, see
 * McpToolDefinition::isVisibleTo()), it EXTENDS it: an AUTHENTICATED caller
 * whose access-group grants collectionsMeta 'create' for the target id also
 * sees and can call this tool — mirrors the REST `/api/collections` group
 * gate.
 *
 * That grant does not cover the registration settings: `publicRegistration`
 * and `registrationGroups` are refused in `extra` unless the caller is ADMIN,
 * as CollectionMetaAccessMiddleware refuses them over REST. Otherwise a
 * grantee could create an auth collection open to registration that hands
 * registrants a group of its choosing. The auth pages are refused for the
 * same reason: they decide where people type their passwords.
 */
readonly class CollectionTools
{
	public function __construct(
		private CollectionSaver $saver,
		private PersonaContext $personaContext,
	) {
	}

	public function register(ToolRegistry $registry): void
	{
		$registry->register(new McpToolDefinition(
			name: 'create_collection',
			description: 'Create a new collection. Required: id (slug) + schema (existing schema id). Optional extra: name, url, description, category, prettyUrl, sortBy, groups, publicOperations, mcp settings, properties (field overrides keyed by property name, e.g. {"price": {"label": "Cost"}}); publicRegistration, registrationGroups, loginPage, forgotPasswordPage and resetPasswordPage: admin callers only. Errors if the id already exists. Change settings later with update_collection.',
			access: 'admin',
			handler: $this->createHandler(...),
			inputSchema: [
				'type'                 => 'object',
				'required'             => ['id', 'schema'],
				'additionalProperties' => false,
				'properties'           => [
					'id' => [
						'type'        => 'string',
						'description' => 'Collection id (slug-form). Must be unique across the site.',
						'examples'    => ['reviews', 'team', 'press-releases'],
					],
					'schema' => [
						'type'        => 'string',
						'description' => 'Existing schema id this collection should use. Discover via list_schemas.',
						'examples'    => ['review', 'auth', 'blog'],
					],
					'extra' => [
						// Accept either an object (with extra fields) or an empty array.
						// mcp/sdk ~0.5's SchemaValidator::convertDataForValidator() only
						// converts non-empty assoc arrays to stdClass — JSON `{}` arrives
						// as PHP `[]` and would fail strict `type: object` validation.
						// `oneOf` lets MCP clients (e.g. Inspector) submit empty {} OR [].
						// The handler tolerates both shapes server-side.
						'oneOf' => [
							['type' => 'object'],
							['type' => 'array', 'maxItems' => 0],
						],
						'description' => 'Optional additional collection fields: name (display label), url (pattern with {id} placeholders), description, category, prettyUrl (bool), sortBy (the admin table default sort, e.g. -date,title), groups (array), publicOperations (array), mcp (object), properties (object: field overrides keyed by property name); publicRegistration (bool), registrationGroups (array), loginPage, forgotPasswordPage and resetPasswordPage (paths on this site): admin callers only.',
						'default'     => new \stdClass(),
					],
				],
			],
			annotations: new ToolAnnotations(
				title: 'Create Collection',
				readOnlyHint: false,
				destructiveHint: false,
				idempotentHint: false,
				openWorldHint: false,
			),
			requires: new ToolRequirement(domain: 'collections-meta', operation: 'create', collectionArg: 'id'),
		));
	}

	/**
	 * @param array<string,mixed> $extra
	 *
	 * @return array<string,mixed>
	 */
	public function createHandler(string $id, string $schema, array $extra = []): array
	{
		if ($this->personaContext->current() !== McpPersona::ADMIN
			&& array_intersect(CollectionData::ADMIN_ONLY_SETTINGS, array_keys($extra)) !== []) {
			throw new ToolCallException('Only admin callers may set publicRegistration, registrationGroups, loginPage, forgotPasswordPage or resetPasswordPage.');
		}

		$data           = $extra;
		$data['id']     = $id;
		$data['schema'] = $schema;

		try {
			$collection = $this->saver->saveCollection($data);
		} catch (\DomainException|\UnexpectedValueException $e) {
			throw new ToolCallException(sprintf(
				'Could not create collection "%s": %s',
				$id,
				$e->getMessage(),
			), $e->getCode(), $e);
		}

		return $collection->toArray();
	}
}
