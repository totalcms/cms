<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Session\Contract;

use TotalCMS\Domain\Session\Exception\SessionException;

/**
 * The life of the session itself: starting it, changing its id, ending it.
 */
interface SessionManagerInterface
{
	/**
	 * @throws SessionException when the session is already started or cannot start
	 */
	public function start(): void;

	public function isStarted(): bool;

	/**
	 * Gives the session a new id and removes the old one. Called wherever the
	 * visitor's rights change (a login, the end of an impersonation), so an id
	 * someone learned before that moment is worth nothing after it.
	 *
	 * @throws SessionException when the session is not started or headers are sent
	 */
	public function regenerateId(): void;

	/**
	 * Ends the session: its values, its cookie and its stored data.
	 */
	public function destroy(): void;

	public function getId(): string;

	public function getName(): string;

	/**
	 * Writes the session and closes it, which frees it for the visitor's next
	 * request.
	 */
	public function save(): void;
}
