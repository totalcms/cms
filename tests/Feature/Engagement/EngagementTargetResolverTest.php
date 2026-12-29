<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Exception\TargetNotConfigured;
use TotalCMS\Domain\Engagement\Exception\TargetNotFound;
use TotalCMS\Domain\Engagement\Service\EngagementCollections;
use TotalCMS\Domain\Engagement\Service\EngagementTargetResolver;

/**
 * Which field of which object a review or comment belongs to. The routes ask
 * before every write, and the aggregator before every count.
 */
beforeEach(function (): void {
	bootEngagementSite();
});

function targetResolver(): EngagementTargetResolver
{
	return engagementService(EngagementTargetResolver::class);
}

test('a collection knows whether it holds reviews or comments', function (): void {
	$collections = engagementService(EngagementCollections::class);

	expect($collections->kindOf('product-reviews'))->toBe(EngagementKind::Review)
		->and($collections->kindOf('product-comments'))->toBe(EngagementKind::Comment)
		->and($collections->kindOf('products'))->toBeNull()
		->and($collections->kindOf('no-such-collection'))->toBeNull();
});

test('every engagement collection is listed', function (): void {
	expect(engagementService(EngagementCollections::class)->all())->toBe(['article-likes', 'article-stars', 'other-reviews', 'product-comments', 'product-reviews']);
});

test('a collection made after the first question is still found', function (): void {
	$collections = engagementService(EngagementCollections::class);
	expect($collections->kindOf('late-reviews'))->toBeNull();

	engagementService(CollectionSaver::class)->saveCollection(['id' => 'late-reviews', 'schema' => 'reviews']);

	expect($collections->kindOf('late-reviews'))->toBe(EngagementKind::Review)
		->and($collections->all())->toContain('late-reviews');
});

test('a rating field naming the reviews collection resolves', function (): void {
	$target = targetResolver()->resolve(EngagementKind::Review, 'product-reviews', 'products', 'p1');

	expect($target)->toBeInstanceOf(EngagementTarget::class)
		->and($target->collection)->toBe('products')
		->and($target->id)->toBe('p1')
		->and($target->property)->toBe('rating')
		->and($target->kind)->toBe(EngagementKind::Review)
		->and($target->engagement)->toBe('product-reviews')
		->and($target->settings['max'])->toBe(5);
});

test('a comments field naming the comments collection resolves', function (): void {
	$target = targetResolver()->resolve(EngagementKind::Comment, 'product-comments', 'products', 'p1');

	expect($target->property)->toBe('comments')
		->and($target->kind)->toBe(EngagementKind::Comment)
		->and($target->settings['collection'])->toBe('product-comments');
});

test('a collection-level setting wins over the schema', function (): void {
	engagementService(CollectionSaver::class)->patchCollection('products', ['properties' => ['rating' => ['field' => 'rating', 'settings' => ['max' => 10]]]]);

	expect(targetResolver()->resolve(EngagementKind::Review, 'product-reviews', 'products', 'p1')->settings['max'])->toBe(10);
});

test('a reviews collection no field names is refused', function (): void {
	expect(fn () => targetResolver()->resolve(EngagementKind::Review, 'other-reviews', 'products', 'p1'))
		->toThrow(TargetNotConfigured::class, 'This object does not take reviews here.');
});

test('a comments collection no field names is refused', function (): void {
	expect(fn () => targetResolver()->resolve(EngagementKind::Comment, 'product-reviews', 'products', 'p1'))
		->toThrow(TargetNotConfigured::class, 'This object does not take comments here.');
});

test('a max a settings form stored as text is read as a number', function (): void {
	engagementService(CollectionSaver::class)->patchCollection('products', ['properties' => ['rating' => ['field' => 'rating', 'settings' => ['max' => '10']]]]);

	expect(targetResolver()->resolve(EngagementKind::Review, 'product-reviews', 'products', 'p1')->max())->toBe(10);
});

test('a collection may name the reviews collection the schema left out', function (): void {
	engagementService(CollectionSaver::class)->patchCollection('products', ['properties' => ['rating' => ['field' => 'rating', 'settings' => ['reviews' => 'other-reviews']]]]);

	expect(targetResolver()->resolve(EngagementKind::Review, 'other-reviews', 'products', 'p1')->property)->toBe('rating')
		->and(targetResolver()->propertiesPointingAt('other-reviews'))->toBe([['collection' => 'products', 'property' => 'rating']])
		->and(targetResolver()->propertiesPointingAt('product-reviews'))->toBe([]);
});

test('a rating field with no usable max is not configured', function (mixed $max): void {
	engagementService(CollectionSaver::class)->patchCollection('products', ['properties' => ['rating' => ['field' => 'rating', 'settings' => ['max' => $max]]]]);

	expect(fn () => targetResolver()->resolve(EngagementKind::Review, 'product-reviews', 'products', 'p1'))
		->toThrow(TargetNotConfigured::class);
})->with([0, -1, 'five', 2.5]);

test('a missing object is not found', function (): void {
	expect(fn () => targetResolver()->resolve(EngagementKind::Review, 'product-reviews', 'products', 'nope'))
		->toThrow(TargetNotFound::class, 'Not found.');
});

test('a collection that takes no reviews or comments says so, whether the object is there or not', function (string $collection, string $id): void {
	// The public routes must not tell a visitor which ids a collection holds.
	expect(fn () => targetResolver()->resolve(EngagementKind::Comment, 'product-comments', $collection, $id))
		->toThrow(TargetNotConfigured::class, 'This object does not take comments here.');
})->with([
	'a user that is there'    => ['auth', 'admin-user-test-com'],
	'a user that is not'      => ['auth', 'nobody'],
	'a collection that is not' => ['no-such-collection', 'p1'],
]);

test('one object may keep its reviews somewhere else, and a missing one there is still not found', function (): void {
	engagementService(CollectionSaver::class)->patchCollection('products', ['customProperties' => ['p2' => ['rating' => ['field' => 'rating', 'settings' => ['reviews' => 'other-reviews']]]]]);

	expect(targetResolver()->resolve(EngagementKind::Review, 'other-reviews', 'products', 'p2')->property)->toBe('rating')
		->and(fn () => targetResolver()->resolve(EngagementKind::Review, 'other-reviews', 'products', 'nope'))->toThrow(TargetNotFound::class)
		->and(fn () => targetResolver()->resolve(EngagementKind::Review, 'other-reviews', 'products', 'p1'))->toThrow(TargetNotConfigured::class);
});

test('a draft is not found', function (): void {
	expect(fn () => targetResolver()->resolve(EngagementKind::Review, 'product-reviews', 'products', 'hidden'))
		->toThrow(TargetNotFound::class, 'Not found.');
});

test('the fields that point at a engagement collection are listed', function (): void {
	expect(targetResolver()->propertiesPointingAt('product-reviews'))->toBe([['collection' => 'products', 'property' => 'rating']])
		->and(targetResolver()->propertiesPointingAt('product-comments'))->toBe([['collection' => 'products', 'property' => 'comments']])
		->and(targetResolver()->propertiesPointingAt('other-reviews'))->toBe([])
		->and(targetResolver()->propertiesPointingAt('products'))->toBe([]);
});
