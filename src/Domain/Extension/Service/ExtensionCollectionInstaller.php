<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Extension\Data\CollectionInstall;
use TotalCMS\Domain\License\Exception\EditionFeatureException;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Gives a site the collection an extension keeps its records in, behind
 * {@see \TotalCMS\Domain\Extension\ExtensionContext::installCollection()}.
 *
 * It only ever creates. A collection that is there is the site's: one on the
 * schema asked for is taken as installed and left exactly as its owner has
 * it, and one on another schema is refused, because the extension would
 * otherwise write its records into somebody else's collection. One stored in
 * another format than the extension names is refused the same way: an
 * extension names a format when its own code depends on it.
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
	 * @throws \DomainException          when a collection of that id is on another schema or in another format than the one named, or the settings are refused
	 */
	public function install(string $extensionId, array $collection, LoggerInterface $logger): CollectionInstall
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

			$format = $collection['format'] ?? null;
			if (is_string($format) && $format !== '' && $existing->format !== $format) {
				throw new \DomainException("The collection '{$id}' is stored as '{$existing->format}'. Extension '{$extensionId}' needs it stored as '{$format}'.");
			}

			return CollectionInstall::Existing;
		}

		// installSchema() skips a site whose edition cannot have the schema;
		// the collection on it is skipped the same way, not failed.
		if (!$this->schemas->schemaExists($schema)) {
			$logger->notice("[{$extensionId}] installCollection skipped '{$id}': the schema '{$schema}' is not on this site.");

			return CollectionInstall::Skipped;
		}

		try {
			// Whoever's request this runs in, the install is the site's own work.
			$this->actors->runAs(Actor::system(), fn (): CollectionData => $this->saver->saveCollection($collection));
		} catch (EditionFeatureException $e) {
			$logger->notice("[{$extensionId}] installCollection skipped '{$id}': " . $e->getMessage());

			return CollectionInstall::Skipped;
		}

		return CollectionInstall::Created;
	}
}
