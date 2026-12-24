<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Data;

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
	 */
	public function __construct(
		public string $name,
		public array $collections,
		public bool $content = false,
		public bool $files = true,
		public string $description = '',
		public string $version = '1.0.0',
		public string $id = '',
	) {
	}
}
