<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Data\ActorKind;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Exception\EngagementRefused;
use TotalCMS\Domain\Engagement\Service\EngagementQuery;
use TotalCMS\Domain\Engagement\Service\EngagementTargetResolver;

/**
 * EngagementQuery against the engagement site: what a page holds, what an
 * item shows, and where the next page is.
 */
beforeEach(function (): void {
	bootEngagementSite();
	$this->query  = engagementService(EngagementQuery::class);
	$this->target = engagementService(EngagementTargetResolver::class)->resolve(EngagementKind::Review, 'product-reviews', 'products', 'p1');
});

test('an empty list is one of no pages', function (): void {
	expect($this->query->page($this->target, []))->toBe(['items' => [], 'total' => 0, 'page' => 1, 'pages' => 0, 'hasMore' => false]);
});

test('a page number below one is the first page', function (int|string $page): void {
	seedReview('r1');

	expect($this->query->page($this->target, ['page' => $page]))->toMatchArray(['page' => 1, 'total' => 1]);
})->with([0, -3, 'x', '']);

test('an unsupported sort is a 400 refusal', function (mixed $sort): void {
	try {
		$this->query->page($this->target, ['sort' => $sort]);
	} catch (EngagementRefused $refused) {
		expect($refused->getMessage())->toBe('Unsupported sort.')
			->and($refused->status())->toBe(400);

		return;
	}

	$this->fail('The sort was accepted.');
})->with([
	'a private field'  => ['userId'],
	'a bad direction'  => ['value:up'],
	'a list'           => [['created']],
	'something after'  => ['created;drop'],
	'a trailing break' => ["created\n"],
]);

test('an item is mine only for the member who wrote it', function (): void {
	seedReview('r1', ['user' => 'editor-user-test-com']);
	$stored = storedObject('product-reviews', 'r1');

	$mine = static fn (Actor $actor): bool => engagementService(EngagementQuery::class)->publicItem('product-reviews', $stored, $actor)['mine'];

	$member = static fn (string $id, string $collection): Actor => new Actor(ActorKind::Member, $id, $collection);

	expect($mine($member('editor-user-test-com', 'auth')))->toBeTrue()
		->and($mine($member('editor-user-test-com', 'members')))->toBeFalse()
		->and($mine($member('viewer-user-test-com', 'auth')))->toBeFalse()
		->and($mine(Actor::anonymous()))->toBeFalse();
});

test('an anonymous comment is nobody\'s', function (): void {
	seedComment('c1', ['userId' => '', 'userCollection' => '']);

	$item = $this->query->publicItem('product-comments', storedObject('product-comments', 'c1'), Actor::anonymous());

	expect($item['mine'])->toBeFalse()
		->and($item)->not->toHaveKeys(['userId', 'userCollection', 'email']);
});

test('the next page keeps the size, the sort and the template', function (): void {
	$url = $this->query->moreUrl($this->target, ['limit' => '500', 'sort' => 'value:desc', 'template' => 'reviews/item', 'page' => '1', 'junk' => 'x'], 2);

	expect($url)->toBe('/api/ratings/product-reviews/products/p1/list?page=2&limit=50&sort=value%3Adesc&template=reviews%2Fitem');
});
