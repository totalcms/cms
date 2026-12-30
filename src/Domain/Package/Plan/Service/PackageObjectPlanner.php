<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Plan\Service;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Install\Data\PackagePreview;
use TotalCMS\Domain\Package\Plan\Data\PlanDraft;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * The objects and the generated sample data a JumpStart brings, a
 * collection at a time.
 *
 * Objects for a collection people sign in to are accounts. They are left
 * out unless the operator asked for the users in the file, and then the
 * preview says how many there are, how many are administrators, and who can
 * sign in to them.
 */
readonly class PackageObjectPlanner
{
	private const string AUTH_SCHEMA = 'auth';

	public function __construct(
		private CollectionFetcher $collections,
		private ObjectFetcher $objects,
		private SchemaFetcher $schemas,
	) {
	}

	/**
	 * Objects are offered a collection at a time: one row for the new ones
	 * of each collection, which the operator can leave out.
	 *
	 * @param array<string,mixed> $definition
	 *
	 * @return array<string,mixed>
	 */
	public function objects(array $definition, PlanDraft $draft): array
	{
		$objects = PlanDraft::entries($definition['objects'] ?? null);
		$counts  = [];
		foreach ($objects as $object) {
			$collection = (string)($object['collection'] ?? '');
			if ($collection === '') {
				continue;
			}

			$counts[$collection] ??= ['new' => 0, 'exists' => 0, 'accounts' => 0, 'admins' => 0, 'unset' => 0, 'users' => $this->signsPeopleIn($collection, $draft->authIds)];
			$id     = (string)($object['id'] ?? '');
			$exists = $id !== '' && $this->collections->collectionExists($collection) && $this->objects->existsObject($collection, $id);
			$counts[$collection][$exists ? 'exists' : 'new']++;
			if ($counts[$collection]['users'] && !$exists) {
				$counts[$collection]['accounts']++;
				$counts[$collection]['admins'] += $this->isAdmin($object) ? 1 : 0;
				$counts[$collection]['unset']  += $this->hasPassword($object) ? 0 : 1;
			}
		}

		// One row a collection, offered when its first object comes up, so
		// the rows and the objects both keep the file's order.
		$kept    = [];
		$decided = [];
		foreach ($objects as $object) {
			$collection = (string)($object['collection'] ?? '');
			if ($collection === '') {
				continue;
			}

			$decided[$collection] ??= $this->offerObjects($collection, $counts[$collection], $draft);
			if ($decided[$collection]) {
				$kept[] = $counts[$collection]['users'] ? $this->withPassword($object) : $object;
			}
		}

		if (array_key_exists('objects', $definition)) {
			$definition['objects'] = $kept;
		}

		return $definition;
	}

	/**
	 * @param array{new: int, exists: int, accounts: int, admins: int, unset: int, users: bool} $count
	 *
	 * @return bool whether the collection's objects stay in the definition
	 */
	private function offerObjects(string $collection, array $count, PlanDraft $draft): bool
	{
		if ($count['users'] && !$draft->choices->users) {
			$total = $count['new'] + $count['exists'];
			$draft->note('objects', $collection, PackagePreview::STATE_REFUSED, sprintf(
				'%s left out: %s',
				$total === 1 ? '1 user account' : "{$total} user accounts",
				$draft->own ? 'users are created only when you choose to.' : 'a package cannot create users.',
			));

			return false;
		}

		if ($count['exists'] > 0) {
			$draft->note('objects', $collection, PackagePreview::STATE_EXISTS, sprintf('%d already there, kept as they are', $count['exists']));
		}
		if ($count['new'] === 0) {
			return true;
		}

		$note  = $count['users'] ? sprintf('%d new user %s', $count['new'], $count['new'] === 1 ? 'account' : 'accounts') : sprintf('%d new', $count['new']);
		$needs = isset($draft->newCollections[$collection]) ? ["collection:{$collection}"] : [];
		if (!$draft->offer('objects', $collection, PackagePreview::STATE_NEW, $note, "objects:{$collection}", $needs)) {
			return false;
		}

		if (SchemaData::isSystemCollection($collection)) {
			$draft->trust(sprintf('%d new in "%s", a collection that runs what it holds as code on this server.', $count['new'], $collection));
		}
		if ($count['accounts'] > 0) {
			$this->trustAccounts($collection, $count['accounts'], $count['admins'], $count['unset'], $draft);
		}

		return true;
	}

	/**
	 * Accounts are what a stranger's file must never bring, so when the
	 * operator asks for them the preview says how many, how many are
	 * administrators, and who can sign in to them.
	 */
	private function trustAccounts(string $collection, int $accounts, int $admins, int $unset, PlanDraft $draft): void
	{
		$line = sprintf(
			'%s in "%s"%s.',
			$accounts === 1 ? '1 user account is created' : "{$accounts} user accounts are created",
			$collection,
			$admins > 0 ? sprintf(', %d of them in the admin group', $admins) : '',
		);
		if ($accounts > $unset) {
			$line .= ' Anyone who knows a password in this file can sign in with it.';
		}
		if ($unset > 0) {
			$line .= sprintf(
				' %s no password in the file: %s a random one, and the user sets their own with Forgot Password.',
				$unset === 1 ? ($accounts === 1 ? 'It has' : '1 has') : ($unset === $accounts ? 'They have' : "{$unset} have"),
				$unset === 1 ? 'it gets' : 'each gets',
			);
		}

		$draft->trust($line);
	}

	/** @param array<string,mixed> $object */
	private function hasPassword(array $object): bool
	{
		$password = is_array($object['data'] ?? null) ? ($object['data']['password'] ?? '') : '';

		return is_string($password) && $password !== '';
	}

	/**
	 * An account must have a password to be saved, and an export never
	 * carries one. One that arrives without gets a random password nobody
	 * knows: the account exists, and its owner asks for a new password.
	 *
	 * @param array<string,mixed> $object
	 *
	 * @return array<string,mixed>
	 */
	private function withPassword(array $object): array
	{
		if (!$this->hasPassword($object)) {
			$data             = is_array($object['data'] ?? null) ? $object['data'] : [];
			$data['password'] = bin2hex(random_bytes(24));
			$object['data']   = $data;
		}

		return $object;
	}

	/** @param array<string,mixed> $object */
	private function isAdmin(array $object): bool
	{
		$groups = is_array($object['data'] ?? null) ? ($object['data']['groups'] ?? null) : null;

		return is_array($groups) && in_array('admin', $groups, true);
	}

	/**
	 * @param array<string,mixed> $definition
	 *
	 * @return array<string,mixed>
	 */
	public function samples(array $definition, PlanDraft $draft): array
	{
		$entries = PlanDraft::entries($definition['factory'] ?? null);
		$counts  = [];
		foreach ($entries as $entry) {
			$collection = (string)($entry['collection'] ?? '');
			if ($collection !== '') {
				$counts[$collection] = ($counts[$collection] ?? 0) + (isset($entry['id']) && $entry['id'] !== '' ? 1 : max(1, (int)($entry['count'] ?? 1)));
			}
		}

		$left = [];
		foreach ($counts as $collection => $count) {
			$collection = (string)$collection;
			if ($this->signsPeopleIn($collection, $draft->authIds) && !$draft->choices->users) {
				$draft->note('sample data', $collection, PackagePreview::STATE_REFUSED, $draft->own ? 'Left out: users are created only when you choose to.' : 'Left out: a package cannot create users.');
				$left[$collection] = true;

				continue;
			}

			$needs = isset($draft->newCollections[$collection]) ? ["collection:{$collection}"] : [];
			if (!$draft->offer('sample data', $collection, PackagePreview::STATE_NEW, sprintf('%d generated', $count), "sample:{$collection}", $needs)) {
				$left[$collection] = true;

				continue;
			}

			// Generated accounts are accounts all the same, and nobody can
			// read their groups ahead of time: the yes is asked as it is for
			// the accounts a file spells out.
			if ($this->signsPeopleIn($collection, $draft->authIds)) {
				$draft->trust(sprintf(
					'%s generated in "%s". Their groups and passwords come from rules in the file and in the collection.',
					$count === 1 ? '1 user account is' : "{$count} user accounts are",
					$collection,
				));
			}
		}

		if (array_key_exists('factory', $definition)) {
			$definition['factory'] = array_values(array_filter($entries, static fn (array $entry): bool => ($entry['collection'] ?? '') !== '' && !isset($left[(string)$entry['collection']])));
		}

		return $definition;
	}

	/**
	 * Whether objects for this collection are user accounts: it is one the
	 * package itself adds as a sign-in collection, or one on the site whose
	 * schema is, or inherits from, `auth`.
	 *
	 * @param list<string> $authIds
	 */
	private function signsPeopleIn(string $collection, array $authIds): bool
	{
		if (in_array($collection, $authIds, true)) {
			return true;
		}

		$existing = $this->collections->fetchCollection($collection);

		return $existing instanceof CollectionData && ($existing->schema === self::AUTH_SCHEMA || $this->schemas->isOrInherits($existing->schema, self::AUTH_SCHEMA));
	}
}
