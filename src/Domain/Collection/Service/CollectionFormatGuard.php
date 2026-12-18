<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Collection\Service;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Index\Repository\IndexRepository;
use TotalCMS\Domain\Schema\Exception\MissingParentSchemaException;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Storage\Sqlite\SqliteSupportCheck;
use TotalCMS\Domain\Storage\Sqlite\TableLayoutFactory;

/**
 * Whether a collection may be given a storage format, asked before it is
 * created and before it is converted.
 *
 * A sqlite collection has only its database: there are no object files to
 * rebuild it from. So the questions are asked while the answer can still be
 * "use JSON".
 */
final readonly class CollectionFormatGuard
{
	public function __construct(
		private SqliteSupportCheck $sqliteSupport,
		private IndexRepository $index,
		private SchemaFetcher $schemaFetcher,
	) {
	}

	/**
	 * A new collection `$id` with `$schema` may be stored as `$format`.
	 *
	 * @throws \DomainException with the reason when it may not
	 */
	public function assertCanCreate(string $format, string $id, string $schema): void
	{
		if ($format !== CollectionData::FORMAT_SQLITE) {
			// Deleting a collection removes its record and keeps its folder.
			// A collection of files made over a SQLite collection's database
			// would list objects it cannot open, and lose them at its first
			// rebuild.
			if ($this->index->holdsData($id)) {
				throw new \DomainException(sprintf("The folder of '%s' holds the database of a SQLite collection, with its objects. Create the collection with the SQLite storage format to get them back, or remove the folder's .collection.db file first to start empty.", $id));
			}

			return;
		}

		$this->assertSiteSupportsSqlite();

		if ($schema !== '') {
			$this->assertSchemaFitsSqlite($schema, array_keys($this->schemaFetcher->fetchSchema($schema)->properties));
		}
	}

	/**
	 * A collection whose schema has lost a parent cannot be converted. The
	 * conversion writes each object as the schema reads it now, without the
	 * missing parent's fields, and then removes what it read from.
	 *
	 * @throws MissingParentSchemaException
	 */
	public function assertSchemaComplete(string $collection, string $schema): void
	{
		$missing = $this->schemaFetcher->missingParents($schema);
		if ($missing !== []) {
			throw new MissingParentSchemaException($collection, $schema, $missing);
		}
	}

	/**
	 * @throws \DomainException when the data folder cannot hold a database
	 */
	public function assertSiteSupportsSqlite(): void
	{
		$failure = $this->sqliteSupport->failure();
		if ($failure !== null) {
			throw new \DomainException('This site cannot use the SQLite storage format. ' . $failure);
		}
	}

	/**
	 * In a table the second of two properties that differ only by case has a
	 * column with a made-up name, and which property owns it changes when
	 * the first is removed. A copy of object files recovers from its files;
	 * a table that is the data has none.
	 *
	 * @param array<int|string> $properties the schema's property names
	 *
	 * @throws \DomainException
	 */
	public function assertSchemaFitsSqlite(string $schema, array $properties): void
	{
		$clashes = TableLayoutFactory::caseClashes($properties);
		if ($clashes !== []) {
			throw new \DomainException(sprintf("The SQLite storage format cannot be used with the schema '%s': '%s' and another property differ only by case. Rename one of them first.", $schema, $clashes[0]));
		}
	}
}
