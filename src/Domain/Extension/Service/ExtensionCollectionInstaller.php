<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\License\Exception\EditionFeatureException;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Gives a site the collection an extension keeps its records in, behind
 * {@see \TotalCMS\Domain\Extension\ExtensionContext::installCollection()}.
 *
 * It only ever creates. A collection that is there is the site's: one on the
 * schema asked for is taken as installed and left exactly as its owner has
 * it, and one on another schema is refused, because the extension would
 * otherwise write its records into somebody else's collection.
 */
final readonly class ExtensionCollectionInstaller
{
	public function __construct(
		private CollectionFetcher $collections,
		private CollectionSaver $saver,
		private SchemaFetcher $schemas,
		private ActorContext $actors,
	) {
	}

	/**
	 * @param array<string,mixed> $collection Collection settings, with at least `id` and `schema`
	 *
	 * @throws \InvalidArgumentException when `id` or `schema` is missing
	 * @throws \DomainException          when a collection of that id is on another schema, or the settings are refused
	 *
	 * @return bool true when the collection was created, false when it was already there or this site cannot have it
	 */
	public function install(string $extensionId, array $collection, LoggerInterface $logger): bool
	{
		$id     = (string)($collection['id'] ?? '');
		$schema = (string)($collection['schema'] ?? '');
		if ($id === '' || $schema === '') {
			throw new \InvalidArgumentException("installCollection needs an 'id' and a 'schema'.");
		}

		$existing = $this->collections->fetchCollection($id);
		if ($existing instanceof CollectionData) {
			if ($existing->schema !== $schema) {
				throw new \DomainException("A collection '{$id}' exists on the schema '{$existing->schema}'. Extension '{$extensionId}' needs that id on '{$schema}'.");
			}

			return false;
		}

		// installSchema() skips a site whose edition cannot have the schema;
		// the collection on it is skipped the same way, not failed.
		if (!$this->schemas->schemaExists($schema)) {
			$logger->notice("[{$extensionId}] installCollection skipped '{$id}': the schema '{$schema}' is not on this site.");

			return false;
		}

		try {
			// Whoever's request this runs in, the install is the site's own work.
			$this->actors->runAs(Actor::system(), fn (): CollectionData => $this->saver->saveCollection($collection));
		} catch (EditionFeatureException $e) {
			$logger->notice("[{$extensionId}] installCollection skipped '{$id}': " . $e->getMessage());

			return false;
		}

		return true;
	}
}
