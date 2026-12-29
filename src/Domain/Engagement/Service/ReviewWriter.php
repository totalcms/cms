<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Data\EngagementVerdict;
use TotalCMS\Domain\Engagement\Data\RatingAggregate;
use TotalCMS\Domain\Engagement\Exception\EngagementRefused;
use TotalCMS\Domain\Engagement\Exception\EngagementValidationException;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Payload\EngagementWritePayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Object\Exception\ObjectExistsException;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Translation\TranslationService;

/**
 * Stores a member's review of an object: one per member per object, under
 * an id derived from the two, so nothing the member sends says whose review
 * it is or what it is of.
 *
 * The caller has already been let in ({@see ReviewGate}). This checks what
 * was sent, asks the `ratings.before_write` listeners, and writes as the
 * system: the review's identity fields are server-only. The aggregate on
 * the object follows through {@see EngagementAggregator}'s listener, during
 * the write.
 */
final readonly class ReviewWriter
{
	public const int TITLE_MAX = 200;
	public const int BODY_MAX  = 10000;

	private const string APPROVED = 'approved';
	private const string PENDING  = 'pending';

	public function __construct(
		private ObjectFetcher $objects,
		private ObjectSaver $saver,
		private ObjectUpdater $updater,
		private ObjectRemover $remover,
		private ActorContext $actors,
		private EventDispatcher $events,
		private EngagementQuery $query,
		private AuthorName $names,
		private TranslationService $translator,
	) {
	}

	/**
	 * Create the caller's review, or change the one they have.
	 *
	 * @param array<mixed> $input `value` (required), `title`, `body`; anything else is ignored
	 *
	 * @throws EngagementValidationException the value is off the scale, or the text too long
	 * @throws EngagementRefused             reviews here cannot be changed, or a listener said no
	 *
	 * @return array{review: array<string,mixed>, aggregate: array<string,mixed>}
	 */
	public function save(EngagementTarget $target, Actor $actor, array $input): array
	{
		$id       = $this->idFor($target, $actor);
		$existing = $this->stored($target->engagement, $id);
		$data     = $this->validated($target, $input, $existing);

		if ($existing !== null && !$target->flag('allowChange', true)) {
			throw new EngagementRefused($this->translator->trans('rating.locked'));
		}
		$this->ask('save', $target, $actor, $data, $existing);

		$data['name'] = $this->names->of($actor);
		$this->actors->runAs(Actor::system(), function () use ($target, $actor, $id, $data, $existing): void {
			if ($existing === null) {
				try {
					$this->saver->saveObject($target->engagement, [
						'id'               => $id,
						'targetCollection' => $target->collection,
						'targetId'         => $target->id,
						'userCollection'   => $actor->authCollection,
						'userId'           => $actor->userId,
						'status'           => $this->statusOf($target, $data, null),
					] + $data);

					return;
				} catch (ObjectExistsException) {
					// The same member's other request got there first: change that one.
					$existing = $this->stored($target->engagement, $id) ?? [];
				}
			}

			$this->updater->updateObject($target->engagement, $id, ['status' => $this->statusOf($target, $data, $existing)] + $data + $existing);
		});

		return [
			'review'    => $this->query->publicItem($target->engagement, $this->stored($target->engagement, $id) ?? [], $actor),
			'aggregate' => $this->aggregate($target),
		];
	}

	/**
	 * Remove the caller's review.
	 *
	 * @throws EngagementRefused there is none (404), reviews here cannot be changed, or a listener said no
	 *
	 * @return array{aggregate: array<string,mixed>}
	 */
	public function delete(EngagementTarget $target, Actor $actor): array
	{
		$id       = $this->idFor($target, $actor);
		$existing = $this->stored($target->engagement, $id);

		if ($existing === null) {
			throw new EngagementRefused($this->translator->trans('rating.none_to_delete'), 404);
		}
		if (!$target->flag('allowChange', true)) {
			throw new EngagementRefused($this->translator->trans('rating.locked'));
		}
		$this->ask('delete', $target, $actor, [], $existing);

		$this->actors->runAs(Actor::system(), fn (): bool => $this->remover->deleteObject($target->engagement, $id));

		return ['aggregate' => $this->aggregate($target)];
	}

	/**
	 * The caller's own review as the public sees it, or null when they have none.
	 *
	 * @return array<string,mixed>|null
	 */
	public function mine(EngagementTarget $target, Actor $actor): ?array
	{
		$stored = $this->stored($target->engagement, $this->idFor($target, $actor));

		return $stored === null ? null : $this->query->publicItem($target->engagement, $stored, $actor);
	}

	/**
	 * The object's aggregate as it is stored now.
	 *
	 * @return array<string,mixed>
	 */
	public function aggregate(EngagementTarget $target): array
	{
		$stored = $this->stored($target->collection, $target->id)[$target->property] ?? [];

		return RatingAggregate::fromArray(is_array($stored) ? $stored : [], $target->max())->toArray();
	}

	private function idFor(EngagementTarget $target, Actor $actor): string
	{
		return ReviewId::derive($target->collection, $target->id, $actor->authCollection, $actor->userId);
	}

	/** @return array<string,mixed>|null */
	private function stored(string $collection, string $id): ?array
	{
		return $this->objects->existsObject($collection, $id) ? $this->objects->fetchObject($collection, $id)->toArray() : null;
	}

	/**
	 * The value and text to store. Text the caller did not send stays as it is.
	 *
	 * @param array<mixed>             $input
	 * @param array<string,mixed>|null $existing
	 *
	 * @return array{value: int, title: string, body: string}
	 */
	private function validated(EngagementTarget $target, array $input, ?array $existing): array
	{
		$max   = $target->max();
		$value = $input['value'] ?? null;
		if (is_string($value) && preg_match('/^[0-9]{1,9}\z/', $value) === 1) {
			$value = (int)$value;
		}
		if (!is_int($value) || $value < 1 || $value > $max) {
			throw new EngagementValidationException($this->translator->trans('rating.value_invalid', ['max' => (string)$max]));
		}

		// A like and a rating are a value and nothing else: words sent with
		// one are refused, and any an older review holds are dropped.
		if (!$target->takesWords()) {
			if (self::text($input, 'title', null) !== '' || self::text($input, 'body', null) !== '') {
				throw new EngagementValidationException($this->translator->trans('rating.no_words'));
			}

			return ['value' => $value, 'title' => '', 'body' => ''];
		}

		$title = self::text($input, 'title', $existing);
		$body  = self::text($input, 'body', $existing);
		if (mb_strlen($title) > self::TITLE_MAX) {
			throw new EngagementValidationException($this->translator->trans('rating.title_too_long'));
		}
		if (mb_strlen($body) > self::BODY_MAX) {
			throw new EngagementValidationException($this->translator->trans('rating.body_too_long'));
		}

		return ['value' => $value, 'title' => $title, 'body' => $body];
	}

	/**
	 * @param array<mixed>             $input
	 * @param array<string,mixed>|null $existing
	 */
	private static function text(array $input, string $key, ?array $existing): string
	{
		$value = array_key_exists($key, $input) ? $input[$key] : ($existing[$key] ?? '');

		return is_string($value) || is_int($value) || is_float($value) ? trim((string)$value) : '';
	}

	/**
	 * Let the `ratings.before_write` listeners refuse.
	 *
	 * @param array<string,mixed>      $data
	 * @param array<string,mixed>|null $existing
	 *
	 * @throws EngagementRefused
	 */
	private function ask(string $operation, EngagementTarget $target, Actor $actor, array $data, ?array $existing): void
	{
		$verdict = new EngagementVerdict($this->translator->trans('rating.not_accepted'));
		$this->events->dispatch(CoreEvent::RATINGS_BEFORE_WRITE, new EngagementWritePayload(
			$operation,
			$target->engagement,
			$target->collection,
			$target->id,
			$actor->authCollection,
			$actor->userId,
			$data,
			$existing,
			$verdict,
		));

		if ($verdict->denied()) {
			throw new EngagementRefused($verdict->message());
		}
	}

	/**
	 * Two settings hold a review back for a moderator. `moderate` holds
	 * words: stars alone are not held, and changing the words sends an
	 * approved review back. `moderateBelow` holds a low rating, with or
	 * without words: a review rated under it waits, and waits again when its
	 * author changes anything in it.
	 *
	 * A review that waited for one of those reasons is approved once none
	 * holds any more (the words taken out, the rating raised). Whatever a
	 * moderator set otherwise stays as it is.
	 *
	 * @param array{value: int, title: string, body: string} $data
	 * @param array<string,mixed>|null                       $existing
	 */
	private function statusOf(EngagementTarget $target, array $data, ?array $existing): string
	{
		if ($existing === null) {
			return self::held($target, $data) ? self::PENDING : self::APPROVED;
		}

		$current      = ($existing['status'] ?? '') === self::PENDING ? self::PENDING : self::APPROVED;
		$hasWords     = $data['title'] !== '' || $data['body'] !== '';
		$wordsChanged = $data['title'] !== ($existing['title'] ?? '') || $data['body'] !== ($existing['body'] ?? '');
		$changed      = $wordsChanged || $data['value'] !== ($existing['value'] ?? null);
		$low          = $data['value'] < $target->moderateBelow();

		if (($target->flag('moderate', false) && $wordsChanged && $hasWords) || ($low && $changed)) {
			return self::PENDING;
		}
		if ($current === self::PENDING && self::held($target, $existing) && !self::held($target, $data)) {
			return self::APPROVED;
		}

		return $current;
	}

	/**
	 * Whether the field's settings hold a review with this rating and these
	 * words for a moderator.
	 *
	 * @param array<string,mixed> $review
	 */
	private static function held(EngagementTarget $target, array $review): bool
	{
		$value = $review['value'] ?? null;
		if (is_int($value) && $value < $target->moderateBelow()) {
			return true;
		}

		return $target->flag('moderate', false) && (($review['title'] ?? '') !== '' || ($review['body'] ?? '') !== '');
	}
}
