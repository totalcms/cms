<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Engagement\Data\ResponseKind;
use TotalCMS\Domain\Engagement\Data\ResponseTarget;
use TotalCMS\Domain\Engagement\Exception\ResponseRefused;
use TotalCMS\Domain\Engagement\Exception\TargetNotConfigured;
use TotalCMS\Domain\Engagement\Exception\TargetNotFound;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Translation\TranslationService;

/**
 * Decides whether a caller may comment on an object, before anything they
 * sent is looked at. The comment routes and the Twig form both ask here, so
 * a form is never shown that the route would refuse.
 */
final readonly class CommentGate
{
	public function __construct(
		private ResponseCollections $collections,
		private ResponseTargetResolver $targets,
		private AccessGuard $guard,
		private ObjectFetcher $objects,
		private TranslationService $translator,
	) {
	}

	/**
	 * The comments field of $collection/$id that keeps its comments in
	 * $responses.
	 *
	 * @throws ResponseRefused     $responses holds no comments (404)
	 * @throws TargetNotFound      the object is not there, or is a draft
	 * @throws TargetNotConfigured the object does not take comments from $responses
	 */
	public function find(string $responses, string $collection, string $id): ResponseTarget
	{
		if ($this->collections->kindOf($responses) !== ResponseKind::Comment) {
			throw new ResponseRefused('Comments collection not found.', 404);
		}

		return $this->targets->resolve(ResponseKind::Comment, $responses, $collection, $id);
	}

	/**
	 * The same field, for $actor to add a comment to.
	 *
	 * @throws ResponseRefused     as {@see find()}; or the thread is closed (403), signing in is required
	 *                             and nobody is (401), or the caller's groups do not let them comment (403)
	 * @throws TargetNotFound
	 * @throws TargetNotConfigured
	 */
	public function open(string $responses, string $collection, string $id, Actor $actor): ResponseTarget
	{
		$target = $this->find($responses, $collection, $id);

		$refusal = $this->refusal($target, $actor);
		if ($refusal instanceof ResponseRefused) {
			throw $refusal;
		}

		return $target;
	}

	/**
	 * Why $actor may not add a comment to the thread, or null when they may:
	 * what a widget shows in place of its form.
	 */
	public function refusal(ResponseTarget $target, Actor $actor): ?ResponseRefused
	{
		if ($this->closed($target)) {
			return new ResponseRefused($this->translator->trans('comments.closed'));
		}
		if (!$target->flag('requireLogin', false)) {
			return null;
		}
		if ($actor->userId === '') {
			return new ResponseRefused($this->translator->trans('comments.sign_in'), 401);
		}
		if (!$this->guard->groupAllows($actor, $target->responses, 'create')) {
			return new ResponseRefused($this->translator->trans('comments.not_allowed'));
		}

		return null;
	}

	/**
	 * Whether the thread takes no more comments: the field is closed for
	 * every object, or this object's own closing property is on.
	 */
	public function closed(ResponseTarget $target): bool
	{
		if ($target->flag('closed', false)) {
			return true;
		}

		$property = $target->settings['closedProperty'] ?? '';
		if (!is_string($property) || $property === '') {
			return false;
		}

		try {
			$value = $this->objects->fetchObject($target->collection, $target->id)->toArray()[$property] ?? false;
		} catch (\Throwable) {
			return false;
		}

		return is_scalar($value) && filter_var($value, FILTER_VALIDATE_BOOLEAN);
	}
}
