<?php

namespace TotalCMS\Domain\Object\Service;

use TotalCMS\Domain\Auth\Access\Data\Operation;
use TotalCMS\Domain\Collection\Service\OidAllocator;
use TotalCMS\Domain\Engagement\Data\AggregateProperty;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Payload\ObjectEventPayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Repository\ObjectRepository;
use TotalCMS\Domain\Property\Data\PropertyData;

readonly class ObjectCloner
{
	public function __construct(
		private ObjectRepository $storage,
		private DateFieldResetter $dateFieldResetter,
		private EventDispatcher $eventDispatcher,
		private OidAllocator $oids,
		private ObjectWriteGate $gate,
	) {
	}

	/**
	 * @param array<string,mixed> $from
	 * @param array<string,mixed> $to
	 */
	public function cloneObject(array $from, array $to): ObjectData
	{
		// The copy is stored without ObjectSaver, so the gate is asked here:
		// nothing may be copied into the store's own records.
		$this->gate->requireWritable((string)$to['collection'], (string)$to['id'], Operation::Clone);

		$object = $this->storage->fetchObject($from['collection'], $from['id']);

		if (!$object instanceof ObjectData) {
			throw new \UnexpectedValueException('Unable to find object to clone');
		}
		$object->id = $to['id'];

		if ($this->storage->existsObject($to['collection'], $to['id'])) {
			throw new \DomainException(sprintf('Object with id %s already exists in %s', $to['id'], $to['collection']));
		}

		// The reviews and comments stay with the object they were written
		// about: the copy starts with none.
		foreach ($object->properties as $name => $property) {
			$emptied = AggregateProperty::emptied($property);
			if ($emptied instanceof PropertyData) {
				$object->properties->put($name, $emptied);
			}
		}

		// Reset onCreate and onUpdate date fields to current time
		$this->dateFieldResetter->resetOnCreateFields($object, $to['collection']);
		$this->dateFieldResetter->resetOnUpdateFields($object, $to['collection']);

		$this->storage->saveObject($to['collection'], $object);

		$this->storage->copyObjectFiles($from['collection'], $from['id'], $to['collection'], $to['id']);

		// The copy keeps its given id, so it took no ${oid} number; count it
		// as ObjectSaver does (object.created no longer does).
		$this->oids->recordCreate($to['collection'], false);

		$this->eventDispatcher->dispatch(CoreEvent::OBJECT_CREATED, new ObjectEventPayload($to['collection'], $object->id, $object));

		return $object;
	}
}
