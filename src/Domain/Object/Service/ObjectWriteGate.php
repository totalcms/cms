<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Object\Service;

use TotalCMS\Domain\Auth\Access\Data\Decision;
use TotalCMS\Domain\Auth\Access\Data\Operation;
use TotalCMS\Domain\Auth\Access\Exception\AccessDeniedException;
use TotalCMS\Domain\Auth\Access\Service\AccessDenials;
use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Account\Service\EmailChangeHold;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Service\EngagementCollections;
use TotalCMS\Domain\Event\Service\EventDispatcher;

/**
 * The access rules at the point of storage. ObjectSaver, ObjectUpdater and
 * ObjectRemover call it on every write with the current actor from
 * {@see ActorContext}, so an entry point that forgets its own check (a new
 * route, an MCP tool, an extension) still cannot claim another member's
 * object, set a protected field, or let an API key limited to some
 * collections write to another. Nor can anyone but the site itself write a
 * record of the store's, or anyone but a trusted actor make a review or a
 * comment outside the routes that decide who wrote it.
 *
 * Entry points still check first: they answer with a proper refusal, while
 * a refusal here is an {@see AccessDeniedException} (403) that means the
 * entry point let through something it should not have. Each refusal is
 * recorded first ({@see AccessDenials}), so it reaches the access log and
 * any `access.denied` listener.
 */
final readonly class ObjectWriteGate
{
	public function __construct(
		private ActorContext $actors,
		private EventDispatcher $events,
		private AccessGuard $guard,
		private AccessDenials $denials,
		private EmailChangeHold $emailChanges,
		private EngagementCollections $engagement,
	) {
	}

	/**
	 * The payload of a new object, with the owner stamped and protected and
	 * forced fields applied for the current actor.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	public function beforeCreate(string $collection, array $data): array
	{
		$this->requireWritable($collection, (string)($data['id'] ?? ''), Operation::Create);
		$this->requireReach($collection, (string)($data['id'] ?? ''), Operation::Create);

		return $this->guard->applyWrite($this->fieldActor($collection), $collection, (string)($data['id'] ?? ''), $data);
	}

	/**
	 * The payload of an update, after checking the current actor owns the
	 * object, with protected fields reverted and forced fields applied. A
	 * member's change of their own email, on a collection that verifies
	 * email, is held back for confirmation ({@see EmailChangeHold}).
	 *
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	public function beforeUpdate(string $collection, string $id, array $data): array
	{
		$this->requireWritable($collection, $id, Operation::Update);
		$this->requireReach($collection, $id, Operation::Update);
		$this->requireOwner($collection, $id, Operation::Update);

		$data = $this->guard->applyWrite($this->fieldActor($collection), $collection, $id, $data);

		return $this->emailChanges->apply($this->actors->current(), $collection, $id, $data);
	}

	/**
	 * Refuse a delete of an object the current actor does not own.
	 */
	public function beforeDelete(string $collection, string $id): void
	{
		$this->requireWritable($collection, $id, Operation::Delete);
		$this->requireReach($collection, $id, Operation::Delete);
		$this->requireOwner($collection, $id, Operation::Delete);
	}

	/**
	 * Refuse a write to a collection only the site itself writes (an order,
	 * a cart), for every actor but the system, and a write to a user of the
	 * default auth collection by anyone but a trusted actor or that user
	 * ({@see AccessGuard::adminOnlyWrite()}), and a new review or comment
	 * from anyone but a trusted actor. The three methods above call
	 * it; a writer that stores objects without ObjectSaver (the cloner, the
	 * factory) calls it itself, so it cannot be the way round.
	 */
	public function requireWritable(string $collection, string $id, Operation $operation): void
	{
		$actor = $this->actors->current();
		if (!$this->guard->writableBy($actor, $collection)) {
			$this->denials->write($actor, $collection, $id, $operation, Decision::DenySystemOnly);

			throw new AccessDeniedException(sprintf('Objects in "%s" are written by the site itself and cannot be changed here.', $collection));
		}

		if ($this->guard->adminOnlyWrite($actor, $collection, $operation->groupOperation(), $id)) {
			$this->denials->write($actor, $collection, $id, $operation, Decision::DenyAdminOnly);

			throw new AccessDeniedException(sprintf('Only an admin may %s users in "%s".', $operation->value, $collection));
		}

		$this->requireEngagementRoute($actor, $collection, $id, $operation);
	}

	/**
	 * Refuse a new review or comment from anyone but a trusted actor. The
	 * rating and comment routes make them, as the system, after working out
	 * who the author is; a create (or clone, or generated import) through
	 * any generic path would let a member with a `create` grant write one in
	 * another member's name, or take the id that member's review will get.
	 * Updates and deletes keep the ordinary rules: a group with `update` on
	 * the collection moderates it, and the identity fields are server-only.
	 */
	private function requireEngagementRoute(Actor $actor, string $collection, string $id, Operation $operation): void
	{
		if ($actor->isTrusted() || !in_array($operation, [Operation::Create, Operation::Clone, Operation::Import], true)) {
			return;
		}

		if (!$this->engagement->kindOf($collection) instanceof EngagementKind) {
			return;
		}

		$this->denials->write($actor, $collection, $id, $operation, Decision::DenyProtected);

		throw new AccessDeniedException('Reviews and comments are created through the rating and comment routes.');
	}

	/**
	 * The actor whose field rules apply to this write. While a trusted actor
	 * (an admin, an API key) imports the collection — JumpStart, sync push, a
	 * CSV or JSON import, each of which marks it with
	 * {@see EventDispatcher::suspendForImport()} — the fields are written as
	 * the system, so server-only values travel with the data instead of being
	 * dropped. Trusted actors already pass every other field rule, so this
	 * grants nothing else; reach and ownership are still checked as the real
	 * actor.
	 */
	private function fieldActor(string $collection): Actor
	{
		$actor = $this->actors->current();

		return $actor->isTrusted() && $this->events->isImportSuspended($collection)
			? Actor::system()->startedBy($actor)
			: $actor;
	}

	/**
	 * Refuse a write by an API key whose paths do not cover the collection
	 * ({@see Actor::reaches()}). Every other
	 * actor reaches every collection here; its groups are the entry point's
	 * check.
	 */
	private function requireReach(string $collection, string $id, Operation $operation): void
	{
		$actor = $this->actors->current();
		if ($actor->reaches($collection, $operation->groupOperation())) {
			return;
		}

		$this->denials->write($actor, $collection, $id, $operation, Decision::DenyGroup);

		throw new AccessDeniedException(sprintf('This API key may not %s objects in "%s".', $operation->value, $collection));
	}

	private function requireOwner(string $collection, string $id, Operation $operation): void
	{
		$actor    = $this->actors->current();
		$decision = $this->guard->ownerDecision($actor, $collection, $operation, $id);
		if ($decision !== Decision::Allow) {
			$this->denials->write($actor, $collection, $id, $operation, $decision);

			throw new AccessDeniedException(sprintf('You may not %s object "%s" in "%s".', $operation->value, $id, $collection));
		}
	}
}
