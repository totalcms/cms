<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Plan\Data;

/**
 * What the person importing a JumpStart chose on its review step.
 *
 * With none of them, a file is held to the rules of a package: it only adds,
 * and it creates no users. Somebody importing their own export may want more,
 * and each thing more is a choice they make after seeing what it does:
 *
 *  - `replace`: schemas and templates the site already has are replaced by
 *    the file's, and a built-in collection takes the file's settings. Objects,
 *    custom collections and access groups that are already there are kept
 *    either way.
 *  - `users`: objects for a collection people sign in to are created. They
 *    are accounts, so they are listed with what needs trust.
 *  - `skip`: the rows of the preview that were unticked. Whatever needs a
 *    row that is left out (a collection its schema, objects their collection)
 *    is left out with it.
 */
final readonly class ImportChoices
{
	/** @param list<string> $skip keys of the preview rows to leave out */
	public function __construct(
		public bool $replace = false,
		public bool $users = false,
		public array $skip = [],
	) {
	}

	/**
	 * From the review form: `replace` and `users` are ticked boxes, `rows`
	 * names every row that had a tick box and `keep` the ones still ticked.
	 *
	 * @param array<mixed> $body
	 */
	public static function fromForm(array $body): self
	{
		$list = static fn (mixed $value): array => is_array($value) ? array_values(array_filter($value, is_string(...))) : [];

		return new self(
			($body['replace'] ?? '') === '1',
			($body['users'] ?? '') === '1',
			array_values(array_diff($list($body['rows'] ?? null), $list($body['keep'] ?? null))),
		);
	}

	/**
	 * The choices a file from this origin may have. One that was downloaded
	 * from an address is held to a package's rules whatever was chosen: it
	 * only adds and creates no users, and only its rows can be left out. A
	 * file the operator chose themselves ('' for no address) keeps them all.
	 */
	public function forOrigin(string $origin): self
	{
		return $origin === '' ? $this : new self(skip: $this->skip);
	}

	public function skips(string $key): bool
	{
		return in_array($key, $this->skip, true);
	}
}
