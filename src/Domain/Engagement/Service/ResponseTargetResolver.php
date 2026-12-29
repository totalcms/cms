<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use TotalCMS\Domain\Auth\Access\Data\ReadScope;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Engagement\Data\RatingFieldType;
use TotalCMS\Domain\Engagement\Data\ResponseKind;
use TotalCMS\Domain\Engagement\Data\ResponseTarget;
use TotalCMS\Domain\Engagement\Exception\TargetNotConfigured;
use TotalCMS\Domain\Engagement\Exception\TargetNotFound;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Property\Service\PropertyMetaResolver;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Finds the field a review or comment belongs to: the one `rating` (or
 * `comments`) property of the object's schema whose settings name the
 * collection the response is stored in. The settings are the resolved ones
 * (schema, then collection, then the object's own), so a schema may leave
 * the collection for each collection to name.
 */
final readonly class ResponseTargetResolver
{
	public function __construct(
		private SchemaFetcher $schemas,
		private CollectionFetcher $collections,
		private CollectionLister $lister,
		private ObjectFetcher $objects,
		private PropertyMetaResolver $meta,
		private ResponseCollections $responseCollections,
	) {
	}

	/**
	 * The field of $targetCollection/$targetId that takes responses of
	 * $kind from the collection $responses.
	 *
	 * @throws TargetNotFound      the object is not there, or is a draft, in
	 *                             a collection that does keep responses there
	 * @throws TargetNotConfigured no field, or more than one, takes them, or
	 *                             a rating field has no usable `max`; also
	 *                             for every id of a collection none of whose
	 *                             objects keeps responses in $responses
	 */
	public function resolve(ResponseKind $kind, string $responses, string $targetCollection, string $targetId): ResponseTarget
	{
		// Asked before the object is looked for: a collection that keeps
		// nothing in $responses answers the same for every id, so a public
		// route cannot be used to find out which ids it holds.
		if (!$this->collectionTakes($kind, $responses, $targetCollection)) {
			throw new TargetNotConfigured($kind);
		}

		if (!$this->targetExists($targetCollection, $targetId, published: true)) {
			throw new TargetNotFound();
		}

		return $this->field($kind, $responses, $targetCollection, $targetId) ?? throw new TargetNotConfigured($kind);
	}

	/**
	 * The same field, for the aggregator: null instead of an exception, and
	 * a draft counts, so an object taken offline for a day does not come
	 * back with old numbers.
	 */
	public function find(ResponseKind $kind, string $responses, string $targetCollection, string $targetId): ?ResponseTarget
	{
		return $this->targetExists($targetCollection, $targetId) ? $this->field($kind, $responses, $targetCollection, $targetId) : null;
	}

	/**
	 * The field of $collection/$id a template names by its property, or the
	 * first field of the kind when it names none.
	 *
	 * @throws TargetNotFound      the object is not there, or is a draft
	 * @throws TargetNotConfigured there is no such field, it names no
	 *                             collection of the kind, or {@see resolve()} refuses it
	 */
	public function forProperty(ResponseKind $kind, string $collection, string $id, string $property = ''): ResponseTarget
	{
		$property = $this->property($kind, $collection, $property) ?? throw new TargetNotConfigured($kind);

		if (!$this->targetExists($collection, $id, published: true)) {
			throw new TargetNotFound();
		}

		$responses = $this->meta->resolveSettings($collection, $property, $id)[$kind->settingKey()] ?? '';
		if (!is_string($responses) || $this->responseCollections->kindOf($responses) !== $kind) {
			throw new TargetNotConfigured($kind);
		}

		return $this->field($kind, $responses, $collection, $id) ?? throw new TargetNotConfigured($kind);
	}

	/**
	 * The name of the collection's field of the kind: $property when it is
	 * one, the schema's first when $property is empty, else null.
	 */
	public function property(ResponseKind $kind, string $collection, string $property = ''): ?string
	{
		try {
			$properties = $this->schemas->fetchSchemaForCollection($collection)->properties;
		} catch (\Throwable) {
			return null;
		}

		foreach ($properties as $name => $definition) {
			if (is_array($definition)
				&& $kind->keptBy($definition['field'] ?? '')
				&& ($property === '' || $property === (string)$name)) {
				return (string)$name;
			}
		}

		return null;
	}

	/**
	 * Whether the object is there; with $published, also that it is not a
	 * draft.
	 */
	public function targetExists(string $collection, string $id, bool $published = false): bool
	{
		if ($collection === '' || $id === '' || !$this->collections->fetchCollection($collection) instanceof CollectionData) {
			return false;
		}

		try {
			if (!$this->objects->existsObject($collection, $id)) {
				return false;
			}

			return !$published || !ReadScope::isDraft($this->objects->fetchStored($collection, $id));
		} catch (\Throwable) {
			// An id the store refuses (not a slug) names nothing.
			return false;
		}
	}

	private function field(ResponseKind $kind, string $responses, string $targetCollection, string $targetId): ?ResponseTarget
	{
		$fields = $this->fieldsNaming($kind, $responses, $targetCollection, $targetId);
		if (count($fields) !== 1) {
			return null;
		}

		$property = array_key_first($fields);
		$settings = $fields[$property];
		$field    = $this->fieldType($targetCollection, $property);

		if ($kind === ResponseKind::Review) {
			// A like's scale is 1 whatever its settings say.
			$max = RatingFieldType::tryFrom($field)?->scale($settings['max'] ?? null);
			if ($max === null) {
				return null;
			}
			$settings['max'] = $max;
		}

		return new ResponseTarget($targetCollection, $targetId, $property, $responses, $settings, $kind, $field);
	}

	/** The field type of a property of the collection's schema, or ''. */
	private function fieldType(string $collection, string $property): string
	{
		try {
			$field = $this->schemas->fetchSchemaForCollection($collection)->properties[$property]['field'] ?? '';
		} catch (\Throwable) {
			return '';
		}

		return is_string($field) ? $field : '';
	}

	/**
	 * Whether any object of $collection can keep responses in $responses: a
	 * field of the kind names it by the schema or the collection, or one
	 * object's own settings do.
	 */
	private function collectionTakes(ResponseKind $kind, string $responses, string $collection): bool
	{
		if ($this->fieldsNaming($kind, $responses, $collection, '') !== []) {
			return true;
		}

		$data = $this->collections->fetchCollection($collection);
		if (!$data instanceof CollectionData) {
			return false;
		}

		foreach ($data->customProperties as $properties) {
			foreach ($properties as $definition) {
				$settings = is_array($definition) ? ($definition['settings'] ?? null) : null;
				if (is_array($settings) && ($settings[$kind->settingKey()] ?? '') === $responses) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Every field, in any collection, that is kept from the collection
	 * $responses, by the settings of the schema and the collection (an
	 * object's own settings are not read here).
	 *
	 * @return list<array{collection: string, property: string}>
	 */
	public function propertiesPointingAt(string $responses): array
	{
		$kind = $this->responseCollections->kindOf($responses);
		if (!$kind instanceof ResponseKind) {
			return [];
		}

		$found = [];
		foreach ($this->lister->listAllCollections() as $collection) {
			foreach (array_keys($this->fieldsNaming($kind, $responses, $collection->id, '')) as $property) {
				$found[] = ['collection' => $collection->id, 'property' => $property];
			}
		}
		usort($found, static fn (array $a, array $b): int => [$a['collection'], $a['property']] <=> [$b['collection'], $b['property']]);

		return $found;
	}

	/**
	 * The properties of the collection's schema that are of the kind's
	 * field type and name $responses, with their resolved settings.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function fieldsNaming(ResponseKind $kind, string $responses, string $collection, string $objectId): array
	{
		try {
			$properties = $this->schemas->fetchSchemaForCollection($collection)->properties;
		} catch (\Throwable) {
			// A collection whose schema cannot be read takes no responses.
			return [];
		}

		$fields = [];
		foreach ($properties as $name => $definition) {
			if (!is_array($definition) || !$kind->keptBy($definition['field'] ?? '')) {
				continue;
			}

			$settings = $this->meta->resolveSettings($collection, (string)$name, $objectId);
			if (($settings[$kind->settingKey()] ?? '') === $responses) {
				$fields[(string)$name] = $settings;
			}
		}

		return $fields;
	}

	/**
	 * A rating scale as a whole number of 1 or more, or null. A collection's
	 * settings form stores numbers as text, so "10" is read as 10.
	 */
	public static function scale(mixed $max): ?int
	{
		if (is_string($max) && ctype_digit($max)) {
			$max = (int)$max;
		}

		return is_int($max) && $max >= 1 ? $max : null;
	}
}
