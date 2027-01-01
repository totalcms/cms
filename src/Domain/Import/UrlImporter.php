<?php

namespace TotalCMS\Domain\Import;

use Cake\Chronos\Chronos;
use Embed\Embed;
use League\Uri\Uri;
use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Payload\ImportEventPayload;
use TotalCMS\Domain\Event\Payload\ObjectEventPayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Repository\ObjectRepository;
use TotalCMS\Domain\Property\Data\SlugData;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

readonly class UrlImporter
{
	public LoggerInterface $logger;

	public function __construct(
		private ObjectRepository $storage,
		private EventDispatcher $eventDispatcher,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::UrlImporter);
	}

	/** @param array<string,mixed> $properties */
	public function import(string $collection, string $link, array $properties = []): void
	{
		$this->validate($link);

		try {
			$embed = new Embed();
			$info  = $embed->get($link);

			$id = SlugData::slugify($info->title ?? $link);

			$uri    = Uri::createFromString($link);
			$domain = $uri->getHost();

			if ($this->storage->existsObject($collection, $id)) {
				// Deal with duplicate IDs
				$id = uniqid($id . '-');
			}

			$record                = $properties;
			$record['id']          = $id;
			$record['url']         = $info->url;
			$record['title']       = $info->title;
			$record['description'] = $info->description;
			$record['domain']      = $domain;
			$record['hidden']      = true;
			$record['date']        = Chronos::now()->format('c');

			$savedObject = new ObjectData($record['id'], $record);
			$this->storage->saveObject($collection, $savedObject);
			// @todo Add logic that will download the image and save it to the post

			// Per-object import event so listeners get the same notification
			// shape they would for any other importer. UrlImporter bypasses
			// ObjectSaver so we dispatch this manually.
			$this->eventDispatcher->dispatch(
				CoreEvent::IMPORT_CREATED,
				new ObjectEventPayload($collection, $savedObject->id, $savedObject),
			);

			$this->eventDispatcher->dispatch(CoreEvent::IMPORT_COMPLETED, new ImportEventPayload($collection, 1, [$record['id']]));
		} catch (\Exception $exception) {
			$this->logger->error(
				sprintf('Error importing URL: %s', $exception->getMessage())
			);
		}
	}

	/**
	 * Refused as the CSV and JSON importers refuse a file they cannot read,
	 * which the error handler answers with a 400.
	 */
	private function validate(string $link): void
	{
		if (trim($link) === '') {
			throw new \InvalidArgumentException('A link is required');
		}

		if (filter_var($link, FILTER_VALIDATE_URL) === false) {
			throw new \InvalidArgumentException('Invalid URL');
		}
	}
}
