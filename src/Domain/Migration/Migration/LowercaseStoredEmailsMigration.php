<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Migration\Migration;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Index\Data\RowQuery;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Migration\Contract\MigrationInterface;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectPatcher;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * An email is stored in lowercase ({@see \TotalCMS\Domain\Property\Data\EmailData}).
 * An address saved before that keeps the case it was typed in until something
 * saves its object again, and for an account nothing may: the unique check,
 * which compares exactly, would then let `ann@example.com` sign up beside a
 * stored `Ann@Example.com`. Each such address is rewritten here, once.
 *
 * Only indexed email properties are read: those are the ones a lookup or a
 * unique check can find an object by. Any other is lowercased the next time
 * its object is saved. A property that keeps its case (`lowercase: false`) is
 * left alone.
 *
 * Two objects whose addresses differ only by case cannot both be rewritten
 * when the property is unique. The second is refused by the save, left as it
 * is, and named in the migrations log: which account is the real one is the
 * site owner's call.
 *
 * The writes are silent. Nothing about these objects changed that a webhook,
 * an automation or a search index should hear about.
 */
readonly class LowercaseStoredEmailsMigration implements MigrationInterface
{
	public function __construct(
		private CollectionLister $collections,
		private SchemaFetcher $schemas,
		private IndexRepository $index,
		private ObjectPatcher $patcher,
		private ActorContext $actors,
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function id(): string
	{
		return 'lowercase-stored-emails';
	}

	#[\Override]
	public function description(): string
	{
		return 'Store email addresses in lowercase.';
	}

	#[\Override]
	public function run(): int
	{
		$changed = 0;

		foreach ($this->collections->listAllCollections() as $collection) {
			foreach ($this->emailProperties($collection->id) as $property) {
				$changed += $this->lowercase($collection->id, $property);
			}
		}

		if ($changed > 0) {
			$this->logger->info('Stored email addresses in lowercase', ['objects' => $changed]);
		}

		return $changed;
	}

	/**
	 * The collection's indexed email properties that do not keep their case.
	 *
	 * @return list<string>
	 */
	private function emailProperties(string $collection): array
	{
		try {
			$schema = $this->schemas->fetchSchemaForCollection($collection);
		} catch (\Throwable) {
			return [];
		}

		$names = [];
		foreach ($schema->properties as $name => $definition) {
			if (!is_array($definition) || !in_array($name, $schema->index, true)) {
				continue;
			}

			$property = PropertyDefinition::fromArray($definition);
			if ($property->resolveType() === 'email' && ($property->settings['lowercase'] ?? true) !== false) {
				$names[] = (string)$name;
			}
		}

		return $names;
	}

	private function lowercase(string $collection, string $property): int
	{
		$mixed = RowQuery::all()->matching(
			[$property],
			static fn (array $row): bool => is_string($row[$property] ?? null) && $row[$property] !== strtolower($row[$property]),
		);

		$changed = 0;
		foreach ($this->index->find($collection, $mixed)->rows as $row) {
			$id    = (string)($row['id'] ?? '');
			$email = strtolower((string)($row[$property] ?? ''));

			try {
				$this->actors->runAs(Actor::system(), fn (): ObjectData => $this->patcher->patchObject($collection, $id, [$property => $email], silent: true));
				$changed++;
			} catch (\Throwable $e) {
				$this->logger->warning('An email address was left in the case it was stored in', [
					'collection' => $collection,
					'id'         => $id,
					'property'   => $property,
					'error'      => $e->getMessage(),
				]);
			}
		}

		return $changed;
	}
}
