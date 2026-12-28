<?php

declare(strict_types=1);

use TotalCMS\Domain\Engagement\Service\ReviewId;

/*
 * A member has one review per object. Its id is worked out from who and
 * what, so a second save finds the first and no lookup is needed.
 */

test('derive is stable and shaped', function (): void {
	$id = ReviewId::derive('products', 'p1', 'members', 'jo');

	expect($id)->toMatch('/^r[0-9a-f]{16}$/')
		->and(ReviewId::derive('products', 'p1', 'members', 'jo'))->toBe($id);
});

test('each part changes the id', function (): void {
	$id = ReviewId::derive('products', 'p1', 'members', 'jo');

	expect(ReviewId::derive('services', 'p1', 'members', 'jo'))->not->toBe($id)
		->and(ReviewId::derive('products', 'p2', 'members', 'jo'))->not->toBe($id)
		->and(ReviewId::derive('products', 'p1', 'auth', 'jo'))->not->toBe($id)
		->and(ReviewId::derive('products', 'p1', 'members', 'sam'))->not->toBe($id);
});

test('separator prevents boundary collisions', function (): void {
	expect(ReviewId::derive('a/b', 'c', 'u', 'x'))->not->toBe(ReviewId::derive('a', 'b/c', 'u', 'x'))
		->and(ReviewId::derive('ab', 'c', 'u', 'x'))->not->toBe(ReviewId::derive('a', 'bc', 'u', 'x'))
		->and(ReviewId::derive('a', 'b', 'cu', 'x'))->not->toBe(ReviewId::derive('a', 'b', 'c', 'ux'));
});
