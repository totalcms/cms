<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Engagement\Data\CommentAggregate;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Data\EngagementVerdict;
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
 * Stores a comment on an object, from a signed-in member or a visitor.
 *
 * The caller has already been let in ({@see CommentGate}). This checks what
 * was sent, asks the `comments.before_write` listeners, and writes as the
 * system: who wrote a comment, what it is about and whether it is approved
 * are never taken from the request. A member's name comes from their user
 * record; a visitor gives one. The aggregate on the object follows through
 * {@see EngagementAggregator}'s listener, during the write.
 */
final readonly class CommentWriter
{
	public const int BODY_MAX    = 5000;
	public const int NAME_MAX    = 80;
	public const int EMAIL_MAX   = 254;
	public const int WEBSITE_MAX = 2000;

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
	 * Add a comment.
	 *
	 * @param array<mixed> $input `body` (required), `website`, and from a visitor `name` (required) and `email`
	 *
	 * @throws EngagementValidationException a field is missing, too long or not what it should be
	 * @throws EngagementRefused             a listener said no
	 *
	 * @return array{comment: array<string,mixed>, aggregate: array{total: int, latest: string}, visible: bool}
	 */
	public function create(EngagementTarget $target, Actor $actor, array $input): array
	{
		$data = $this->validated($actor, $input);
		$this->ask('create', $target, $actor, $data, null);

		$fields = $this->fields($target, $actor, $data);
		$this->actors->runAs(Actor::system(), function () use ($target, &$fields): void {
			// An id is twelve random hex digits: one already taken is not
			// expected, and a second draw settles it.
			for ($try = 0; ; ++$try) {
				try {
					$this->saver->saveObject($target->engagement, $fields);

					return;
				} catch (ObjectExistsException $taken) {
					if ($try >= 3) {
						throw $taken;
					}
					$fields['id'] = self::newId();
				}
			}
		});

		return $this->answer($target, $actor, $this->stored($target->engagement, $fields['id']) ?? $fields);
	}

	/**
	 * What {@see create()} would have answered, with nothing written and no
	 * listener asked: the answer a bot gets, so it cannot tell it was caught.
	 *
	 * @param array<mixed> $input
	 *
	 * @throws EngagementValidationException as a real comment would be refused
	 *
	 * @return array{comment: array<string,mixed>, aggregate: array{total: int, latest: string}, visible: bool}
	 */
	public function decoy(EngagementTarget $target, Actor $actor, array $input): array
	{
		$now    = date(DATE_ATOM);
		$fields = $this->fields($target, $actor, $this->validated($actor, $input)) + ['created' => $now, 'updated' => $now];
		$answer = $this->answer($target, $actor, $fields);

		if ($answer['visible']) {
			$answer['aggregate'] = ['total' => $answer['aggregate']['total'] + 1, 'latest' => $now];
		}

		return $answer;
	}

	/**
	 * Change the words of the caller's own comment.
	 *
	 * @param array<mixed> $input `body`; anything else is ignored
	 *
	 * @throws EngagementValidationException the words are missing or too long
	 * @throws EngagementRefused             nobody is signed in (401), there is no such comment here (404),
	 *                                     it is not the caller's, or a listener said no
	 *
	 * @return array{comment: array<string,mixed>, aggregate: array{total: int, latest: string}, visible: bool}
	 */
	public function update(EngagementTarget $target, Actor $actor, string $commentId, array $input): array
	{
		$existing = $this->own($target, $actor, $commentId);
		$body     = $this->body($input);
		$this->ask('update', $target, $actor, ['body' => $body], $existing);

		// Changed words wait for a moderator again where comments are moderated.
		$status = ($existing['status'] ?? '') === self::APPROVED ? self::APPROVED : self::PENDING;
		if ($target->flag('moderate', true) && $body !== ($existing['body'] ?? '')) {
			$status = self::PENDING;
		}

		$this->actors->runAs(Actor::system(), fn (): mixed => $this->updater->updateObject(
			$target->engagement,
			$commentId,
			['body' => $body, 'status' => $status] + $existing,
		));

		return $this->answer($target, $actor, $this->stored($target->engagement, $commentId) ?? []);
	}

	/**
	 * Remove the caller's own comment.
	 *
	 * @throws EngagementRefused as {@see update()}
	 *
	 * @return array{aggregate: array{total: int, latest: string}}
	 */
	public function delete(EngagementTarget $target, Actor $actor, string $commentId): array
	{
		$existing = $this->own($target, $actor, $commentId);
		$this->ask('delete', $target, $actor, [], $existing);

		$this->actors->runAs(Actor::system(), fn (): bool => $this->remover->deleteObject($target->engagement, $commentId));

		return ['aggregate' => $this->aggregate($target)];
	}

	/**
	 * The object's aggregate as it is stored now.
	 *
	 * @return array{total: int, latest: string}
	 */
	public function aggregate(EngagementTarget $target): array
	{
		$stored = $this->stored($target->collection, $target->id)[$target->property] ?? [];

		return CommentAggregate::fromArray(is_array($stored) ? $stored : [])->toArray();
	}

	/**
	 * @param array<string,mixed> $comment the comment as stored
	 *
	 * @return array{comment: array<string,mixed>, aggregate: array{total: int, latest: string}, visible: bool}
	 */
	private function answer(EngagementTarget $target, Actor $actor, array $comment): array
	{
		return [
			'comment'   => $this->query->publicItem($target->engagement, $comment, $actor),
			'aggregate' => $this->aggregate($target),
			'visible'   => ($comment['status'] ?? '') === self::APPROVED,
		];
	}

	/**
	 * The comment $commentId of this target, written by $actor.
	 *
	 * @throws EngagementRefused
	 *
	 * @return array<string,mixed>
	 */
	private function own(EngagementTarget $target, Actor $actor, string $commentId): array
	{
		if ($actor->userId === '') {
			throw new EngagementRefused($this->translator->trans('comments.sign_in'), 401);
		}

		// An id is one name in the comments folder, never a path out of it.
		$stored = preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*\z/', $commentId) === 1 ? $this->stored($target->engagement, $commentId) : null;
		if ($stored === null || ($stored['targetCollection'] ?? '') !== $target->collection || ($stored['targetId'] ?? '') !== $target->id) {
			throw new EngagementRefused($this->translator->trans('comments.not_found'), 404);
		}
		if (($stored['userId'] ?? '') !== $actor->userId || ($stored['userCollection'] ?? '') !== $actor->authCollection) {
			throw new EngagementRefused($this->translator->trans('comments.not_yours'));
		}

		return $stored;
	}

	/** @return array<string,mixed>|null */
	private function stored(string $collection, string $id): ?array
	{
		return $this->objects->existsObject($collection, $id) ? $this->objects->fetchObject($collection, $id)->toArray() : null;
	}

	/**
	 * Everything a new comment is stored with. Only $data came from the caller.
	 *
	 * @param array{body: string, name: string, email: string, website: string} $data
	 *
	 * @return array<string,mixed>
	 */
	private function fields(EngagementTarget $target, Actor $actor, array $data): array
	{
		return [
			'id'               => self::newId(),
			'targetCollection' => $target->collection,
			'targetId'         => $target->id,
			'userCollection'   => $actor->userId === '' ? '' : $actor->authCollection,
			'userId'           => $actor->userId,
			'name'             => $data['name'],
			'email'            => $data['email'],
			'website'          => $data['website'],
			'body'             => $data['body'],
			'status'           => $target->flag('moderate', true) ? self::PENDING : self::APPROVED,
		];
	}

	private static function newId(): string
	{
		return 'c' . bin2hex(random_bytes(6));
	}

	/**
	 * The words, and who they are from. A member's name is the one on their
	 * record and their email is not kept here; a visitor gives both.
	 *
	 * @param array<mixed> $input
	 *
	 * @throws EngagementValidationException
	 *
	 * @return array{body: string, name: string, email: string, website: string}
	 */
	private function validated(Actor $actor, array $input): array
	{
		$body    = $this->body($input);
		$website = self::text($input, 'website');
		if ($website !== '' && !self::isWebAddress($website)) {
			throw new EngagementValidationException($this->translator->trans('comments.website_invalid'));
		}

		if ($actor->userId !== '') {
			return ['body' => $body, 'name' => mb_substr($this->names->of($actor), 0, self::NAME_MAX), 'email' => '', 'website' => $website];
		}

		$name = (string)preg_replace('/\s+/u', ' ', self::text($input, 'name'));
		if ($name === '') {
			throw new EngagementValidationException($this->translator->trans('comments.name_required'));
		}
		if (mb_strlen($name) > self::NAME_MAX) {
			throw new EngagementValidationException($this->translator->trans('comments.name_too_long'));
		}

		$email = self::text($input, 'email');
		if ($email !== '' && (strlen($email) > self::EMAIL_MAX || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
			throw new EngagementValidationException($this->translator->trans('comments.email_invalid'));
		}

		return ['body' => $body, 'name' => $name, 'email' => $email, 'website' => $website];
	}

	/**
	 * @param array<mixed> $input
	 *
	 * @throws EngagementValidationException
	 */
	private function body(array $input): string
	{
		$body = self::text($input, 'body');
		if ($body === '') {
			throw new EngagementValidationException($this->translator->trans('comments.body_required'));
		}
		if (mb_strlen($body) > self::BODY_MAX) {
			throw new EngagementValidationException($this->translator->trans('comments.body_too_long'));
		}

		return $body;
	}

	/** @param array<mixed> $input */
	private static function text(array $input, string $key): string
	{
		$value = $input[$key] ?? '';

		return is_string($value) || is_int($value) || is_float($value) ? trim((string)$value) : '';
	}

	private static function isWebAddress(string $url): bool
	{
		if (strlen($url) > self::WEBSITE_MAX || filter_var($url, FILTER_VALIDATE_URL) === false) {
			return false;
		}
		$parts = parse_url($url);

		return is_array($parts)
			&& in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
			&& ($parts['host'] ?? '') !== '';
	}

	/**
	 * Let the `comments.before_write` listeners refuse.
	 *
	 * @param array<string,mixed>      $data
	 * @param array<string,mixed>|null $existing
	 *
	 * @throws EngagementRefused
	 */
	private function ask(string $operation, EngagementTarget $target, Actor $actor, array $data, ?array $existing): void
	{
		$verdict = new EngagementVerdict($this->translator->trans('comments.not_accepted'));
		$this->events->dispatch(CoreEvent::COMMENTS_BEFORE_WRITE, new EngagementWritePayload(
			$operation,
			$target->engagement,
			$target->collection,
			$target->id,
			$actor->userId === '' ? '' : $actor->authCollection,
			$actor->userId,
			$data,
			$existing,
			$verdict,
		));

		if ($verdict->denied()) {
			throw new EngagementRefused($verdict->message());
		}
	}
}
