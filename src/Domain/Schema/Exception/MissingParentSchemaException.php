<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Schema\Exception;

/**
 * A save into a collection whose schema inherits from a schema that is
 * missing or cannot be read.
 *
 * Without the parent the flattened schema has lost the parent's fields, and
 * an object built from it would be written back without their values. So the
 * save is refused and what is stored stays as it is.
 */
final class MissingParentSchemaException extends \DomainException
{
	/**
	 * @param list<string> $missing Ids of the parents that could not be read
	 */
	public function __construct(
		public readonly string $collection,
		public readonly string $schema,
		public readonly array $missing,
	) {
		$names = '"' . implode('", "', $missing) . '"';

		parent::__construct(sprintf(
			'Nothing was saved to "%s": its schema "%s" inherits from %s, which %s missing or cannot be read. '
			. 'Saving now would remove the values of the fields that come from %s. '
			. 'Put the schema back (switch its extension on again if it belongs to one), or take it out of inheritFrom.',
			$collection,
			$schema,
			$names,
			count($missing) === 1 ? 'is' : 'are',
			count($missing) === 1 ? 'it' : 'them',
		));
	}
}
