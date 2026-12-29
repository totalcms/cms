<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Account\Service;

use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Account\Exception\EmailChangeRefused;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectWriteGate;
use TotalCMS\Support\Config;
use TotalCMS\Support\SameOriginRedirect;

/**
 * Holds a member's change of their own email until the new address confirms
 * it, on a collection with Require Email Verification on. Without it the
 * collection would verify an address at registration and then let the member
 * swap it for any other, unproven, on their first profile save.
 *
 * Applied by {@see ObjectWriteGate} on every update, so no route is the way
 * round: a form save, a PATCH, a write to the `email` property and an MCP
 * edit all pass here. The write itself goes ahead with the stored address
 * put back; the new one is handed to {@see EmailChangeService::request()}.
 *
 * Held: a write by a signed-in user (a session, or a token acting for them)
 * to their own user record that changes `email`. Not held:
 *
 *   - trusted actors: an admin, an API key, the CLI and the site itself set
 *     an address directly, so support can still fix one;
 *   - a user who manages other users editing someone else's record;
 *   - a change of letter case only: the login lookup reads both spellings as
 *     the same address, so there is no new mailbox to prove;
 *   - every write while authentication is off, or on a collection that does
 *     not verify email.
 *
 * Not readonly: what was held, and the page it was asked from, are
 * per-request state on a container singleton ({@see forRequest()}).
 */
final class EmailChangeHold
{
	private const string PROPERTY = 'email';

	/** The new address held during this request; '' when none was. */
	private string $held = '';

	/** The page the request came from, same-origin; the confirm link returns there. */
	private string $returnTo = '';

	/**
	 * The container is here for one lookup, made only when a change is held:
	 * EmailChangeService sends mail and writes objects, and both of those
	 * need the object writer this class is part of.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly CollectionFetcher $collectionFetcher,
		private readonly ObjectFetcher $objectFetcher,
		private readonly Config $config,
	) {
	}

	/**
	 * Start a request: nothing held, and its Referer (this site's pages only)
	 * as the place a confirm link returns to.
	 */
	public function forRequest(ServerRequestInterface $request): void
	{
		$this->held     = '';
		$this->returnTo = SameOriginRedirect::resolve($request->getHeaderLine('Referer'), $request->getUri()->getHost(), '');
	}

	/**
	 * The update payload, with a held email put back to the stored one.
	 *
	 * @param array<string,mixed> $data the whole object as it is about to be stored
	 *
	 * @return array<string,mixed>
	 */
	public function apply(Actor $actor, string $collection, string $id, array $data): array
	{
		if (!array_key_exists(self::PROPERTY, $data) || !$this->ownRecord($actor, $collection, $id)) {
			return $data;
		}

		if (!$this->verifies($collection) || !$this->objectFetcher->existsObject($collection, $id)) {
			return $data;
		}

		$stored  = $this->objectFetcher->fetchObject($collection, $id)->toArray();
		$current = is_string($stored[self::PROPERTY] ?? null) ? $stored[self::PROPERTY] : '';
		$wanted  = $this->wanted($data);

		// No stored address means nothing to hold on to: the first one is set
		// directly, as it always was.
		if ($current === '' || EmailChangeService::same($current, $wanted)) {
			return $data;
		}

		$this->container->get(EmailChangeService::class)->request(
			$collection,
			$id,
			$current,
			$wanted,
			is_string($stored['name'] ?? null) ? $stored['name'] : '',
			$this->returnTo,
		);

		$this->held           = $wanted;
		$data[self::PROPERTY] = $current;

		return $data;
	}

	/**
	 * What to tell the client about this request's save: `emailChangePending`
	 * and the address that waits, or nothing when no change was held.
	 *
	 * @return array{emailChangePending?: true, pendingEmail?: string}
	 */
	public function meta(): array
	{
		return $this->held === '' ? [] : ['emailChangePending' => true, 'pendingEmail' => $this->held];
	}

	/**
	 * The address the write asks for. Anything but a string is refused here:
	 * it is no address, and comparing it with the stored one would read as
	 * "changed" or "unchanged" by accident.
	 *
	 * @param array<string,mixed> $data
	 */
	private function wanted(array $data): string
	{
		$value = $data[self::PROPERTY];
		if (!is_string($value)) {
			throw EmailChangeRefused::invalidAddress();
		}

		return trim($value);
	}

	/** A signed-in user (never a trusted actor) writing their own user record. */
	private function ownRecord(Actor $actor, string $collection, string $id): bool
	{
		return !$actor->isTrusted()
			&& $actor->userId !== ''
			&& $id === $actor->userId
			&& $collection === $actor->authCollection
			&& $this->config->authEnabled();
	}

	private function verifies(string $collection): bool
	{
		$settings = $this->collectionFetcher->fetchCollection($collection);

		return $settings instanceof CollectionData && $settings->requireEmailVerification;
	}
}
