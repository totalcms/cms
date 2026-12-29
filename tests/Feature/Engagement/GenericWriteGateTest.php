<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Access\Data\Operation;
use TotalCMS\Domain\Auth\Access\Exception\AccessDeniedException;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Data\ActorKind;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Engagement\Service\ReviewId;
use TotalCMS\Domain\Object\Service\ObjectWriteGate;

use function TotalCMS\Slim\Pest\deleteJson;
use function TotalCMS\Slim\Pest\patchJson;
use function TotalCMS\Slim\Pest\postJson;

/**
 * Reviews and comments are created through their own routes, which decide
 * who wrote them. The generic object API would let a member with a `create`
 * grant write a review in another member's name, or sit on the id that
 * member's review will get, so it refuses the create. Moderating (update,
 * delete) through it stays possible for whoever the access groups allow.
 *
 * `editor-user-test-com` is in a group that grants every operation on every
 * collection.
 */
beforeEach(function (): void {
	bootEngagementSite();
});

test('a member cannot create a review through the generic API', function (): void {
	$id = ReviewId::derive('products', 'p1', 'auth', 'blogger-user-test-com');
	signInAs($this->app, 'editor-user-test-com', '');

	$response = postJson('/api/collections/product-reviews', ['id' => $id, 'value' => 5, 'status' => 'approved']);

	$response->assertStatus(403);
	expect(responseJson($response)['error']['message'] ?? '')->toContain('Reviews and comments are created through the rating and comment routes.')
		->and(storedObject('product-reviews', $id))->toBeNull();
});

test('a member cannot create a comment through the generic API', function (): void {
	signInAs($this->app, 'editor-user-test-com', '');

	postJson('/api/collections/product-comments', ['id' => 'c1', 'body' => 'First!', 'status' => 'approved'])->assertStatus(403);

	expect(storedObject('product-comments', 'c1'))->toBeNull();
});

test('an admin can create a review through the generic API', function (): void {
	postJson('/api/collections/product-reviews', ['id' => 'imported-1', 'value' => 5, 'status' => 'approved'])->assertOk();

	expect(storedObject('product-reviews', 'imported-1'))->not->toBeNull();
});

test('the gate refuses a clone or a generated import by a member too', function (Operation $operation): void {
	// The clone route and the factory store without ObjectSaver and ask the
	// gate themselves; each must meet the same rule as a create.
	$member = new Actor(kind: ActorKind::Member, userId: 'editor-user-test-com', authCollection: 'auth');
	$gate   = engagementService(ObjectWriteGate::class);

	expect(fn () => engagementService(ActorContext::class)->runAs($member, fn () => $gate->requireWritable('product-reviews', 'r1-copy', $operation)))
		->toThrow(AccessDeniedException::class, 'Reviews and comments are created through the rating and comment routes.');
})->with([Operation::Clone, Operation::Import]);

test('the gate lets a member update or delete a review', function (Operation $operation): void {
	$member = new Actor(kind: ActorKind::Member, userId: 'editor-user-test-com', authCollection: 'auth');
	$gate   = engagementService(ObjectWriteGate::class);

	engagementService(ActorContext::class)->runAs($member, fn () => $gate->requireWritable('product-reviews', 'r1', $operation));

	expect(true)->toBeTrue();
})->with([Operation::Update, Operation::Delete]);

test('a member still creates objects in other collections', function (): void {
	signInAs($this->app, 'editor-user-test-com', '');

	postJson('/api/collections/products', ['id' => 'p3', 'title' => 'By a member'])->assertOk();

	expect(storedObject('products', 'p3'))->not->toBeNull();
});

test('a member with an update grant can moderate a review', function (): void {
	seedEngagement('product-reviews', ['id' => 'r1', 'targetCollection' => 'products', 'targetId' => 'p1', 'userCollection' => 'auth', 'userId' => 'blogger-user-test-com', 'value' => 4, 'body' => 'Good', 'status' => 'pending']);
	signInAs($this->app, 'editor-user-test-com', '');

	patchJson('/api/collections/product-reviews/r1', ['status' => 'approved'])->assertOk();

	expect(storedObject('product-reviews', 'r1')['status'])->toBe('approved');
});

test('a moderator cannot change who wrote a review or what it is about', function (): void {
	seedEngagement('product-reviews', ['id' => 'r1', 'targetCollection' => 'products', 'targetId' => 'p1', 'userCollection' => 'auth', 'userId' => 'blogger-user-test-com', 'name' => 'Blogger', 'value' => 4, 'status' => 'approved']);
	signInAs($this->app, 'editor-user-test-com', '');

	patchJson('/api/collections/product-reviews/r1', ['userId' => 'editor-user-test-com', 'targetId' => 'p2', 'name' => 'Someone else', 'status' => 'pending'])->assertOk();

	$stored = storedObject('product-reviews', 'r1');
	expect($stored['userId'])->toBe('blogger-user-test-com')
		->and($stored['targetId'])->toBe('p1')
		->and($stored['name'])->toBe('Blogger')
		->and($stored['status'])->toBe('pending');
});

test('a member with a delete grant can remove a review', function (): void {
	seedEngagement('product-reviews', ['id' => 'r1', 'targetCollection' => 'products', 'targetId' => 'p1', 'userCollection' => 'auth', 'userId' => 'blogger-user-test-com', 'value' => 1, 'status' => 'approved']);
	signInAs($this->app, 'editor-user-test-com', '');

	deleteJson('/api/collections/product-reviews/r1')->assertOk();

	expect(storedObject('product-reviews', 'r1'))->toBeNull();
});
