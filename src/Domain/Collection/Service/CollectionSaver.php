<?php

namespace TotalCMS\Domain\Collection\Service;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Repository\CollectionRepository;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Payload\CollectionEventPayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Exception\EditionFeatureException;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\Property\Data\DateData;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Storage\Sqlite\SqliteSupportCheck;

/**
 * Creates and updates collections, and checks every rule about what a
 * collection may be where it is made: its schema, its owner property, its
 * edition, its storage format.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") One collaborator over the limit, each answering one of those rules; the newest is whether the data folder can hold a database before a collection is created as sqlite.
 */
readonly class CollectionSaver
{
	public function __construct(
		private CollectionRepository $storage,
		private CollectionFactory $factory,
		private IndexRepository $indexRepository,
		private CollectionFetcher $collectionFetcher,
		private EditionFeatureService $editionFeatures,
		private EventDispatcher $eventDispatcher,
		private SchemaFetcher $schemaFetcher,
		private SqliteSupportCheck $sqliteSupport,
	) {
	}

	/**
	 * Save Collection data.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @throws \DomainException
	 * @throws \UnexpectedValueException
	 * @throws EditionFeatureException
	 */
	/**
	 * @param array<string,mixed> $data
	 * @param bool                $preserveDates Keep an authored `updated` (settings)
	 *                                           timestamp instead of stamping now.
	 *                                           Used by imports — the incoming value
	 *                                           is the source's history. Same contract
	 *                                           as SchemaSaver::saveSchema().
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public function saveCollection(array $data, bool $preserveDates = false): CollectionData
	{
		// Reference schemas (totalcms, totalcms-item) are examples only and can
		// never back a collection.
		$schema = (string)($data['schema'] ?? '');
		if (SchemaData::isReferenceSchema($schema)) {
			throw new \DomainException(
				"The \"{$schema}\" schema is a reference example and cannot be used to create a collection."
			);
		}

		// Check edition requirements for schema-specific features
		$this->validateSchemaEdition($data['schema'] ?? '');
		$this->assertOwnerPropertyValid($data);
		$this->assertAuthCollectionSetting($data, 'ownerCollection');
		$this->assertAuthCollectionSetting($data, 'accessCollection');

		$data           = $this->normalizeSubmittedData($data);
		$data['format'] = $this->normalizeFormat($data['format'] ?? CollectionData::FORMAT_JSON);
		$this->assertFormatSupported($data['format']);

		$data['count'] = $this->initializeCount($data['id'], $data);

		// Initialize totalObjects if not set
		if (!isset($data['totalObjects']) || $data['totalObjects'] === 0) {
			$objectIds            = $this->indexRepository->fetchObjectIds($data['id']);
			$data['totalObjects'] = count($objectIds);
		}

		// Preserve lastUpdated from existing collection if not provided
		if (!isset($data['lastUpdated']) || $data['lastUpdated'] === '') {
			$data['lastUpdated'] = 'now';
		}
		// Clean the provided lastUpdated to ensure proper ISO 8601 format
		$data['lastUpdated'] = DateData::cleanDate($data['lastUpdated']);

		// Settings timestamp: creation counts as a settings change. An import
		// carrying an authored value keeps it (the source's history).
		if (!$preserveDates || !isset($data['updated']) || $data['updated'] === '') {
			$data['updated'] = DateData::cleanDate();
		}

		$collection = $this->factory->generateCollection($data);

		if ($this->storage->collectionExists($collection->id)) {
			throw new \DomainException(sprintf('Collection with id %s already exists', $collection->id));
		}

		$this->storage->saveCollection($collection);

		// Clear request-level cache so subsequent fetches get fresh data
		$this->collectionFetcher->clearCache($collection->id);

		$this->eventDispatcher->dispatch(CoreEvent::COLLECTION_CREATED, new CollectionEventPayload($collection->id));

		return $collection;
	}

	/**
	 * update Collection data.
	 *
	 * @param array<string,mixed> $data The collection data to save
	 * @param CollectionData|null $existingCollection Optional existing collection to avoid double-fetching
	 * @param bool                $preserveDates Keep an authored `updated` (settings)
	 *                                           timestamp instead of delta-stamping.
	 *                                           Used by sync imports so a synced copy
	 *                                           never reads newer than its source.
	 *
	 * @throws \UnexpectedValueException
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public function updateCollection(string $collectionId, array $data, ?CollectionData $existingCollection = null, bool $preserveDates = false): CollectionData
	{
		// Under the meta lock, against the record on disk: the caller's data
		// and snapshot may predate saves that bumped the counts since.
		[$collection, $configChanged] = $this->storage->withMetaLock(
			$collectionId,
			fn (): array => $this->writeCollection($collectionId, $data, $existingCollection, $preserveDates, $this->storage->fetchCollection($collectionId)),
		);
		$this->dispatchUpdated($collectionId, $configChanged);

		return $collection;
	}

	/**
	 * Set totalObjects to the number of object files on disk, counted under
	 * the meta lock. An index rebuild calls this rather than patching the
	 * count it took when it listed the folder: a create that landed after
	 * that listing would otherwise be counted and then written over.
	 */
	public function recountTotalObjects(string $collectionId): void
	{
		$written = $this->storage->withMetaLock($collectionId, function () use ($collectionId): ?array {
			$collection = $this->storage->fetchCollection($collectionId);
			// A sqlite collection's objects are the rows of its table.
			$onDisk     = $collection instanceof CollectionData && $collection->isSqlite()
				? count($this->indexRepository->fetchObjectIdsFromTable($collectionId))
				: count($this->indexRepository->fetchObjectIdsFromDisk($collectionId));
			if (!$collection instanceof CollectionData || $collection->totalObjects === $onDisk) {
				return null;
			}

			$data                 = $collection->toArray();
			$data['totalObjects'] = $onDisk;

			return $this->writeCollection($collectionId, $data, $collection, false, $collection);
		});

		if ($written !== null) {
			$this->dispatchUpdated($collectionId, $written[1]);
		}
	}

	/**
	 * updateCollection() without the event, so a caller holding the meta lock
	 * can fire it after letting go (see mutateMetadata()).
	 *
	 * @param array<string,mixed> $data
	 * @param ?CollectionData $onDisk the record as read under the meta lock;
	 *                                the lifetime count never drops below its count
	 *
	 * @return array{0: CollectionData, 1: bool} the saved collection, and whether its settings changed
	 */
	private function writeCollection(string $collectionId, array $data, ?CollectionData $existingCollection, bool $preserveDates, ?CollectionData $onDisk): array
	{
		$data          = $this->normalizeSubmittedData($data);
		$data['count'] = $this->initializeCount($collectionId, $data);
		// Lowering the lifetime count would hand out an ${oid} already in use.
		if ($onDisk instanceof CollectionData && $data['count'] < $onDisk->count) {
			$data['count'] = $onDisk->count;
		}

		// lastUpdated (the CONTENT timestamp) restamps on every update — the
		// object-write cascade depends on that. The one exception is a sync
		// import (preserveDates): a settings push must not make the collection
		// look content-fresh, so the local value the importer overlaid is kept.
		if (!$preserveDates || !isset($data['lastUpdated']) || $data['lastUpdated'] === '') {
			$data['lastUpdated'] = DateData::cleanDate();
		} else {
			$data['lastUpdated'] = DateData::cleanDate((string)$data['lastUpdated']);
		}

		$callerSuppliedExisting = $existingCollection instanceof CollectionData;

		// Fetch existing collection to preserve system-managed fields if not provided
		if (!$existingCollection instanceof CollectionData) {
			$existingCollection = $this->storage->fetchCollection($collectionId);
		}

		if (!$existingCollection instanceof CollectionData) {
			throw new \UnexpectedValueException(sprintf('Error fetching Collection with id %s', $collectionId));
		}

		$this->assertFormatUnchanged($collectionId, $data, $existingCollection);
		$data['format'] = $existingCollection->format;

		$this->assertOwnerSettingsValid($data, $existingCollection, $callerSuppliedExisting);

		// Recalculate totalObjects from index if not explicitly provided (self-healing)
		if (!isset($data['totalObjects'])) {
			$objectIds            = $this->indexRepository->fetchObjectIds($collectionId);
			$data['totalObjects'] = count($objectIds);
		}

		// Ensure count >= totalObjects (count is lifetime, totalObjects is current)
		if ($data['count'] < $data['totalObjects']) {
			$data['count'] = $data['totalObjects'];
		}

		$collection = $this->factory->generateCollection($data);

		if ($collection->id !== $collectionId) {
			throw new \UnexpectedValueException('Invalid Collection data provided. Does not match collection ID.', 1);
		}

		// Settings timestamp (`updated`), delta-stamped: every object write
		// routes through this method via the metadata cascade (count /
		// lastUpdated / totalObjects bumps), so stamping unconditionally
		// would make it as unreliable as lastUpdated. Comparing the config
		// subset means it moves ONLY when settings actually changed — which
		// is what sync freshness hints rely on. Imports preserve an authored
		// value: it is the source's history, not a new edit here.
		$configChanged = $this->configSubset($collection) !== $this->configSubset($existingCollection);
		if ($preserveDates && $collection->updated !== '') {
			// keep the authored value verbatim
		} elseif ($configChanged) {
			$collection->updated = DateData::cleanDate();
		} else {
			$collection->updated = $existingCollection->updated;
		}

		$this->storage->saveCollection($collection);

		// Clear request-level cache so subsequent fetches get fresh data
		$this->collectionFetcher->clearCache($collectionId);

		return [$collection, $configChanged];
	}

	private function dispatchUpdated(string $collectionId, bool $configChanged): void
	{
		// The payload says whether this was a real settings change or only the
		// metadata cascade (count / totalObjects / lastUpdated) that every
		// object write and index build routes through here — listeners that
		// care about the collection's configuration (MCP tool surface) skip
		// the latter, otherwise every content save would drop every MCP session.
		$this->eventDispatcher->dispatch(CoreEvent::COLLECTION_UPDATED, new CollectionEventPayload($collectionId, $configChanged));
	}

	/**
	 * The format is fixed at creation: the setting and the files on disk
	 * must agree, and only CollectionFormatConverter changes both.
	 * Normalized first so a harmless case/whitespace difference (e.g. the
	 * form re-posting `JSON`) is not mistaken for an attempted change.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @throws \DomainException
	 */
	private function assertFormatUnchanged(string $collectionId, array $data, CollectionData $existingCollection): void
	{
		if (!isset($data['format']) || $data['format'] === '' || $this->normalizeFormat($data['format']) === $existingCollection->format) {
			return;
		}

		throw new \DomainException(sprintf(
			"Collection '%s' is stored as %s. Change the storage format with `tcms collection:convert %s --to=%s`.",
			$collectionId,
			$existingCollection->format,
			$collectionId,
			(string)$data['format'],
		));
	}

	/**
	 * An ownerProperty the schema lacks silently makes the collection
	 * unowned. Check it when it (or the schema) changed, or when the caller
	 * did not hand us the stored record. The metadata cascade (count bumps
	 * on every object write) passes the record and changes neither, so it
	 * skips the schema read; a patch changing either is validated here, on
	 * the merged data. Same skip for ownerCollection and accessCollection:
	 * only a changed value (or a call without the stored record) reads the
	 * named collection.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @throws \DomainException
	 */
	private function assertOwnerSettingsValid(array $data, CollectionData $existingCollection, bool $callerSuppliedExisting): void
	{
		$ownerUnchanged = $callerSuppliedExisting
			&& (string)($data['ownerProperty'] ?? '') === $existingCollection->ownerProperty
			&& (string)($data['schema'] ?? '') === $existingCollection->schema;
		if (!$ownerUnchanged) {
			$this->assertOwnerPropertyValid($data);
		}

		foreach (['ownerCollection', 'accessCollection'] as $key) {
			$unchanged = $callerSuppliedExisting
				&& (string)($data[$key] ?? '') === $existingCollection->{$key};
			if (!$unchanged) {
				$this->assertAuthCollectionSetting($data, $key);
			}
		}
	}

	/**
	 * The configuration portion of a collection — everything except the
	 * environment-local computed fields and the timestamps themselves.
	 * Two collections with equal config subsets differ only in content
	 * activity, which must not move the settings timestamp.
	 *
	 * Both sides are normalized, so a stored record that predates a
	 * normalization (an `mcp` block without `tools`, say) does not read as a
	 * settings change when the metadata cascade rewrites it in normal form —
	 * that made the next object save drop every live MCP session.
	 *
	 * @return array<string,mixed>
	 */
	private function configSubset(CollectionData $collection): array
	{
		$config = $this->normalizeSubmittedData($collection->toArray());
		unset($config['count'], $config['totalObjects'], $config['lastUpdated'], $config['updated']);

		return $config;
	}

	/**
	 * Merge a partial set of fields into the stored record.
	 *
	 * @param array<string,mixed> $patch
	 */
	public function patchCollection(string $collectionId, array $patch): CollectionData
	{
		return $this->mutateMetadata($collectionId, static function (array &$data) use ($patch): void {
			$data = array_merge($data, $patch);
		});
	}

	/**
	 * Bump the lifetime object counter (the OID counter). An unset or zero
	 * count is seeded from the objects on disk instead.
	 */
	public function incrementCount(string $collectionId, int $incrementBy = 1): CollectionData
	{
		return $this->mutateMetadata($collectionId, function (array &$data) use ($collectionId, $incrementBy): void {
			$data['count'] = $this->bumpedCount($collectionId, $data, $incrementBy);
		});
	}

	/**
	 * Claim the next ${oid} number: bump the lifetime count under the meta
	 * lock and return it. Called before the object is written (see
	 * OidAllocator), so a count still unset is seeded from the objects
	 * already on disk, which do not include the new one yet.
	 */
	public function claimOid(string $collectionId): int
	{
		$collection = $this->mutateMetadata($collectionId, function (array &$data) use ($collectionId): void {
			$count         = (int)($data['count'] ?? 0);
			$data['count'] = ($count > 0 ? $count : count($this->indexRepository->fetchObjectIds($collectionId))) + 1;
		});
		$this->collectionFetcher->clearCache($collectionId);

		return $collection->count;
	}

	/**
	 * Record an object that was just written, in one write: totalObjects goes
	 * up by one, and so does the lifetime count unless the create already
	 * claimed its ${oid} number (claimOid()).
	 *
	 * A totalObjects the repository just recounted from disk (a stored 0)
	 * already includes the new object, so it is kept as it is. Adding to it
	 * counted a collection's first object twice, and the count >=
	 * totalObjects floor then made its second ${oid} 3.
	 */
	public function recordCreated(string $collectionId, bool $countClaimed): CollectionData
	{
		return $this->mutateMetadata($collectionId, function (array &$data, CollectionData $collection) use ($collectionId, $countClaimed): void {
			if (!$countClaimed) {
				$data['count'] = $this->bumpedCount($collectionId, $data, 1);
			}
			if (!$collection->totalObjectsRecounted) {
				$data['totalObjects'] = ($data['totalObjects'] ?? 0) + 1;
			}
		});
	}

	/** See recordCreated() for a count recounted on read. */
	public function decrementTotalObjects(string $collectionId): CollectionData
	{
		return $this->mutateMetadata($collectionId, static function (array &$data, CollectionData $collection): void {
			if (!$collection->totalObjectsRecounted) {
				$data['totalObjects'] = max(0, ($data['totalObjects'] ?? 0) - 1);
			}
		});
	}

	/**
	 * Restamp the content timestamp; updateCollection() does that on every
	 * write, so there is nothing to change in the record itself.
	 */
	public function updateLastUpdated(string $collectionId): CollectionData
	{
		return $this->mutateMetadata($collectionId, static function (array &$data): void {
		});
	}

	/**
	 * The one read-modify-write every metadata helper is: fetch the record,
	 * let $mutate change the array, save it through updateCollection() so
	 * the self-healing, timestamps and the collection.updated event apply.
	 *
	 * @param callable(array<string,mixed>&, CollectionData): void $mutate gets the
	 *        record as an array to change, and the record as read
	 */
	private function mutateMetadata(string $collectionId, callable $mutate): CollectionData
	{
		// Only the read → change → write is locked. collection.updated fires
		// after: a listener may save to this collection again (an automation
		// reading its index triggers a rebuild that patches totalObjects), and
		// under the lock that save would wait on this one forever.
		[$collection, $configChanged] = $this->storage->withMetaLock($collectionId, function () use ($collectionId, $mutate): array {
			$collection = $this->storage->fetchCollection($collectionId);

			if (!$collection instanceof CollectionData) {
				throw new \UnexpectedValueException(sprintf('Error fetching Collection with id %s', $collectionId));
			}

			$data = $collection->toArray();
			$mutate($data, $collection);

			return $this->writeCollection($collectionId, $data, $collection, false, $collection);
		});
		$this->dispatchUpdated($collectionId, $configChanged);

		return $collection;
	}

	/**
	 * The lifetime count after adding $incrementBy — unless the stored count
	 * is unset or zero, in which case it is seeded from the objects on disk
	 * (which already include the new ones).
	 *
	 * @param array<string,mixed> $data
	 */
	private function bumpedCount(string $collectionId, array $data, int $incrementBy): int
	{
		if (!isset($data['count']) || $data['count'] === 0) {
			return count($this->indexRepository->fetchObjectIds($collectionId));
		}

		return $data['count'] + $incrementBy;
	}

	/**
	 * Coerce what a form or a sync sends into the on-disk shape: the URL as a
	 * path, empty-string `formSettings` / `manualSort` as arrays, and an
	 * empty `mcp.tools` as an array, and the registration settings in
	 * their strict stored form. An entirely empty `mcp` block stays
	 * empty: `tcms push` sends "no MCP settings" as `mcp: []`, and growing
	 * it into `{tools: []}` made every sync dry run report a difference.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	private function normalizeSubmittedData(array $data): array
	{
		if (isset($data['url']) && $data['url'] !== '') {
			$data['url'] = CollectionData::normalizeUrlToPath($data['url']);
		}

		foreach (['formSettings', 'manualSort'] as $key) {
			if (isset($data[$key]) && $data[$key] === '') {
				$data[$key] = [];
			}
		}

		// The serializer casts loosely ("false" becomes true): store the same
		// normalised values the access middleware compares against.
		if (array_key_exists('publicRegistration', $data)) {
			$data['publicRegistration'] = CollectionData::normalizePublicRegistration($data['publicRegistration']);
		}
		if (array_key_exists('registrationGroups', $data)) {
			$data['registrationGroups'] = CollectionData::normalizeRegistrationGroups($data['registrationGroups']);
		}

		if (isset($data['mcp']) && is_array($data['mcp']) && $data['mcp'] !== []) {
			$tools = $data['mcp']['tools'] ?? null;
			if ($tools === null || $tools === '' || (is_string($tools) && trim($tools) === '')) {
				$data['mcp']['tools'] = [];
			}
		}

		return $data;
	}

	/**
	 * The stored count, or — when unset or zero — the number of objects on disk.
	 *
	 * @param array<string,mixed> $data
	 */
	private function initializeCount(string $collectionId, array $data): int
	{
		// Only initialize count if it's not set or is zero
		if (!isset($data['count']) || $data['count'] === 0) {
			$objectIds = $this->indexRepository->fetchObjectIds($collectionId);

			return count($objectIds);
		}

		return $data['count'];
	}

	/**
	 * Validate that the schema is allowed for the current edition.
	 *
	 * @throws EditionFeatureException
	 */
	private function validateSchemaEdition(string $schema): void
	{
		// Map schemas to their required edition features
		$schemaToFeature = [
			'blog'        => EditionFeature::BLOG_SCHEMA,
			'blog-legacy' => EditionFeature::BLOG_SCHEMA,
			'blogdown'    => EditionFeature::BLOG_SCHEMA,
			'depot'       => EditionFeature::DEPOT_SCHEMA,
		];

		// Check if this schema requires a specific edition feature
		if (isset($schemaToFeature[$schema])) {
			$this->editionFeatures->canOrFail($schemaToFeature[$schema]);
		}
	}

	/**
	 * An ownerProperty that names a property the schema lacks resolves to no
	 * owner at all, so the collection would silently behave as unowned. Reject
	 * it at save time instead. It must also be in the schema's `index`: member
	 * lists are scoped by matching the owner on the index, so an unindexed
	 * owner property would silently empty every member's list. And it must be a
	 * string property or a list of strings (several co-owners; see
	 * OwnerPropertyKind): the owner is stored and compared as a user id, or a
	 * list of them.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @throws \DomainException
	 */
	private function assertOwnerPropertyValid(array $data): void
	{
		$owner = (string)($data['ownerProperty'] ?? '');
		if ($owner === '') {
			return;
		}

		$schemaId = (string)($data['schema'] ?? '');
		$message  = sprintf("ownerProperty '%s' is not a property of schema '%s'. Add the property to the schema first.", $owner, $schemaId);

		try {
			$schema = $this->schemaFetcher->fetchSchema($schemaId);
		} catch (\Throwable) {
			throw new \DomainException($message);
		}

		if (!array_key_exists($owner, $schema->properties)) {
			throw new \DomainException($message);
		}

		if (!$schema->lists($owner)) {
			throw new \DomainException(sprintf("ownerProperty '%s' must be in the Listing Properties of schema '%s' so member lists can be scoped. Add it to the schema's list first.", $owner, $schemaId));
		}

		// The owner is stored as a user id or a list of them: a gallery or any
		// other array of objects cannot hold one (see OwnerPropertyKind).
		$definition = is_array($schema->properties[$owner]) ? $schema->properties[$owner] : [];
		if (OwnerPropertyKind::of($definition) === null) {
			$effectiveType = PropertyDefinition::fromArray($definition)->effectiveJsonType();

			throw new \DomainException(sprintf("ownerProperty '%s' must be a string property or a list of strings in schema '%s' (its type is '%s').", $owner, $schemaId, $effectiveType ?? 'untyped'));
		}
	}

	/**
	 * A setting naming an auth collection ($key) must name one. An
	 * ownerCollection that doesn't would make every member an outsider, so
	 * nobody could own anything; a accessCollection would send visitors to a
	 * login that cannot sign anyone in. Reject both at save time. The
	 * collection's schema must be `auth` or inherit from it.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @throws \DomainException
	 */
	private function assertAuthCollectionSetting(array $data, string $key): void
	{
		$authCollection = $data[$key] ?? '';
		if (!is_string($authCollection) || $authCollection === '') {
			return;
		}

		$message = sprintf("%s '%s' is not an auth collection. Choose a collection whose schema is auth or inherits from it.", $key, $authCollection);

		try {
			$collection = $this->collectionFetcher->fetchCollection($authCollection);
		} catch (\Throwable) {
			throw new \DomainException($message);
		}
		if (!$collection instanceof CollectionData) {
			throw new \DomainException($message);
		}
		if ($collection->schema === 'auth') {
			return;
		}

		if (!$this->schemaFetcher->isOrInherits($collection->schema, 'auth')) {
			throw new \DomainException($message);
		}
	}

	/**
	 * A sqlite collection has only its database: there are no object files
	 * to rebuild it from. So the data folder is checked before the first
	 * record can go in, when the answer can still be "use JSON".
	 *
	 * @throws \DomainException with the reason, when the folder cannot hold a database
	 */
	private function assertFormatSupported(string $format): void
	{
		if ($format !== CollectionData::FORMAT_SQLITE) {
			return;
		}

		$failure = $this->sqliteSupport->failure();
		if ($failure !== null) {
			throw new \DomainException('This site cannot use the SQLite storage format. ' . $failure);
		}
	}

	private function normalizeFormat(mixed $format): string
	{
		$format = strtolower(trim((string)$format));
		if ($format === '') {
			return CollectionData::FORMAT_JSON;
		}
		if (!in_array($format, CollectionData::FORMATS, true)) {
			throw new \DomainException(sprintf("Unknown storage format '%s'. Use one of: %s.", $format, implode(', ', CollectionData::FORMATS)));
		}

		return $format;
	}
}
