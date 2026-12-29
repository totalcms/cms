<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mcp\Tool\Admin;

use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Exception\ToolCallException;
use TotalCMS\Domain\Auth\Access\Exception\AccessDeniedException;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Mcp\Auth\Service\PersonaContext;
use TotalCMS\Domain\Mcp\Content\Service\McpSchemaResolver;
use TotalCMS\Domain\Mcp\Tool\Data\McpToolDefinition;
use TotalCMS\Domain\Mcp\Tool\Data\ToolRequirement;
use TotalCMS\Domain\Mcp\Tool\Service\MediaMetaEdit;
use TotalCMS\Domain\Mcp\Tool\Service\ToolRegistry;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectPatcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectWriteGate;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Admin tool family for collection object CRUD.
 *
 * Ships `create_object`, `update_object`, and `patch_object` as the
 * operator's MCP-side surface for writing content. The handlers are thin
 * wrappers around the same `ObjectSaver` / `ObjectPatcher` services the admin form save and REST API call into, so
 * schema validation, slug generation, event dispatch (object.created /
 * object.updated → index rebuild, cache invalidation, dataview refresh),
 * and `processBeforeSave` property actions all fire for free.
 *
 * `update_object` and `patch_object` both merge the provided top-level
 * fields over the stored object (REST PATCH semantics via ObjectPatcher).
 * update_object used to be a full replace, which was a data-loss hazard for
 * agents: any field an agent failed to carry forward silently reverted to
 * its schema default — and agents cannot carry binary values or passwords
 * at all. The two names remain because connected clients call both.
 *
 * Binary fields are checked at the PAYLOAD level, not the schema level: a
 * collection that merely *contains* an image / file / gallery / depot field
 * can still be written. Files come and go through their own tools
 * ({@see FileTools}: attach_file_from_url, remove_file), so create_object
 * refuses a value in a binary field. update_object / patch_object take a
 * metadata edit there instead — alt text, a credit, tags, a focal point, a
 * download label — merged over the uploaded file by {@see MediaMetaEdit}; the
 * file itself never changes. Omitted, the field keeps its value.
 *
 * Card and deck fields are allowed at the top level even though they
 * can nest binary fields, because most of the time they don't. If
 * someone submits nonsense into a nested image field, the property
 * factory's existing validation catches it.
 *
 * Delete is intentionally omitted — destructive, no undo, and the
 * existing admin UI / REST DELETE already covers it. Adding it through
 * MCP needs explicit dry-run + confirmation patterns that aren't worth
 * the cost yet.
 *
 * All three tools keep `access: 'admin'` but ALSO carry a `ToolRequirement`
 * (Phase 4): the requirement doesn't loosen the base persona gate (an
 * ADMIN-only tool stays hidden from AUTHENTICATED unless requires is
 * satisfied — access: 'authenticated' would short-circuit tools/list
 * visibility BEFORE requires is ever consulted, see
 * McpToolDefinition::isVisibleTo()), it EXTENDS it: an AUTHENTICATED caller
 * whose access-group grants create/update on the target collection also sees
 * and can call the matching tool — mirrors the REST `/api/objects` group
 * gate. `patch_object` maps to the 'update' operation, same as
 * `update_object`.
 *
 * **Exposure-gated (final review fix).** `McpServerFactory::guardHandler()`
 * only checks scope + access-group grant for objects/create and
 * objects/update — unlike objects/read, it has no exposure carve-out to
 * apply, so an ungated write tool would let a caller with a broad group
 * grant (e.g. `collections.all: true`) write into a collection the operator
 * never turned on for MCP at all (`mcp.access` defaults to `'admin'`). Each
 * handler below calls `requireExposed()` first — same
 * `McpSchemaResolver::isAccessibleTo()` check the read tools run — before
 * doing anything else. ADMIN is unaffected (`isAccessibleTo()` always
 * returns true for it), same as every other exposure check in this codebase.
 *
 * **Owned and protected collections take member writes.** The storage
 * layer applies the request actor's rules to every write
 * ({@see ObjectWriteGate}): a create is
 * stamped with its owner, protected fields revert and forced ones take
 * their value. What is left here is the refusal's wording: an update of an
 * object the caller does not own answers exactly like a missing one, so an
 * agent cannot probe for other members' ids.
 *
 * **Non-exposed properties are stripped from every write response.** Each
 * handler returns the saved/patched object, which previously came back as a
 * raw `toArray()` — schema fields deliberately hidden from AI via
 * `mcp.expose: false` (and sensitive-field defaults like password/secret)
 * were leaking straight through the write path even though the read tools
 * already strip them. `stripNonExposed()` reuses
 * `McpSchemaResolver::nonExposedProperties()`, the same source of truth the
 * read tools consume.
 */
readonly class ObjectTools
{
	/**
	 * Field types whose data is binary or upload-shaped and cannot be
	 * written via a plain JSON tool call. The list mirrors the same
	 * set JumpStartExporter::processObjectData() normalizes for sync
	 * export — a file reaches these through FileTools, so a value here
	 * is refused upfront rather than corrupting the on-disk row.
	 */
	private const array UNSUPPORTED_FIELD_TYPES = ['image', 'file', 'gallery', 'depot'];

	public function __construct(
		private ObjectSaver $saver,
		private ObjectPatcher $patcher,
		private SchemaFetcher $schemaFetcher,
		private ObjectFetcher $objectFetcher,
		private PersonaContext $personaContext,
		private McpSchemaResolver $schemaResolver,
	) {
	}

	public function register(ToolRegistry $registry): void
	{
		$registry->register(new McpToolDefinition(
			name: 'create_object',
			description: 'Create a new object inside a collection. Required: collection (existing collection id) + data (field values matching the collection schema). Optional: id (otherwise derived from the schema slug/autogen rules). Errors if an object with the resolved id already exists in the collection. Omit image, file, gallery and depot fields (they are left unset); a payload that puts a value into one is refused. After creating the object, add files with attach_file_from_url; their metadata is then editable with patch_object.',
			access: 'admin',
			handler: $this->createHandler(...),
			inputSchema: [
				'type'                 => 'object',
				'required'             => ['collection', 'data'],
				'additionalProperties' => false,
				'properties'           => [
					'collection' => [
						'type'        => 'string',
						'description' => 'Collection id to create the object in. Discover via list_collections.',
						'examples'    => ['blog', 'team', 'reviews'],
					],
					'id' => [
						'type'        => 'string',
						'description' => 'Optional explicit id (slug-form). If omitted, the schema decides — usually slugified from the title or generated by autogen rules.',
						'examples'    => ['my-first-post', 'jane-doe'],
					],
					'data' => [
						// Plain `type: object` rather than the oneOf shape used
						// for optional `extra` fields elsewhere. `data` is
						// required and a literal `{}` payload would be
						// degenerate (ObjectSaver would reject "required schema
						// fields missing" anyway), so we let the SDK validator
						// catch that earlier rather than carrying the empty-{}
						// → PHP [] workaround that mcp/sdk needs for optional
						// fields.
						'type'        => 'object',
						'description' => 'Field values keyed by schema property name. Use describe_collection to discover the property list and their types. Omit image, file, gallery and depot fields — a payload that sets one is refused; add files afterwards with attach_file_from_url. Their presence in the schema does not block the write.',
					],
				],
			],
			annotations: new ToolAnnotations(
				title: 'Create Object',
				readOnlyHint: false,
				destructiveHint: false,
				idempotentHint: false,
				openWorldHint: false,
			),
			requires: new ToolRequirement(domain: 'objects', operation: 'create', collectionArg: 'collection'),
		));

		$registry->register(new McpToolDefinition(
			name: 'update_object',
			description: 'Update an existing object. Required: collection + id + data. Same behavior as patch_object: fields present in data are written, omitted fields keep their current values — sending the complete object or only the fields you change both work. Container fields (card, deck, list) are replaced whole when present. To clear a field, pass its empty value ("" for text, [] for containers); omitting a field never clears it. Image, file, gallery and depot fields take metadata edits only, merged over the uploaded file: an image or file takes an object such as {"alt": "…"}; a gallery a list of images matched by "name" (name every stored image once and the list also sets their order); a depot a list of files matched by "path" (folder/name). Editable: images alt, link, tags, featured, focalpoint, exif, credit; files download, comments, tags. To add, replace or remove the file itself use attach_file_from_url and remove_file.',
			access: 'admin',
			handler: $this->updateHandler(...),
			inputSchema: [
				'type'                 => 'object',
				'required'             => ['collection', 'id', 'data'],
				'additionalProperties' => false,
				'properties'           => [
					'collection' => [
						'type'        => 'string',
						'description' => 'Collection id containing the object.',
						'examples'    => ['blog', 'team', 'reviews'],
					],
					'id' => [
						'type'        => 'string',
						'description' => 'Existing object id to update. Use query_collection or search_collection to discover.',
						'examples'    => ['my-first-post'],
					],
					'data' => [
						// See create_object's `data` for why plain type:object
						// rather than the oneOf empty-{} workaround.
						'type'        => 'object',
						'description' => 'Field values to write, keyed by schema property name. Omitted fields keep their current values. Containers (card/deck/list) replace whole.',
					],
				],
			],
			annotations: new ToolAnnotations(
				title: 'Update Object',
				readOnlyHint: false,
				destructiveHint: false,
				idempotentHint: true,
				openWorldHint: false,
			),
			requires: new ToolRequirement(domain: 'objects', operation: 'update', collectionArg: 'collection'),
		));

		$registry->register(new McpToolDefinition(
			name: 'patch_object',
			description: 'Update a SUBSET of an object\'s fields. Required: collection + id + data. This is a merge, not a replace: fields present in data are written, omitted fields keep their current values — no need to fetch the object first. Container fields (card, deck, list) are replaced whole when present, never deep-merged — send the complete container to change any part of it. To clear a field, pass its empty value ("" for text, [] for containers); omitting a field never clears it. Image, file, gallery and depot fields take metadata edits only, merged over the uploaded file: an image or file takes an object such as {"alt": "…"}; a gallery a list of images matched by "name" (name every stored image once and the list also sets their order); a depot a list of files matched by "path" (folder/name). Editable: images alt, link, tags, featured, focalpoint, exif, credit; files download, comments, tags. To add, replace or remove the file itself use attach_file_from_url and remove_file. update_object behaves the same way.',
			access: 'admin',
			handler: $this->patchHandler(...),
			inputSchema: [
				'type'                 => 'object',
				'required'             => ['collection', 'id', 'data'],
				'additionalProperties' => false,
				'properties'           => [
					'collection' => [
						'type'        => 'string',
						'description' => 'Collection id containing the object.',
						'examples'    => ['blog', 'team', 'reviews'],
					],
					'id' => [
						'type'        => 'string',
						'description' => 'Existing object id to patch. Use query_collection or search_collection to discover.',
						'examples'    => ['my-first-post'],
					],
					'data' => [
						// See create_object's `data` for why plain type:object
						// rather than the oneOf empty-{} workaround.
						'type'        => 'object',
						'description' => 'Only the fields to change, keyed by schema property name. Omitted fields are untouched. Containers (card/deck/list) replace whole.',
					],
				],
			],
			annotations: new ToolAnnotations(
				title: 'Patch Object',
				readOnlyHint: false,
				destructiveHint: false,
				idempotentHint: true,
				openWorldHint: false,
			),
			// patch is update semantics (existing object, subset write) —
			// treated as 'update' for group-permission purposes, same as
			// update_object.
			requires: new ToolRequirement(domain: 'objects', operation: 'update', collectionArg: 'collection'),
		));
	}

	/**
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	public function createHandler(string $collection, array $data, ?string $id = null): array
	{
		$schema         = $this->fetchSchemaOrFail($collection, 'create_object');
		$collectionData = $this->requireExposed($collection, 'create_object');
		$binary         = $this->binaryFieldsIn($schema);

		// Refuse only if the payload actually tries to write a binary field;
		// omitted binary fields are fine and left unset.
		$this->refuseIfPayloadWritesBinary($collection, 'create_object', $data, $binary);
		$this->refuseIfPayloadWritesVideoPoster($collection, 'create_object', $data, $schema);

		// Drop any empty binary keys the agent may have echoed back so they
		// don't reach the saver as stray empties.
		$data = $this->stripBinaryFields($data, $binary);

		if ($id !== null && $id !== '') {
			$data['id'] = $id;
		}

		try {
			$object = $this->saver->saveObject($collection, $data);
		} catch (\DomainException|\UnexpectedValueException|AccessDeniedException $e) {
			throw new ToolCallException(sprintf(
				'Could not create object in "%s": %s',
				$collection,
				$e->getMessage(),
			), $e->getCode(), $e);
		}

		return $this->stripNonExposed($object->toArray(), $collectionData);
	}

	/**
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	public function updateHandler(string $collection, string $id, array $data): array
	{
		// update_object writes with patch semantics — see mergeWrite().
		return $this->mergeWrite('update_object', $collection, $id, $data);
	}

	/**
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	public function patchHandler(string $collection, string $id, array $data): array
	{
		return $this->mergeWrite('patch_object', $collection, $id, $data);
	}

	/**
	 * The write behind both update_object and patch_object: merge the payload
	 * over the stored object (REST PATCH semantics via ObjectPatcher).
	 *
	 * update_object used to be a full replace, and every field an agent left
	 * out reverted to its schema default. Agents can't upload files or send
	 * passwords at all — passwords are never exposed to them — so a replace
	 * needed a carry-forward for each kind of field it would otherwise wipe,
	 * and still lost anything an agent simply forgot. A merge of a complete
	 * object stores exactly what was sent (containers replace whole, never
	 * deep-merge), so the only behavior given up is clearing a field by
	 * omitting it; agents clear with the field's empty value instead.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	private function mergeWrite(string $toolName, string $collection, string $id, array $data): array
	{
		$schema         = $this->fetchSchemaOrFail($collection, $toolName);
		$collectionData = $this->requireExposed($collection, $toolName);

		$this->refuseIfPayloadWritesVideoPoster($collection, $toolName, $data, $schema);

		if (!$this->objectFetcher->existsObject($collection, $id)
			|| !$this->personaContext->mayChangeObject($collection, $id)) {
			throw new ToolCallException(sprintf(
				'%s: object "%s/%s" not found. Use query_collection to discover ids, or create_object to create it.',
				$toolName,
				$collection,
				$id,
			));
		}

		// Image, file, gallery and depot fields take metadata edits only,
		// merged over the stored value; an empty echo is dropped so the merge
		// can't clear an uploaded file.
		$data = $this->mergeMediaMeta($toolName, $collection, $id, $data, $this->binaryFieldsIn($schema));
		$data = $this->preserveVideoPosters($collection, $id, $data, $schema);

		// The merged object must keep the route id — drop any divergent id the
		// agent slipped into the payload rather than failing the equality
		// assertion downstream.
		$data['id'] = $id;

		try {
			$object = $this->patcher->patchObject($collection, $id, $data);
		} catch (\DomainException|\UnexpectedValueException|AccessDeniedException $e) {
			throw new ToolCallException(sprintf(
				'Could not %s object "%s/%s": %s',
				$toolName === 'update_object' ? 'update' : 'patch',
				$collection,
				$id,
				$e->getMessage(),
			), $e->getCode(), $e);
		}

		return $this->stripNonExposed($object->toArray(), $collectionData);
	}

	/**
	 * Resolve the collection's schema, translating the "unknown collection"
	 * exception into a ToolCallException that points the agent at
	 * list_collections.
	 */
	private function fetchSchemaOrFail(string $collection, string $toolName): SchemaData
	{
		try {
			return $this->schemaFetcher->fetchSchemaForCollection($collection);
		} catch (\UnexpectedValueException $e) {
			throw new ToolCallException(sprintf(
				'%s: collection "%s" not found. Use list_collections to discover available collections.',
				$toolName,
				$collection,
			), $e->getCode(), $e);
		}
	}

	/**
	 * Require that $collection is exposed to MCP for the current caller
	 * before a write proceeds — the guard the review found missing (Task
	 * 6/8's call-time guard only checks scope + access-group grant for
	 * objects/create and objects/update; it has no exposure carve-out to
	 * apply the way objects/read does). Mirrors the exposure check every
	 * content-read tool runs (see e.g. GetObjectTool::handler()):
	 * `McpSchemaResolver::isAccessibleTo()` against the resolved persona.
	 * ADMIN always passes — isAccessibleTo() returns true unconditionally
	 * for it, same as it does for the read tools.
	 *
	 * Returns the resolved CollectionData so callers can reuse it for
	 * stripNonExposed() without a second lookup.
	 */
	private function requireExposed(string $collection, string $toolName): CollectionData
	{
		try {
			$collectionData = $this->personaContext->exposedCollection($collection, 'access');
		} catch (ToolCallException $e) {
			throw new ToolCallException($toolName . ': ' . lcfirst($e->getMessage()), $e->getCode(), $e);
		}

		return $collectionData;
	}

	/**
	 * Strip schema properties marked `mcp.expose: false` (and sensitive-field
	 * defaults) from a write result before it reaches the caller. The saved
	 * object's `toArray()` carries every stored field regardless of MCP
	 * exposure settings — read tools already strip these via
	 * `McpSchemaResolver::nonExposedProperties()`; the write handlers need
	 * the identical treatment on their own return value so a create/update/
	 * patch response can't leak a field the operator deliberately hid from
	 * AI (or an `auth` collection's password/secret fields).
	 *
	 * @param array<string,mixed> $object
	 *
	 * @return array<string,mixed>
	 */
	private function stripNonExposed(array $object, CollectionData $collectionData): array
	{
		foreach ($this->schemaResolver->nonExposedProperties($collectionData) as $field) {
			unset($object[$field]);
		}

		return $object;
	}

	/**
	 * Refuse the write if the payload puts a non-empty value into any binary
	 * field — those need an upload pipeline MCP doesn't have, and writing the
	 * LLM's string would corrupt the row. Names every offending field so the
	 * agent learns what to drop in one round-trip. An empty value (null / ''
	 * / []) is treated as "not writing it" and allowed through.
	 *
	 * Card and deck children aren't walked — most of the time they hold text
	 * content, and the property factory's own validation catches nonsense
	 * submitted to a nested image field at write time.
	 *
	 * @param array<string,mixed>                  $data
	 * @param list<array{name:string,type:string}> $binary
	 */
	private function refuseIfPayloadWritesBinary(string $collection, string $toolName, array $data, array $binary): void
	{
		$attempted = [];
		foreach ($binary as $field) {
			$name = $field['name'];
			if (array_key_exists($name, $data) && !$this->isEmpty($data[$name])) {
				$attempted[] = $field;
			}
		}

		if ($attempted === []) {
			return;
		}

		throw new ToolCallException(sprintf(
			'%s: collection "%s" payload sets binary field(s) [%s]. Omit these fields, create the object, then add each file with attach_file_from_url. Once a file is there, update_object / patch_object can edit its metadata (alt text, credit, tags, focal point…).',
			$toolName,
			$collection,
			implode(', ', array_map(
				fn (array $f): string => $f['name'] . ':' . $f['type'],
				$attempted,
			)),
		));
	}

	/**
	 * Lay each media field's edit over its stored value ({@see MediaMetaEdit});
	 * drop empty echoes. The stored object is read only when there is an edit.
	 *
	 * @param array<string,mixed>                  $data
	 * @param list<array{name:string,type:string}> $binary
	 *
	 * @return array<string,mixed>
	 */
	private function mergeMediaMeta(string $toolName, string $collection, string $id, array $data, array $binary): array
	{
		$stored = null;
		$edit   = new MediaMetaEdit($toolName, $collection);
		foreach ($binary as $field) {
			$name = $field['name'];
			if (!array_key_exists($name, $data) || $this->isEmpty($data[$name])) {
				unset($data[$name]);

				continue;
			}

			$stored ??= $this->objectFetcher->fetchObject($collection, $id)->toArray();
			$data[$name] = $edit->apply($name, $field['type'], $stored[$name] ?? null, $data[$name]);
		}

		return $data;
	}

	/**
	 * Refuse the write if the payload sets a `video` field's nested `poster`
	 * key. A video field's `url` is fine to write — the save pipeline
	 * (PropertyDataProcessor) resolves the rest — but `poster` is an image
	 * upload, same as the top-level binary fields above, just one level
	 * deeper. Same message shape as refuseIfPayloadWritesBinary() so an
	 * agent that has already learned to read one error reads the other.
	 *
	 * @param array<string,mixed> $data
	 */
	private function refuseIfPayloadWritesVideoPoster(string $collection, string $toolName, array $data, SchemaData $schema): void
	{
		$attempted = [];
		foreach ($schema->properties as $name => $property) {
			if (!$this->isVideoProperty($property)) {
				continue;
			}

			$name  = (string)$name;
			$value = $data[$name] ?? null;
			if (is_array($value) && array_key_exists('poster', $value) && !$this->isEmpty($value['poster'])) {
				$attempted[] = $name . '.poster';
			}
		}

		if ($attempted === []) {
			return;
		}

		throw new ToolCallException(sprintf(
			'%s: collection "%s" payload sets video poster field(s) [%s]. Poster images can\'t be written via MCP — omit them from your payload (on update they keep their current value) and upload them in the admin UI.',
			$toolName,
			$collection,
			implode(', ', $attempted),
		));
	}

	/**
	 * Remove every binary field key from the payload. Used on create so a
	 * stray empty echo doesn't reach the saver — binary fields are simply
	 * left unset and take their schema default.
	 *
	 * @param array<string,mixed>                  $data
	 * @param list<array{name:string,type:string}> $binary
	 *
	 * @return array<string,mixed>
	 */
	private function stripBinaryFields(array $data, array $binary): array
	{
		foreach ($binary as $field) {
			unset($data[$field['name']]);
		}

		return $data;
	}

	private function isEmpty(mixed $value): bool
	{
		return in_array($value, [null, '', []], true);
	}

	/**
	 * A schema property is a `video` field whether it's declared via
	 * `"field": "video"` (the normal admin-authored shape) or `"type": "video"`
	 * (the schema-ref shorthand `PropertyFactory` and
	 * `PropertyDefinition::extractSchemaRef()` also recognize) — mirror both
	 * so this guard doesn't miss a property the save pipeline treats as video.
	 */
	private function isVideoProperty(mixed $property): bool
	{
		return is_array($property)
			&& (($property['field'] ?? '') === 'video' || ($property['type'] ?? '') === 'video');
	}

	/**
	 * @return list<array{name:string,type:string}>
	 */
	private function binaryFieldsIn(SchemaData $schema): array
	{
		$found = [];
		foreach ($schema->properties as $name => $property) {
			$field = (string)($property['field'] ?? '');
			if (in_array($field, self::UNSUPPORTED_FIELD_TYPES, true)) {
				$found[] = ['name' => (string)$name, 'type' => $field];
			}
		}

		return $found;
	}

	/**
	 * A `video` property's `poster` lives one level below the top-level binary
	 * fields the merge leaves alone, and the merge replaces the whole video
	 * value — so a payload that writes `{promo: {url: '...'}}` — legitimate,
	 * since `url` is the only video key an MCP write is allowed to set — would
	 * otherwise silently drop an existing uploaded poster. For every video property present in the payload as an array
	 * without a `poster` key — or with one that's empty (null, '', or []),
	 * treated identically to absent — copy the stored object's poster (when
	 * present and non-empty) into the payload so it survives the save.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	private function preserveVideoPosters(string $collection, string $id, array $data, SchemaData $schema): array
	{
		$videoFields = [];
		foreach ($schema->properties as $name => $property) {
			if ($this->isVideoProperty($property)) {
				$videoFields[] = (string)$name;
			}
		}

		// A poster key that's present but EMPTY (null, '', or []) — the same
		// emptiness refuseIfPayloadWritesVideoPoster() treats as "not writing
		// it" — must be carried forward exactly like an absent key. Without
		// this, such a payload passes the refusal (it isn't a real write) but
		// then reaches the patcher with that empty value, wiping the
		// stored poster instead of leaving it untouched.
		$candidates = array_filter(
			$videoFields,
			fn (string $name): bool => is_array($data[$name] ?? null)
				&& (!array_key_exists('poster', $data[$name]) || $this->isEmpty($data[$name]['poster'])),
		);

		if ($candidates === []) {
			return $data;
		}

		try {
			$existing = $this->objectFetcher->fetchObject($collection, $id)->toArray();
		} catch (\Throwable) {
			return $data;
		}

		foreach ($candidates as $name) {
			$existingValue = $existing[$name] ?? null;
			$poster        = is_array($existingValue) ? ($existingValue['poster'] ?? null) : null;

			if (is_array($poster) && ($poster['name'] ?? '') !== '' && (int)($poster['size'] ?? 0) > 0) {
				$data[$name]['poster'] = $poster;
			}
		}

		return $data;
	}
}
