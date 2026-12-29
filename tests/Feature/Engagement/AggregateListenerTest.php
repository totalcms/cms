<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Engagement\Data\RebuildReport;
use TotalCMS\Domain\Engagement\Service\EngagementAggregator;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Payload\ImportEventPayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Object\Service\BulkObjectService;
use TotalCMS\Domain\Object\Service\ObjectImporter;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Query\Service\TemplateQuery;

use function TotalCMS\Slim\Pest\deleteJson;
use function TotalCMS\Slim\Pest\patchJson;

/**
 * A rated object keeps the count, sum and average of its approved reviews,
 * and a commented one the count of its approved comments. Whatever writes a
 * review (the routes, a moderator's PATCH, an import, a bulk delete), the
 * numbers on the object follow.
 */
beforeEach(function (): void {
	bootEngagementSite();
});

/** Count the saves of a product while $fn runs. */
function productSavesDuring(string $id, Closure $fn): int
{
	$saves = 0;
	engagementService(EventDispatcher::class)->listen(CoreEvent::OBJECT_UPDATED, static function (array $p) use (&$saves, $id): void {
		if ($p['collection'] === 'products' && $p['id'] === $id) {
			++$saves;
		}
	});
	$fn();

	return $saves;
}

test('an approved review is counted on its object', function (): void {
	seedReview('r1', ['value' => 4]);

	expect(productRating('p1'))->toEqual(['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4.0, 'counts' => [0, 0, 0, 1, 0]])
		->and(productRating('p2'))->toBe([]);
});

test('several reviews give a sum, an average and a count per value', function (): void {
	seedReview('r1', ['value' => 5, 'user' => 'a']);
	seedReview('r2', ['value' => 4, 'user' => 'b']);
	seedReview('r3', ['value' => 4, 'user' => 'c']);

	expect(productRating('p1'))->toEqual(['max' => 5, 'total' => 3, 'sum' => 13, 'average' => 4.33, 'counts' => [0, 0, 0, 2, 1]]);
});

test('a pending review does not count', function (): void {
	seedReview('r1', ['value' => 1, 'status' => 'pending']);

	expect(productRating('p1'))->toBe([]);
});

test('approving a review through the generic API counts it', function (): void {
	seedReview('r1', ['value' => 4, 'user' => 'a']);
	seedReview('r2', ['value' => 2, 'user' => 'b', 'body' => 'Meh', 'status' => 'pending']);
	expect(productRating('p1')['total'])->toBe(1);

	patchJson('/api/collections/product-reviews/r2', ['status' => 'approved'])->assertOk();

	expect(productRating('p1'))->toEqual(['max' => 5, 'total' => 2, 'sum' => 6, 'average' => 3.0, 'counts' => [0, 1, 0, 1, 0]]);
});

test('sending a review back to pending takes it out', function (): void {
	seedReview('r1', ['value' => 4]);

	patchJson('/api/collections/product-reviews/r1', ['status' => 'pending'])->assertOk();

	expect(productRating('p1'))->toEqual(['max' => 5, 'total' => 0, 'sum' => 0, 'average' => 0.0, 'counts' => [0, 0, 0, 0, 0]]);
});

test('a review moved to another object is counted there and no longer here', function (): void {
	$review = seedReview('r1', ['value' => 4]);

	asTheSite(fn () => engagementService(ObjectUpdater::class)->updateObject('product-reviews', 'r1', ['targetId' => 'p2'] + $review));

	expect(productRating('p1')['total'])->toBe(0)
		->and(productRating('p2'))->toEqual(['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4.0, 'counts' => [0, 0, 0, 1, 0]]);
});

test('a deleted review is no longer counted', function (): void {
	seedReview('r1', ['value' => 4, 'user' => 'a']);
	seedReview('r2', ['value' => 2, 'user' => 'b']);

	deleteJson('/api/collections/product-reviews/r2')->assertOk();

	expect(productRating('p1'))->toEqual(['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4.0, 'counts' => [0, 0, 0, 1, 0]]);
});

test('a bulk delete counts each object once, at the end', function (): void {
	seedReview('r1', ['value' => 5, 'user' => 'a']);
	seedReview('r2', ['value' => 4, 'user' => 'b']);
	seedReview('r3', ['value' => 3, 'user' => 'c']);
	seedReview('r4', ['value' => 1, 'user' => 'a', 'target' => 'p2']);

	$saves = productSavesDuring('p1', fn () => engagementService(BulkObjectService::class)->deleteMany('product-reviews', ['r1', 'r2', 'r4']));

	expect($saves)->toBe(1)
		->and(productRating('p1'))->toEqual(['max' => 5, 'total' => 1, 'sum' => 3, 'average' => 3.0, 'counts' => [0, 0, 1, 0, 0]])
		->and(productRating('p2')['total'])->toBe(0);
});

test('an import counts each object once, when it ends', function (): void {
	// As a batch importer does: suspend, import each object, then say it is done.
	$events   = engagementService(EventDispatcher::class);
	$importer = engagementService(ObjectImporter::class);
	$review   = fn (string $id, string $user, int $value): array => [
		'id' => $id, 'targetCollection' => 'products', 'targetId' => 'p1', 'userCollection' => 'auth',
		'userId' => $user, 'name' => 'A Member', 'value' => $value, 'status' => 'approved',
	];
	$events->suspendForImport('product-reviews');

	$saves = productSavesDuring('p1', fn () => asTheSite(function () use ($events, $importer, $review): void {
		$importer->importObject('product-reviews', $review('r1', 'a', 5));
		$importer->importObject('product-reviews', $review('r2', 'b', 3));
		expect(productRating('p1'))->toBe([]);

		$events->dispatch(CoreEvent::IMPORT_COMPLETED, new ImportEventPayload('product-reviews', 2, ['r1', 'r2']));
	}));

	expect($saves)->toBe(1)
		->and(productRating('p1'))->toEqual(['max' => 5, 'total' => 2, 'sum' => 8, 'average' => 4.0, 'counts' => [0, 0, 1, 0, 1]]);
});

test('a review imported on its own, as a queued job imports it, is counted at once', function (): void {
	// No batch is open here, so no import.completed will follow to count it.
	$importer = engagementService(ObjectImporter::class);
	$review   = [
		'id' => 'r1', 'targetCollection' => 'products', 'targetId' => 'p1', 'userCollection' => 'auth',
		'userId' => 'a', 'name' => 'A Member', 'value' => 5, 'status' => 'approved',
	];

	asTheSite(fn () => $importer->importObject('product-reviews', $review));
	expect(productRating('p1'))->toEqual(['max' => 5, 'total' => 1, 'sum' => 5, 'average' => 5.0, 'counts' => [0, 0, 0, 0, 1]]);

	asTheSite(fn () => $importer->updateObject('product-reviews', ['value' => 2] + $review));
	expect(productRating('p1'))->toEqual(['max' => 5, 'total' => 1, 'sum' => 2, 'average' => 2.0, 'counts' => [0, 1, 0, 0, 0]])
		->and(engagementService(EventDispatcher::class)->isImportSuspended('product-reviews'))->toBeFalse();
});

test('counting does not move the object\'s updated date', function (): void {
	seedReview('r1', ['value' => 4, 'user' => 'a']);
	seedReview('r2', ['value' => 2, 'user' => 'b']);
	engagementService(ObjectRemover::class)->deleteObject('product-reviews', 'r2');
	seedComment('c1');

	expect(productRating('p1')['total'])->toBe(1)
		->and(productComments('p1')['total'])->toBe(1)
		->and(storedObject('products', 'p1')['updated'])->toBe(ENGAGEMENT_PRODUCT_UPDATED);
});

test('a review that changes nothing does not save the object', function (): void {
	seedReview('r1', ['value' => 4]);

	$saves = productSavesDuring('p1', function (): void {
		seedReview('r2', ['value' => 1, 'user' => 'b', 'status' => 'pending']);
		patchJson('/api/collections/product-reviews/r1', ['title' => 'Edited by a moderator'])->assertOk();
	});

	expect($saves)->toBe(0);
});

test('a query can sort by the average', function (): void {
	seedReview('r1', ['value' => 3, 'target' => 'p1']);
	seedReview('r2', ['value' => 5, 'target' => 'p2']);

	$best  = engagementService(TemplateQuery::class)->collection('products', ['sort' => 'rating.average:desc']);
	$worst = engagementService(TemplateQuery::class)->collection('products', ['sort' => 'rating.average:asc', 'filter' => [['property' => 'rating.total', 'operator' => 'greater', 'value' => 0]]]);

	expect(array_slice(array_column($best->items, 'id'), 0, 2))->toBe(['p2', 'p1'])
		->and(array_column($worst->items, 'id'))->toBe(['p1', 'p2']);
});

test('an approved comment is counted on its object', function (): void {
	seedComment('c1', ['created' => '2026-09-05T14:02:11+00:00']);
	seedComment('c2', ['created' => '2026-09-07T08:00:00+00:00']);
	seedComment('c3', ['created' => '2026-09-09T08:00:00+00:00', 'status' => 'pending']);
	seedComment('c4', ['target' => 'p2', 'created' => '2026-09-08T08:00:00+00:00']);

	expect(productComments('p1'))->toBe(['total' => 2, 'latest' => '2026-09-07T08:00:00+00:00'])
		->and(productComments('p2'))->toBe(['total' => 1, 'latest' => '2026-09-08T08:00:00+00:00']);
});

test('approving a comment counts it', function (): void {
	seedComment('c1', ['status' => 'pending']);
	expect(productComments('p1'))->toBe([]);

	patchJson('/api/collections/product-comments/c1', ['status' => 'approved'])->assertOk();

	expect(productComments('p1')['total'])->toBe(1);
});

test('a draft object is still counted', function (): void {
	// A product taken offline for a day must not come back with old numbers.
	seedReview('r1', ['value' => 2, 'target' => 'hidden']);

	expect(productRating('hidden')['total'])->toBe(1);
});

test('a review of something that takes none is stored and counted nowhere', function (): void {
	seedEngagement('other-reviews', ['id' => 'r1', 'targetCollection' => 'products', 'targetId' => 'p1', 'userCollection' => 'auth', 'userId' => 'a', 'value' => 5, 'status' => 'approved']);
	seedReview('r2', ['target' => 'gone']);
	seedEngagement('product-reviews', ['id' => 'r3', 'targetCollection' => 'no-such-collection', 'targetId' => 'x', 'userCollection' => 'auth', 'userId' => 'a', 'value' => 5, 'status' => 'approved']);

	expect(productRating('p1'))->toBe([])
		->and(storedObject('product-reviews', 'r2'))->not->toBeNull();
});

test('a rebuild puts every object right, and a second one changes nothing', function (): void {
	seedReview('r1', ['value' => 4, 'user' => 'a']);
	seedReview('r2', ['value' => 2, 'user' => 'b', 'target' => 'p2']);
	// Numbers that have drifted from the reviews, as after a restored backup.
	$p1 = storedObject('products', 'p1');
	asTheSite(fn () => engagementService(ObjectUpdater::class)->updateObject('products', 'p1', ['rating' => ['max' => 5, 'total' => 99, 'sum' => 495, 'average' => 5.0, 'counts' => [0, 0, 0, 0, 99]]] + $p1, silent: true, preserveDates: true));

	$first  = engagementService(EngagementAggregator::class)->rebuildCollection('product-reviews');
	$second = engagementService(EngagementAggregator::class)->rebuildCollection('product-reviews');

	expect($first)->toBeInstanceOf(RebuildReport::class)
		->and($first->updated)->toBe(1)
		->and($first->orphans)->toBe(0)
		->and($first->pruned)->toBe(0)
		->and(productRating('p1'))->toEqual(['max' => 5, 'total' => 1, 'sum' => 4, 'average' => 4.0, 'counts' => [0, 0, 0, 1, 0]])
		->and($second->updated)->toBe(0)
		->and($second->unchanged)->toBe($first->updated + $first->unchanged)
		->and(storedObject('products', 'p1')['updated'])->toBe(ENGAGEMENT_PRODUCT_UPDATED);
});

test('a rebuild resets an object whose reviews are all gone', function (): void {
	$p2 = storedObject('products', 'p2');
	asTheSite(fn () => engagementService(ObjectUpdater::class)->updateObject('products', 'p2', ['rating' => ['max' => 5, 'total' => 3, 'sum' => 15, 'average' => 5.0, 'counts' => [0, 0, 0, 0, 3]]] + $p2, silent: true, preserveDates: true));

	$report = engagementService(EngagementAggregator::class)->rebuildCollection('product-reviews');

	expect($report->updated)->toBe(1)
		->and(productRating('p2')['total'])->toBe(0);
});

test('a rebuild reports reviews whose object is gone, and removes them when asked', function (): void {
	seedReview('r1', ['value' => 4]);
	seedReview('r2', ['target' => 'gone', 'user' => 'a']);
	seedReview('r3', ['target' => 'gone', 'user' => 'b']);

	$report = engagementService(EngagementAggregator::class)->rebuildCollection('product-reviews');

	expect($report->orphans)->toBe(2)
		->and($report->pruned)->toBe(0)
		->and(storedObject('product-reviews', 'r2'))->not->toBeNull();

	$pruned = engagementService(EngagementAggregator::class)->rebuildCollection('product-reviews', prune: true);

	expect($pruned->orphans)->toBe(2)
		->and($pruned->pruned)->toBe(2)
		->and(storedObject('product-reviews', 'r2'))->toBeNull()
		->and(storedObject('product-reviews', 'r3'))->toBeNull()
		->and(storedObject('product-reviews', 'r1'))->not->toBeNull();
});

test('a lowered max clamps the old values on the next rebuild', function (): void {
	seedReview('r1', ['value' => 5, 'user' => 'a']);
	seedReview('r2', ['value' => 2, 'user' => 'b']);
	engagementService(CollectionSaver::class)->patchCollection('products', ['properties' => ['rating' => ['field' => 'rating', 'settings' => ['max' => 3]]]]);

	engagementService(EngagementAggregator::class)->rebuildCollection('product-reviews');

	expect(productRating('p1'))->toEqual(['max' => 3, 'total' => 2, 'sum' => 5, 'average' => 2.5, 'counts' => [0, 1, 1]]);
});

test('reviews stop counting once the object keeps its reviews elsewhere', function (): void {
	seedReview('r1', ['value' => 5, 'user' => 'a']);
	expect(productRating('p1')['total'])->toBe(1);
	engagementService(CollectionSaver::class)->patchCollection('products', ['properties' => ['rating' => ['field' => 'rating', 'settings' => ['max' => 5, 'reviews' => 'other-reviews']]]]);

	$report = engagementService(EngagementAggregator::class)->rebuildCollection('other-reviews');

	expect(productRating('p1'))->toEqual(['max' => 5, 'total' => 0, 'sum' => 0, 'average' => 0, 'counts' => [0, 0, 0, 0, 0]])
		->and($report->updated)->toBe(1)
		->and(storedObject('product-reviews', 'r1'))->not->toBeNull();
});

test('a review outlives its author, and still counts', function (): void {
	seedReview('r1', ['value' => 4, 'user' => 'blogger-user-test-com']);

	asTheSite(fn () => engagementService(ObjectRemover::class)->deleteObject('auth', 'blogger-user-test-com'));

	expect(storedObject('auth', 'blogger-user-test-com'))->toBeNull()
		->and(storedObject('product-reviews', 'r1'))->not->toBeNull()
		->and(productRating('p1'))->toMatchArray(['total' => 1, 'sum' => 4]);

	engagementService(EngagementAggregator::class)->rebuildCollection('product-reviews');

	expect(productRating('p1'))->toMatchArray(['total' => 1, 'sum' => 4]);
});

test('a rebuild of a collection that holds no reviews or comments does nothing', function (): void {
	$report = engagementService(EngagementAggregator::class)->rebuildCollection('products');

	expect([$report->updated, $report->unchanged, $report->orphans, $report->pruned])->toBe([0, 0, 0, 0]);
});

test('a rebuild counts comments too', function (): void {
	seedComment('c1', ['created' => '2026-09-05T14:02:11+00:00']);
	$p1 = storedObject('products', 'p1');
	asTheSite(fn () => engagementService(ObjectUpdater::class)->updateObject('products', 'p1', ['comments' => ['total' => 40, 'latest' => '']] + $p1, silent: true, preserveDates: true));

	engagementService(EngagementAggregator::class)->rebuildCollection('product-comments');

	expect(productComments('p1'))->toBe(['total' => 1, 'latest' => '2026-09-05T14:02:11+00:00']);
});
