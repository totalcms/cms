<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Service;

use TotalCMS\Domain\AccessGroup\Service\AccessGroupLister;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Data\PackageManifest;
use TotalCMS\Domain\Package\Data\PackagePreview;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Template\Service\TemplateFetcher;

/**
 * Compare a JumpStart package with this site: what it would add, what the
 * site already has, and what a package may not bring at all.
 *
 * A package is somebody else's work, so it is held to more than a JumpStart
 * the operator exported:
 *
 *  - It never overwrites. A schema or a template the site already has is
 *    kept as it is (a plain JumpStart import replaces both).
 *  - It never creates users. Objects for a collection people sign in to are
 *    left out, so a package cannot arrive with an account its author knows
 *    the password of.
 *  - Whatever runs as code or decides who gets in (automations, templates,
 *    access groups, collections people sign in to) is named in the preview,
 *    and is installed only after a separate yes.
 *
 * {@see plan()} returns the preview and the definition that will really be
 * imported, with the refused and already-present parts taken out, so what the
 * operator is shown and what happens cannot differ.
 */
readonly class JumpStartPackagePlanner
{
	private const string AUTH_SCHEMA = 'auth';

	public function __construct(
		private SchemaFetcher $schemas,
		private CollectionFetcher $collections,
		private ObjectFetcher $objects,
		private AccessGroupLister $accessGroups,
		private TemplateFetcher $templates,
	) {
	}

	/**
	 * @param array<string,mixed> $definition
	 *
	 * @return array{preview: PackagePreview, definition: array<string,mixed>}
	 */
	public function plan(PackageManifest $manifest, array $definition): array
	{
		$items    = [];
		$trust    = [];
		$warnings = [];

		$packageSchemas = $this->indexById($definition['schemas'] ?? null);
		$definition     = $this->planSchemas($definition, $items, $trust);
		$authIds        = $this->planCollections($definition, $packageSchemas, $items, $trust);
		$definition     = $this->planObjects($definition, $authIds, $items, $trust);
		$definition     = $this->planFactory($definition, $authIds, $items);
		$definition     = $this->planAccessGroups($definition, $items, $trust);
		$definition     = $this->planTemplates($definition, $items, $trust);

		foreach ($manifest->unknownRequirements() as $requirement) {
			$warnings[] = sprintf('This package needs "%s", which this version of Total CMS does not know.', $requirement);
		}

		return [
			'preview'    => new PackagePreview($manifest, $items, array_values(array_unique($trust)), $warnings),
			'definition' => $definition,
		];
	}

	/**
	 * @param array<string,mixed>                                                $definition
	 * @param list<array{type: string, id: string, state: string, note: string}> $items
	 * @param list<string>                                                       $trust
	 *
	 * @return array<string,mixed>
	 */
	private function planSchemas(array $definition, array &$items, array &$trust): array
	{
		$kept = [];
		foreach ($this->listOf($definition['schemas'] ?? null) as $schema) {
			$id = (string)($schema['id'] ?? '');
			if ($id === '') {
				continue;
			}

			if (in_array($id, SchemaData::RESERVED_SCHEMAS, true)) {
				$items[] = $this->item('schema', $id, PackagePreview::STATE_REFUSED, 'A built-in schema cannot be replaced.');

				continue;
			}
			if ($this->schemas->schemaExists($id)) {
				$items[] = $this->item('schema', $id, PackagePreview::STATE_EXISTS, 'Your schema is kept as it is.');

				continue;
			}
			if (SchemaData::isSystemCollection($id)) {
				$trust[] = sprintf('The schema "%s" belongs to a collection that runs code.', $id);
			}

			$items[] = $this->item('schema', $id, PackagePreview::STATE_NEW);
			$kept[]  = $schema;
		}

		if (array_key_exists('schemas', $definition)) {
			$definition['schemas'] = $kept;
		}

		return $definition;
	}

	/**
	 * @param array<string,mixed>                                                $definition
	 * @param array<string,array<string,mixed>>                                  $packageSchemas
	 * @param list<array{type: string, id: string, state: string, note: string}> $items
	 * @param list<string>                                                       $trust
	 *
	 * @return list<string> the collections people sign in to, in the package or on the site
	 */
	private function planCollections(array $definition, array $packageSchemas, array &$items, array &$trust): array
	{
		$authIds     = [];
		$collections = is_array($definition['collections'] ?? null) ? $definition['collections'] : [];

		foreach ($this->listOf($collections['custom'] ?? null) as $collection) {
			$id = (string)($collection['id'] ?? '');
			if ($id === '') {
				continue;
			}

			$isAuth = $this->isAuthSchema((string)($collection['schema'] ?? ''), $packageSchemas);
			$this->noteCollection($id, $isAuth, $items, $trust, $authIds);
		}

		foreach ((array)($collections['reserved'] ?? []) as $entry) {
			$id = is_string($entry) ? $entry : (is_array($entry) ? (string)($entry['id'] ?? '') : '');
			if ($id === '') {
				continue;
			}

			$this->noteCollection($id, $id === self::AUTH_SCHEMA, $items, $trust, $authIds);
		}

		return $authIds;
	}

	/**
	 * @param list<array{type: string, id: string, state: string, note: string}> $items
	 * @param list<string>                                                       $trust
	 * @param list<string>                                                       $authIds
	 */
	private function noteCollection(string $id, bool $isAuth, array &$items, array &$trust, array &$authIds): void
	{
		if ($this->collections->collectionExists($id)) {
			$items[] = $this->item('collection', $id, PackagePreview::STATE_EXISTS, 'Your collection is kept as it is.');

			return;
		}

		if ($isAuth) {
			$authIds[] = $id;
			$trust[]   = sprintf('The collection "%s" is one people sign in to.', $id);
		}
		if (SchemaData::isSystemCollection($id)) {
			$trust[] = sprintf('The collection "%s" runs code.', $id);
		}

		$items[] = $this->item('collection', $id, PackagePreview::STATE_NEW, $isAuth ? 'People sign in to this collection.' : '');
	}

	/**
	 * @param array<string,mixed>                                                $definition
	 * @param list<string>                                                       $authIds
	 * @param list<array{type: string, id: string, state: string, note: string}> $items
	 * @param list<string>                                                       $trust
	 *
	 * @return array<string,mixed>
	 */
	private function planObjects(array $definition, array $authIds, array &$items, array &$trust): array
	{
		$kept   = [];
		$counts = [];
		foreach ($this->listOf($definition['objects'] ?? null) as $object) {
			$collection = (string)($object['collection'] ?? '');
			$id         = (string)($object['id'] ?? '');
			if ($collection === '') {
				continue;
			}

			$counts[$collection] ??= ['new' => 0, 'exists' => 0, 'refused' => 0];
			if ($this->signsPeopleIn($collection, $authIds)) {
				$counts[$collection]['refused']++;

				continue;
			}

			$exists = $id !== '' && $this->collections->collectionExists($collection) && $this->objects->existsObject($collection, $id);
			$counts[$collection][$exists ? 'exists' : 'new']++;
			$kept[] = $object;
		}

		foreach ($counts as $collection => $count) {
			if ($count['refused'] > 0) {
				$items[] = $this->item('objects', $collection, PackagePreview::STATE_REFUSED, $count['refused'] === 1 ? '1 user account left out: a package cannot create users.' : sprintf('%d user accounts left out: a package cannot create users.', $count['refused']));
			}
			if ($count['new'] > 0) {
				$items[] = $this->item('objects', $collection, PackagePreview::STATE_NEW, sprintf('%d new', $count['new']));
			}
			if ($count['exists'] > 0) {
				$items[] = $this->item('objects', $collection, PackagePreview::STATE_EXISTS, sprintf('%d already there, kept as they are', $count['exists']));
			}
			if ($count['new'] > 0 && SchemaData::isSystemCollection($collection)) {
				$trust[] = sprintf('%d new in "%s", a collection that runs what it holds as code on this server.', $count['new'], $collection);
			}
		}

		if (array_key_exists('objects', $definition)) {
			$definition['objects'] = $kept;
		}

		return $definition;
	}

	/**
	 * @param array<string,mixed>                                                $definition
	 * @param list<string>                                                       $authIds
	 * @param list<array{type: string, id: string, state: string, note: string}> $items
	 *
	 * @return array<string,mixed>
	 */
	private function planFactory(array $definition, array $authIds, array &$items): array
	{
		$kept = [];
		foreach ($this->listOf($definition['factory'] ?? null) as $entry) {
			$collection = (string)($entry['collection'] ?? '');
			if ($collection === '') {
				continue;
			}

			if ($this->signsPeopleIn($collection, $authIds)) {
				$items[] = $this->item('sample data', $collection, PackagePreview::STATE_REFUSED, 'Left out: a package cannot create users.');

				continue;
			}

			$count   = isset($entry['id']) && $entry['id'] !== '' ? 1 : max(1, (int)($entry['count'] ?? 1));
			$items[] = $this->item('sample data', $collection, PackagePreview::STATE_NEW, sprintf('%d generated', $count));
			$kept[]  = $entry;
		}

		if (array_key_exists('factory', $definition)) {
			$definition['factory'] = $kept;
		}

		return $definition;
	}

	/**
	 * @param array<string,mixed>                                                $definition
	 * @param list<array{type: string, id: string, state: string, note: string}> $items
	 * @param list<string>                                                       $trust
	 *
	 * @return array<string,mixed>
	 */
	private function planAccessGroups(array $definition, array &$items, array &$trust): array
	{
		$kept = [];
		foreach ($this->listOf($definition['accessGroups'] ?? null) as $group) {
			$id = (string)($group['id'] ?? '');
			if ($id === '') {
				continue;
			}

			if ($id === 'admin' || $this->accessGroups->exists($id)) {
				$items[] = $this->item('access group', $id, PackagePreview::STATE_EXISTS, 'Your group is kept as it is. It may allow more, or less, than the package expects.');

				continue;
			}

			$items[] = $this->item('access group', $id, PackagePreview::STATE_NEW, 'Decides what its members may do.');
			$trust[] = sprintf('The access group "%s" decides what its members may read and change.', $id);
			$kept[]  = $group;
		}

		if (array_key_exists('accessGroups', $definition)) {
			$definition['accessGroups'] = $kept;
		}

		return $definition;
	}

	/**
	 * @param array<string,mixed>                                                $definition
	 * @param list<array{type: string, id: string, state: string, note: string}> $items
	 * @param list<string>                                                       $trust
	 *
	 * @return array<string,mixed>
	 */
	private function planTemplates(array $definition, array &$items, array &$trust): array
	{
		$kept = [];
		foreach ($this->listOf($definition['templates'] ?? null) as $template) {
			$id = (string)($template['id'] ?? '');
			if ($id === '') {
				continue;
			}

			if ($this->templates->templateExists($id)) {
				$items[] = $this->item('template', $id, PackagePreview::STATE_EXISTS, 'Your template is kept as it is.');

				continue;
			}

			$items[] = $this->item('template', $id, PackagePreview::STATE_NEW);
			$kept[]  = $template;
		}

		if ($kept !== []) {
			$trust[] = sprintf('Twig templates (%d), which run on this server when a page uses them.', count($kept));
		}
		if (array_key_exists('templates', $definition)) {
			$definition['templates'] = $kept;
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

		return $existing instanceof CollectionData && $this->isAuthSchema($existing->schema, []);
	}

	/** @param array<string,array<string,mixed>> $packageSchemas */
	private function isAuthSchema(string $schemaId, array $packageSchemas, int $depth = 0): bool
	{
		if ($schemaId === '') {
			return false;
		}
		if ($schemaId === self::AUTH_SCHEMA || $this->schemas->isOrInherits($schemaId, self::AUTH_SCHEMA)) {
			return true;
		}

		// A schema the package itself brings, and the site does not have yet.
		$parents = $packageSchemas[$schemaId]['inheritFrom'] ?? [];
		if ($depth > 8 || !is_array($parents)) {
			return false;
		}

		foreach ($parents as $parent) {
			if (is_string($parent) && $this->isAuthSchema($parent, $packageSchemas, $depth + 1)) {
				return true;
			}
		}

		return false;
	}

	/** @return array{type: string, id: string, state: string, note: string} */
	private function item(string $type, string $id, string $state, string $note = ''): array
	{
		return ['type' => $type, 'id' => $id, 'state' => $state, 'note' => $note];
	}

	/** @return list<array<string,mixed>> the entries that are arrays; anything else is dropped */
	private function listOf(mixed $value): array
	{
		return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
	}

	/** @return array<string,array<string,mixed>> */
	private function indexById(mixed $value): array
	{
		$index = [];
		foreach ($this->listOf($value) as $entry) {
			$id = (string)($entry['id'] ?? '');
			if ($id !== '') {
				$index[$id] = $entry;
			}
		}

		return $index;
	}
}
