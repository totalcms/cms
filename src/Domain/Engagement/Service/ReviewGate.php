<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Exception\EngagementRefused;
use TotalCMS\Domain\Engagement\Exception\TargetNotConfigured;
use TotalCMS\Domain\Engagement\Exception\TargetNotFound;
use TotalCMS\Domain\Translation\TranslationService;

/**
 * Whether a caller may review an object, and through which field. The
 * rating routes and the rating form in a template ask the same question
 * here, so a form is never shown that the route would refuse.
 */
final readonly class ReviewGate
{
	public function __construct(
		private EngagementCollections $collections,
		private EngagementTargetResolver $targets,
		private AccessGuard $guard,
		private TranslationService $translator,
	) {
	}

	/**
	 * The rating field of $collection/$id that keeps its reviews in
	 * $engagement, for a signed-in $actor.
	 *
	 * @param bool $write the caller is saving or removing a review, so their
	 *                    access groups must let them create in $engagement
	 *
	 * @throws EngagementRefused     nobody is signed in (401), $engagement holds no reviews (404),
	 *                             or the caller's groups do not let them review (403)
	 * @throws TargetNotFound      the object is not there, or is a draft
	 * @throws TargetNotConfigured the object does not take reviews from $engagement
	 */
	public function open(string $engagement, string $collection, string $id, Actor $actor, bool $write): EngagementTarget
	{
		// A review belongs to a person: not to an API key, and not to nobody.
		if ($actor->userId === '') {
			throw new EngagementRefused($this->translator->trans('rating.sign_in'), 401);
		}
		if ($this->collections->kindOf($engagement) !== EngagementKind::Review) {
			throw new EngagementRefused('Reviews collection not found.', 404);
		}
		if ($write && !$this->guard->groupAllows($actor, $engagement, 'create')) {
			throw new EngagementRefused($this->translator->trans('rating.not_allowed'));
		}

		return $this->targets->resolve(EngagementKind::Review, $engagement, $collection, $id);
	}
}
