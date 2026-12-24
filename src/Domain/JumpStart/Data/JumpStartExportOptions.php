<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Data;

/**
 * Tristate export filters: null = all, [] = none, list<string> = those ids.
 * collectionFilter scopes definitions; objectFilter scopes object data.
 *
 * `files` also collects the images and files of the exported objects, for a
 * caller that will write them into a zip beside the definition.
 *
 * `choices` decides the content a collection at a time and, when given,
 * takes the place of objectFilter and files: a collection without a choice
 * exports no objects.
 */
readonly class JumpStartExportOptions
{
	/**
	 * @param list<string>|null $schemaFilter
	 * @param list<string>|null $collectionFilter
	 * @param list<string>|null $objectFilter
	 * @param list<string>|null              $templateFilter
	 * @param array<string,CollectionChoice> $choices          by collection id
	 */
	public function __construct(
		public ?array $schemaFilter = null,
		public ?array $collectionFilter = null,
		public ?array $objectFilter = null,
		public ?array $templateFilter = null,
		public bool $files = false,
		public array $choices = [],
	) {
	}
}
