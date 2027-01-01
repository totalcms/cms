<?php

declare(strict_types=1);

use TotalCMS\Domain\Import\UrlImporter;
use TotalCMS\Support\ContainerFactory;

// A link is checked before anything is fetched. These two are refused the
// way the CSV and JSON importers refuse a file, which answers with a 400.

test('the container builds it', function (): void {
	expect(ContainerFactory::build()->get(UrlImporter::class))->toBeInstanceOf(UrlImporter::class);
});

test('no link is refused', function (string $link): void {
	$importer = ContainerFactory::build()->get(UrlImporter::class);

	expect(fn () => $importer->import('links', $link))->toThrow(InvalidArgumentException::class, 'A link is required');
})->with(['', '   ']);

test('a link that is not a URL is refused', function (string $link): void {
	$importer = ContainerFactory::build()->get(UrlImporter::class);

	expect(fn () => $importer->import('links', $link))->toThrow(InvalidArgumentException::class, 'Invalid URL');
})->with(['not a url', 'example.com/page', '/just/a/path']);
