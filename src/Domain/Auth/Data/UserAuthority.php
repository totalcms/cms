<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Data;

use TotalCMS\Domain\AccessGroup\Data\AccessGroupData;

/**
 * Thin, memoizing wrapper around a resolved user's admin flag + access
 * groups. Every can*() check delegates to AccessGroupData — the single home
 * for per-group permission logic shared with AccessControlService — so
 * permission rules are never re-implemented here.
 *
 * Built via AccessControlService::authorityFor(), or UserAuthority::denied()
 * for a user that could not be resolved.
 */
final class UserAuthority
{
	/**
	 * Utils that need a super-admin identity; no access group can grant them.
	 */
	public const array SUPER_ADMIN_ONLY_UTILS = ['jumpstart', 'permission-matrix'];

	/** @var array<string,bool> */
	private array $memo = [];

	/**
	 * $inlineEditingEnabled is the `dashboard.inlineEditing` master switch,
	 * handed over at construction rather than read here: this object is a
	 * pure permission snapshot with no container, and threading Config in
	 * would give every can*() check a dependency only one of them needs.
	 * AccessControlService::authorityFor() — the only place that builds a
	 * real authority — supplies it; the default keeps hand-built authorities
	 * (tests, UserAuthority::denied()) behaving as before.
	 *
	 * @param list<AccessGroupData> $groups
	 */
	public function __construct(
		public readonly bool $isAdmin,
		private readonly array $groups,
		private readonly bool $inlineEditingEnabled = true,
	) {
	}

	/**
	 * Unknown/unresolvable user: denies everything.
	 */
	public static function denied(): self
	{
		return new self(isAdmin: false, groups: []);
	}

	public function canCollection(string $op, string $collection): bool
	{
		return $this->remember("collection:$op:$collection", function () use ($op, $collection): bool {
			if ($this->isAdmin) {
				return true;
			}
			return array_any($this->groups, fn (\TotalCMS\Domain\AccessGroup\Data\AccessGroupData $group): bool => $group->allowsCollection($op, $collection));
		});
	}

	public function canCollectionMeta(string $op, string $collection): bool
	{
		return $this->remember("collectionMeta:$op:$collection", function () use ($op, $collection): bool {
			if ($this->isAdmin) {
				return true;
			}
			return array_any($this->groups, fn (\TotalCMS\Domain\AccessGroup\Data\AccessGroupData $group): bool => $group->allowsCollectionMeta($op, $collection));
		});
	}

	public function canSchema(string $op, string $schema): bool
	{
		return $this->remember("schema:$op:$schema", function () use ($op, $schema): bool {
			if ($this->isAdmin) {
				return true;
			}
			return array_any($this->groups, fn (\TotalCMS\Domain\AccessGroup\Data\AccessGroupData $group): bool => $group->allowsSchema($op, $schema));
		});
	}

	public function canUtil(string $util): bool
	{
		return $this->remember("util:$util", function () use ($util): bool {
			if ($this->isAdmin) {
				return true;
			}

			if (in_array($util, self::SUPER_ADMIN_ONLY_UTILS, true)) {
				return false;
			}
			return array_any($this->groups, fn (\TotalCMS\Domain\AccessGroup\Data\AccessGroupData $group): bool => $group->allowsUtil($util));
		});
	}

	/**
	 * Boolean "has ANY utils access at all" (no specific util), for routes
	 * without a page argument (e.g. `GET /admin/utils`). Mirrors
	 * AccessControlService::canAccessAnyUtils() / groupCanAccessAnyUtils().
	 */
	public function canAnyUtil(): bool
	{
		return $this->remember('anyUtil', function (): bool {
			if ($this->isAdmin) {
				return true;
			}

			foreach ($this->groups as $group) {
				$permissions = $group->permissions['utils'] ?? [];
				$all         = $permissions['all'] ?? false;
				$allowed     = $permissions['allowed'] ?? [];

				if ($all || $allowed !== []) {
					return true;
				}
			}

			return false;
		});
	}

	/**
	 * Bulk variant of canCollection() for routes without a specific
	 * collection target (e.g. `GET /collections`, `POST /collections`).
	 * Mirrors AccessControlService::canAccessCollectionsOperation().
	 */
	public function canUtilsOperation(string $op): bool
	{
		return $this->remember("utilsOperation:$op", fn (): bool => $this->groupGrantsBulkOperation('utils', $op));
	}

	public function canCollectionsOperation(string $op): bool
	{
		return $this->remember("collectionsOperation:$op", fn (): bool => $this->groupGrantsBulkOperation('collections', $op));
	}

	/**
	 * Bulk variant of canCollectionMeta() for routes without a specific
	 * collection target. Mirrors AccessControlService::canAccessCollectionsMetaOperation().
	 */
	public function canCollectionsMetaOperation(string $op): bool
	{
		return $this->remember("collectionsMetaOperation:$op", fn (): bool => $this->groupGrantsBulkOperation('collectionsMeta', $op));
	}

	/**
	 * Bulk variant of canSchema() for routes without a specific schema
	 * target. Mirrors AccessControlService::canAccessSchemasOperation().
	 */
	public function canSchemasOperation(string $op): bool
	{
		return $this->remember("schemasOperation:$op", fn (): bool => $this->groupGrantsBulkOperation('schemas', $op));
	}

	/**
	 * Boolean access to the Site Builder. Mirrors
	 * AccessControlService::canAccessBuilder() (including the `templates`
	 * fallback for groups saved before the dedicated `builder` permission
	 * existed).
	 */
	public function canBuilder(): bool
	{
		return $this->remember('builder', function (): bool {
			if ($this->isAdmin) {
				return true;
			}
			return array_any($this->groups, fn (\TotalCMS\Domain\AccessGroup\Data\AccessGroupData $group): bool => ($group->permissions['builder'] ?? ($group->permissions['templates'] ?? false)) === true);
		});
	}

	/**
	 * Boolean access to data views. Mirrors AccessControlService::canAccessDataViews().
	 */
	public function canDataViews(): bool
	{
		return $this->remember('dataviews', fn (): bool => $this->groupGrantsBooleanPermission('dataviews'));
	}

	/**
	 * Boolean access to the store's admin pages: orders, and with them the
	 * buyers' names, addresses and payments. A group saved before the grant
	 * existed has no key, and does not have it.
	 */
	public function canCommerce(): bool
	{
		return $this->remember('commerce', fn (): bool => $this->groupGrantsBooleanPermission('commerce'));
	}

	/**
	 * Boolean access to the Twig playground. Mirrors AccessControlService::canAccessPlayground().
	 */
	public function canPlayground(): bool
	{
		return $this->remember('playground', fn (): bool => $this->groupGrantsBooleanPermission('playground'));
	}

	public function canMailer(): bool
	{
		return $this->remember('mailer', fn (): bool => $this->groupGrantsBooleanPermission('mailer'));
	}

	public function canDocs(): bool
	{
		return $this->remember('docs', fn (): bool => $this->groupGrantsBooleanPermission('docs'));
	}

	/**
	 * Groups saved before the `extensions` permission existed have no key and
	 * keep the access they always had: every extension.
	 */
	public function canExtension(string $extensionId): bool
	{
		return $this->remember("extension:$extensionId", function () use ($extensionId): bool {
			if ($this->isAdmin) {
				return true;
			}

			foreach ($this->groups as $group) {
				$permissions = $group->permissions['extensions'] ?? ['all' => true, 'allowed' => []];

				if (($permissions['all'] ?? false) === true || in_array($extensionId, (array)($permissions['allowed'] ?? []), true)) {
					return true;
				}
			}

			return false;
		});
	}

	/**
	 * May this authority edit records of $collection in place? Mirrors
	 * AccessControlService::canInlineEdit(): the master switch, then the
	 * `inlineEdit` group permission (super admins short-circuit that one
	 * only), then the ordinary collection `update` check.
	 */
	public function canInlineEdit(string $collection): bool
	{
		return $this->remember("inlineEdit:$collection", function () use ($collection): bool {
			if (!$this->inlineEditingEnabled) {
				return false;
			}

			if (!$this->isAdmin) {
				$granted = array_any($this->groups, fn (\TotalCMS\Domain\AccessGroup\Data\AccessGroupData $group): bool => $group->allowsInlineEdit());
				if (!$granted) {
					return false;
				}
			}

			return $this->canCollection('update', $collection);
		});
	}

	/**
	 * Shared logic for the "no specific target" bulk permission blocks
	 * (collections / collectionsMeta / schemas), each shaped as
	 * {all, allowed, operations}. Grants when any group has SOME access
	 * (all=true or a non-empty allowed list) AND lists $op in operations.
	 */
	private function groupGrantsBulkOperation(string $permissionKey, string $op): bool
	{
		if ($this->isAdmin) {
			return true;
		}

		foreach ($this->groups as $group) {
			$permissions = $group->permissions[$permissionKey] ?? [];
			$all         = $permissions['all'] ?? false;
			$allowed     = $permissions['allowed'] ?? [];

			if (!$all && $allowed === []) {
				continue;
			}

			$operations = $permissions['operations'] ?? [];
			if (in_array($op, $operations, true)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Shared logic for simple boolean feature-toggle permissions
	 * (dataviews, playground, mailer, docs, ...).
	 */
	private function groupGrantsBooleanPermission(string $permissionKey): bool
	{
		if ($this->isAdmin) {
			return true;
		}
		return array_any($this->groups, fn (\TotalCMS\Domain\AccessGroup\Data\AccessGroupData $group): bool => ($group->permissions[$permissionKey] ?? false) === true);
	}

	/**
	 * True when this authority has any grant at all under the "admin
	 * domain" — schemas, collectionsMeta, or a non-empty utils allow.
	 * Used to gate surfaces (e.g. MCP admin tools) that expose structural
	 * metadata rather than plain collection content.
	 */
	public function hasAdminDomainGrants(): bool
	{
		return $this->remember('hasAdminDomainGrants', function (): bool {
			if ($this->isAdmin) {
				return true;
			}

			foreach ($this->groups as $group) {
				if ($this->grantsAnyOperation($group->permissions['schemas'] ?? [])) {
					return true;
				}

				if ($this->grantsAnyOperation($group->permissions['collectionsMeta'] ?? [])) {
					return true;
				}

				$utils = $group->permissions['utils'] ?? [];
				if (($utils['all'] ?? false) === true || (($utils['allowed'] ?? []) !== [])) {
					return true;
				}
			}

			return false;
		});
	}

	/**
	 * A permissions block ('schemas' / 'collectionsMeta' shaped: all, allowed,
	 * operations) grants something only when it has at least one operation
	 * AND a target to apply it to (all=true or a non-empty allowed list).
	 *
	 * @param array<string,mixed> $permissions
	 */
	private function grantsAnyOperation(array $permissions): bool
	{
		$operations = $permissions['operations'] ?? [];
		if ($operations === []) {
			return false;
		}

		return ($permissions['all'] ?? false) === true || (($permissions['allowed'] ?? []) !== []);
	}

	private function remember(string $key, \Closure $resolve): bool
	{
		return $this->memo[$key] ??= $resolve();
	}
}
