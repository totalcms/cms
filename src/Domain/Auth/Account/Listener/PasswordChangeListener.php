<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Account\Listener;

use TotalCMS\Domain\Auth\Account\Service\AuthMailer;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Support\Config;

/**
 * Tells an account's owner by email that its password was changed.
 *
 * Whoever takes over a session or a mailbox changes the password first, and
 * until this mail the owner learned of it at their next failed sign-in. It
 * is sent for every way a password changes, since each one ends in the same
 * `object.updated`: the reset link, the member's own profile form, an admin's
 * edit, the API, the CLI.
 *
 * Not sent:
 *
 *   - for the first password of an account stored with none: nothing was
 *     changed. An account Commerce makes for a guest buyer is not one of
 *     these: it starts with a random password, so the buyer who sets their
 *     own is told, like anyone else;
 *   - for an import, which fires `import.updated` and not this event;
 *   - when `auth.passwordChangeNotice` is false.
 *
 * It goes to the address the account had BEFORE the save: a save that
 * changes both the password and the email must not send the notice to the
 * address its author just typed.
 */
final readonly class PasswordChangeListener
{
	private const string AUTH_SCHEMA = 'auth';

	public function __construct(
		private AuthMailer $mailer,
		private CollectionFetcher $collections,
		private SchemaFetcher $schemas,
		private Config $config,
	) {
	}

	/** @param array<string,mixed> $payload */
	public function onObjectUpdated(array $payload): void
	{
		$object   = $payload['object'] ?? null;
		$previous = $payload['previous'] ?? null;
		if (!$object instanceof ObjectData || !$previous instanceof ObjectData || ($this->config->auth['passwordChangeNotice'] ?? true) === false) {
			return;
		}

		$before = $previous->toArray();
		$after  = $object->toArray();
		$old    = self::text($before, 'password');
		$new    = self::text($after, 'password');

		// The comparison comes first: every save of every object passes
		// here, and only this one is free.
		if ($old === '' || $new === '' || hash_equals($old, $new)) {
			return;
		}

		$collection = is_string($payload['collection'] ?? null) ? $payload['collection'] : '';
		$email      = self::text($before, 'email') ?: self::text($after, 'email');
		if ($email === '' || !$this->holdsAccounts($collection)) {
			return;
		}

		$this->mailer->sendPasswordChanged($email, $collection, self::text($after, 'name'));
	}

	/** A collection on the `auth` schema or one that inherits from it: `password` is a password there. */
	private function holdsAccounts(string $collection): bool
	{
		$settings = $this->collections->fetchCollection($collection);

		return $settings instanceof CollectionData && $this->schemas->isOrInherits($settings->schema, self::AUTH_SCHEMA);
	}

	/** @param array<string,mixed> $data */
	private static function text(array $data, string $property): string
	{
		return is_string($data[$property] ?? null) ? $data[$property] : '';
	}
}
