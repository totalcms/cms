<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Docs\Service;

/** What a docs URL points at: a page, a static file, or nothing. */
final readonly class DocsResource
{
	public const string MISSING  = 'missing';
	public const string JSON     = 'json';
	public const string IMAGE    = 'image';
	public const string MARKDOWN = 'markdown';
	public const string HTML     = 'html';

	public function __construct(
		public string $kind,
		public string $page,
		public string $path = '',
		public string $mime = '',
	) {
	}

	public function is(string $kind): bool
	{
		return $this->kind === $kind;
	}
}
