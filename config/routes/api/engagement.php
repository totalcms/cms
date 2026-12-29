<?php

declare(strict_types=1);

use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Routing\RouteCollectorProxy;
use TotalCMS\Action\Engagement;
use TotalCMS\Middleware\Auth\DualAuthMiddleware;
use TotalCMS\Middleware\Auth\OptionalSessionMiddleware;
use TotalCMS\Middleware\Auth\SessionOnlyMiddleware;
use TotalCMS\Middleware\License\RatingsEditionMiddleware;
use TotalCMS\Middleware\Response\NoCacheMiddleware;
use TotalCMS\Middleware\Security\CommentsRateLimitMiddleware;
use TotalCMS\Middleware\Security\RatingsRateLimitMiddleware;

// Ratings, reviews and comments.
//
// The route arguments are `engagement` (the collection the reviews or comments
// are kept in), `target` and `targetId` (the object they are about). None is
// called `collection`: the public-operations path of DualAuthMiddleware and
// the collection edition gate read that name, and neither applies here.
return function (RouteCollectorProxyInterface $app): void {
	// A member's own review. Sessions only: a review belongs to a person.
	$app->group('/ratings/{engagement}/{target}/{targetId}', function (RouteCollectorProxy $group): void {
		$group->get('', Engagement\RatingMineAction::class)->setName('rating-mine');
		$group->put('', Engagement\RatingSaveAction::class)->setName('rating-save')->add(RatingsRateLimitMiddleware::class);
		$group->delete('', Engagement\RatingDeleteAction::class)->setName('rating-delete')->add(RatingsRateLimitMiddleware::class);
	})->add(NoCacheMiddleware::class)
		->add(SessionOnlyMiddleware::class)
		->add(RatingsEditionMiddleware::class)
		->add(DualAuthMiddleware::class);

	// Comments. Anyone may post one where the field allows it, so the post
	// asks for no credential; a signed-in member's request is checked as any
	// session request is. Changing or removing one is for its signed-in author.
	$app->group('/comments/{engagement}/{target}/{targetId}', function (RouteCollectorProxy $group): void {
		$group->post('', Engagement\CommentCreateAction::class)
			->setName('comment-create')
			->add(NoCacheMiddleware::class)
			->add(CommentsRateLimitMiddleware::class)
			->add(RatingsEditionMiddleware::class)
			->add(OptionalSessionMiddleware::class);

		$group->group('/{commentId}', function (RouteCollectorProxy $own): void {
			$own->put('', Engagement\CommentUpdateAction::class)->setName('comment-update');
			$own->delete('', Engagement\CommentDeleteAction::class)->setName('comment-delete');
		})->add(NoCacheMiddleware::class)
			->add(CommentsRateLimitMiddleware::class)
			->add(SessionOnlyMiddleware::class)
			->add(RatingsEditionMiddleware::class)
			->add(DualAuthMiddleware::class);
	});

	// The approved reviews and comments of a published object: public, as
	// the page that shows them is.
	$app->get('/ratings/{engagement}/{target}/{targetId}/list', Engagement\EngagementListAction::class)
		->setName('rating-list')
		->setArgument('kind', 'reviews')
		->add(RatingsEditionMiddleware::class);
	$app->get('/comments/{engagement}/{target}/{targetId}/list', Engagement\EngagementListAction::class)
		->setName('comment-list')
		->setArgument('kind', 'comments')
		->add(RatingsEditionMiddleware::class);
};
