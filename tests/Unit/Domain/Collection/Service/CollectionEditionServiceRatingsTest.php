<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionEditionService;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\License\Data\Edition;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaLister;

/**
 * Reviews and comments collections need the Ratings feature (Standard). A
 * custom schema that inherits either needs Custom Schemas (Pro) as well.
 *
 * `shop-reviews` stands for a custom schema inheriting `reviews`.
 */
function ratingsEditionService(Edition $edition): CollectionEditionService
{
	$schemas = test()->createStub(SchemaFetcher::class);
	$schemas->method('inheritsAny')->willReturnCallback(
		fn (string $id, array $targets): bool => in_array($id, $targets, true)
			|| ($id === 'shop-reviews' && in_array('reviews', $targets, true))
	);
	$schemas->method('isOrInherits')->willReturnCallback(
		fn (string $id, string $target): bool => $id === $target || ($id === 'shop-reviews' && $target === 'reviews')
	);
	$schemas->method('isCustomSchema')->willReturnCallback(fn (string $id): bool => $id === 'shop-reviews');

	$lister = test()->createStub(SchemaLister::class);
	$lister->method('listCustomSchemas')->willReturn([]);

	return new CollectionEditionService(
		editionsFor($edition),
		$schemas,
		$lister,
		test()->createStub(CollectionFetcher::class),
		test()->createStub(CollectionLister::class),
	);
}

test('Lite cannot use the reviews or comments schemas', function (): void {
	$service = ratingsEditionService(Edition::LITE);

	expect($service->isSchemaAccessible('reviews'))->toBeFalse()
		->and($service->isSchemaAccessible('comments'))->toBeFalse()
		->and($service->isSchemaAccessible('shop-reviews'))->toBeFalse();
});

test('Standard can use the reviews and comments schemas', function (): void {
	$service = ratingsEditionService(Edition::STANDARD);

	expect($service->isSchemaAccessible('reviews'))->toBeTrue()
		->and($service->isSchemaAccessible('comments'))->toBeTrue();
});

test('a custom schema that inherits reviews needs custom schemas too', function (): void {
	expect(ratingsEditionService(Edition::STANDARD)->isSchemaAccessible('shop-reviews'))->toBeFalse()
		->and(ratingsEditionService(Edition::PRO)->isSchemaAccessible('shop-reviews'))->toBeTrue();
});

test('Lite lists reviews and comments as inaccessible schemas', function (): void {
	expect(ratingsEditionService(Edition::LITE)->getInaccessibleSchemas())->toContain('reviews', 'comments')
		->and(ratingsEditionService(Edition::STANDARD)->getInaccessibleSchemas())->not->toContain('reviews')
		->not->toContain('comments');
});

test('reviews and comments report Standard as their required edition', function (): void {
	$service = ratingsEditionService(Edition::LITE);

	expect($service->getRequiredEditionForSchema('reviews'))->toBe(Edition::STANDARD)
		->and($service->getRequiredEditionForSchema('comments'))->toBe(Edition::STANDARD)
		->and($service->getRequiredEditionForSchema('shop-reviews'))->toBe(Edition::PRO);
});
