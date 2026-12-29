<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Object\Service;

use TotalCMS\Domain\Auth\Access\Data\Operation;
use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Property\Service\PropertyFactory;
use TotalCMS\Domain\Property\Service\PropertyMetaResolver;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Storage\Sqlite\RowQuery;

/**
 * Says whether a value of a `unique: true` property is already held by
 * another object, before anything is saved: the answer a form shows while
 * its visitor types.
 *
 * The value is first made what a save would store (a text transform, an
 * email's cleaning), and then compared as the save compares it
 * ({@see RowQuery::holding()}): exactly, and by case. A value the
 * property would refuse is "not taken": the save reports what is wrong with it.
 *
 * Who is answered ({@see answers()}): a caller who may read the whole
 * collection always; anyone else only for a property whose settings carry
 * `publicUniqueCheck: true`, because the answer tells a stranger whether a
 * value exists. The endpoint's middleware enforces it; a form asks here
 * before it gives its field the script.
 */
readonly class UniqueValueChecker
{
	/** The property setting that lets anyone ask. */
	public const string PUBLIC_SETTING = 'publicUniqueCheck';

	public function __construct(
		private SchemaFetcher $schemaFetcher,
		private PropertyMetaResolver $propertyMeta,
		private PropertyFactory $propertyFactory,
		private IndexRepository $index,
		private AccessGuard $guard,
	) {
	}

	/**
	 * Whether the property can be asked about: it is unique, it is not the
	 * id (which has its own check), and its values have a column to compare,
	 * which a password, a secret and anything stored as JSON do not.
	 */
	public function checkable(string $collection, string $property): bool
	{
		return $this->definition($collection, $property) !== null;
	}

	/**
	 * Whether this caller is answered about the property: anyone for a
	 * property open to the public, otherwise a caller who may read every
	 * object of the collection. The endpoint's own gates decide the same
	 * way; a form asks here before it gives its field the script.
	 */
	public function answers(?Actor $actor, string $collection, string $property): bool
	{
		if ($this->openToPublic($collection, $property)) {
			return true;
		}

		return $actor instanceof Actor
			&& $this->checkable($collection, $property)
			&& $this->guard->can($actor, $collection, Operation::Export)->passes();
	}

	/**
	 * Whether anyone, signed in or not, may ask about the property.
	 */
	public function openToPublic(string $collection, string $property): bool
	{
		if (!$this->checkable($collection, $property)) {
			return false;
		}

		try {
			return ($this->propertyMeta->resolveSettings($collection, $property)[self::PUBLIC_SETTING] ?? false) === true;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Whether an object other than `$exceptId` holds the value. False for a
	 * property that cannot be asked about, and for an empty value: any number
	 * of objects may leave a unique property empty.
	 */
	public function isTaken(string $collection, string $property, string $value, string $exceptId = ''): bool
	{
		$definition = $this->definition($collection, $property);
		if ($definition === null) {
			return false;
		}

		try {
			$stored = $this->propertyFactory->generateProperty(PropertyDefinition::fromArray($definition), $value, $property)->transform();
		} catch (\Throwable) {
			return false;
		}

		if (!is_scalar($stored) || (string)$stored === '') {
			return false;
		}

		return $this->index->find($collection, RowQuery::holding($property, $stored, $exceptId))->rows !== [];
	}

	/**
	 * The schema's definition of a property that can be asked about, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	private function definition(string $collection, string $property): ?array
	{
		if ($property === '' || $property === 'id') {
			return null;
		}

		try {
			$definition = $this->schemaFetcher->fetchSchemaForCollection($collection)->properties[$property] ?? null;
			if (!is_array($definition) || ($definition['unique'] ?? false) !== true) {
				return null;
			}

			return $this->index->database($collection)->layout()->isFilterable($property) ? $definition : null;
		} catch (\Throwable) {
			return null;
		}
	}
}
