<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Export\Data;

use TotalCMS\Domain\JumpStart\Data\CollectionChoice;

/**
 * What somebody asked to share: which collections, under what name, and
 * whether their content goes too.
 */
final readonly class ShareRequest
{
	/**
	 * @param list<string> $collections the collections to share; their schemas follow
	 * @param bool         $content     also share the objects in them. Off unless asked for.
	 * @param bool         $files       with the content, also its images and files
	 * @param string       $id          `vendor/name`, for a package that will be listed in the store
	 * @param array<string,CollectionChoice> $choices what to take from a collection, by id. One that is
	 *                                               not named follows $content and $files.
	 * @param list<string>                   $schemas more schemas to share, beside the ones the collections bring
	 */
	public function __construct(
		public string $name,
		public array $collections,
		public bool $content = false,
		public bool $files = true,
		public string $description = '',
		public string $version = '1.0.0',
		public string $id = '',
		public array $choices = [],
		public array $schemas = [],
	) {
	}

	public function choiceFor(string $collectionId): CollectionChoice
	{
		return $this->choices[$collectionId]
			?? new CollectionChoice($this->content ? CollectionChoice::ALL : CollectionChoice::NONE, files: $this->files);
	}
}
