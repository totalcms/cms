<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Plan\Service;

use TotalCMS\Domain\AccessGroup\Service\AccessGroupLister;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Service\Import\FileSource;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageManifest;
use TotalCMS\Domain\Package\Install\Data\PackagePreview;
use TotalCMS\Domain\Package\Plan\Data\ImportChoices;
use TotalCMS\Domain\Package\Plan\Data\PlanDraft;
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
 *  - Its images and files go on the objects it adds, and on no others. A
 *    file of a kind the site refuses as an upload is left out.
 *
 * Somebody importing a file of their own may lift the first two, one at a
 * time, on the review step ({@see ImportChoices}), and may leave out any row
 * of the preview. What needs a row that is left out goes with it.
 *
 * {@see plan()} returns the preview and the definition that will really be
 * imported, with the refused, left-out and already-present parts taken out,
 * so what the operator is shown and what happens cannot differ.
 */
readonly class JumpStartPackagePlanner
{
	private const string AUTH_SCHEMA = 'auth';

	public function __construct(
		private SchemaFetcher $schemas,
		private CollectionFetcher $collections,
		private AccessGroupLister $accessGroups,
		private TemplateFetcher $templates,
		private PackageSchemaPlanner $schemaPlanner,
		private PackageObjectPlanner $objectPlanner,
		private PackageFilePlanner $files,
	) {
	}

	/**
	 * @param array<string,mixed> $definition
	 * @param FileSource|null     $files      the files the package carries, when it is a zip
	 * @param ImportChoices|null  $choices    what the operator chose on the review step; null for a
	 *                                        package from a link, which is never offered the choices
	 * @param ImportTrust         $trust      the trust the import will run with. It only sizes the
	 *                                        plan: the file's images and files are held to the count
	 *                                        and size a package may bring unless the import is trusted
	 *                                        with a whole site. What needs trust is listed in the
	 *                                        preview whoever asks
	 *
	 * @throws PackageException when the package's files are more, or larger, than a package may bring
	 *
	 * @return array{preview: PackagePreview, definition: array<string,mixed>}
	 */
	public function plan(PackageManifest $manifest, array $definition, ?FileSource $files = null, ?ImportChoices $choices = null, ImportTrust $trust = ImportTrust::None): array
	{
		$draft = new PlanDraft($choices ?? new ImportChoices(), $choices instanceof ImportChoices);

		$packageSchemas = $this->indexById($definition['schemas'] ?? null);
		$definition     = $this->schemaPlanner->plan($definition, $packageSchemas, $draft);
		$definition     = $this->planCollections($definition, $packageSchemas, $draft);
		$definition     = $this->objectPlanner->objects($definition, $draft);
		$definition     = $this->files->plan($definition, $files, $draft->items, $draft->warnings, $trust);
		$definition     = $this->objectPlanner->samples($definition, $draft);
		$definition     = $this->planAccessGroups($definition, $draft);
		$definition     = $this->planTemplates($definition, $draft);

		foreach ($manifest->unknownRequirements() as $requirement) {
			$draft->warnings[] = sprintf('This package needs "%s", which this version of Total CMS does not know.', $requirement);
		}

		return [
			'preview'    => new PackagePreview($manifest, $draft->items, array_values(array_unique($draft->trust)), $draft->warnings),
			'definition' => $definition,
		];
	}

	/**
	 * A collection the site already has is taken out of the definition, not
	 * only shown as kept: the importer would refuse a second custom
	 * collection of that name, and would lay a reserved entry's settings
	 * (its URL, its sort order) over the site's own. Only the choice to
	 * replace lets a reserved entry's settings through.
	 *
	 * @param array<string,mixed>               $definition
	 * @param array<string,array<string,mixed>> $packageSchemas
	 *
	 * @return array<string,mixed>
	 */
	private function planCollections(array $definition, array $packageSchemas, PlanDraft $draft): array
	{
		if (!is_array($definition['collections'] ?? null)) {
			return $definition;
		}

		$collections = $definition['collections'];
		if (array_key_exists('custom', $collections)) {
			$collections['custom'] = array_values(array_filter(
				PlanDraft::entries($collections['custom']),
				function (array $collection) use ($packageSchemas, $draft): bool {
					$id     = (string)($collection['id'] ?? '');
					$schema = (string)($collection['schema'] ?? '');
					$needs  = isset($draft->newSchemas[$schema]) ? ["schema:{$schema}"] : [];

					return $id !== '' && $this->offerCollection($id, $collection, $this->isAuthSchema($schema, $packageSchemas), $needs, $draft);
				},
			));
		}
		if (array_key_exists('reserved', $collections)) {
			$collections['reserved'] = array_values(array_filter(
				(array)$collections['reserved'],
				function (mixed $entry) use ($draft): bool {
					$id = is_string($entry) ? $entry : (is_array($entry) ? (string)($entry['id'] ?? '') : '');

					return $id !== '' && $this->offerCollection($id, is_array($entry) ? $entry : [], $id === self::AUTH_SCHEMA, [], $draft, reserved: true);
				},
			));
		}
		$definition['collections'] = $collections;

		return $definition;
	}

	/**
	 * @param array<mixed> $settings the collection as the file has it
	 * @param list<string> $needs
	 *
	 * @return bool whether the file's entry is imported (false: the site keeps its own, or the row is left out)
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	private function offerCollection(string $id, array $settings, bool $isAuth, array $needs, PlanDraft $draft, bool $reserved = false): bool
	{
		$key = "collection:{$id}";
		if ($this->collections->collectionExists($id)) {
			// Only a built-in collection can take a file's settings: the
			// importer has no way to lay a custom collection over another.
			if (!$reserved || !$draft->choices->replace || array_diff_key($settings, ['id' => true]) === []) {
				$draft->note('collection', $id, PackagePreview::STATE_EXISTS, 'Your collection is kept as it is.');

				return false;
			}

			$installed = $draft->offer('collection', $id, PackagePreview::STATE_UPDATE, 'Takes the file\'s settings, such as its URL and sort order. Its objects are not changed.', $key);
			if ($installed) {
				$this->notePublicWriting($id, $settings, $draft);
			}

			return $installed;
		}

		$draft->newCollections[$id] = true;
		if ($isAuth) {
			$draft->authIds[] = $id;
		}
		if (!$draft->offer('collection', $id, PackagePreview::STATE_NEW, $isAuth ? 'People sign in to this collection.' : '', $key, $needs)) {
			return false;
		}

		if ($isAuth) {
			$draft->trust(sprintf('The collection "%s" is one people sign in to.', $id));
		}
		if (SchemaData::isSystemCollection($id)) {
			$draft->trust(sprintf('The collection "%s" runs code.', $id));
		}
		$this->notePublicWriting($id, $settings, $draft);

		return true;
	}

	/**
	 * A collection that arrives letting the public write to it is a door the
	 * person installing did not open, so it is theirs to say yes to. Public
	 * reading is how a blog shows on a site and needs no yes.
	 *
	 * @param array<mixed> $settings
	 */
	private function notePublicWriting(string $id, array $settings, PlanDraft $draft): void
	{
		$operations = is_array($settings['publicOperations'] ?? null) ? $settings['publicOperations'] : [];
		$writing    = array_values(array_intersect(['create', 'update', 'delete'], array_map(static fn (mixed $operation): string => is_string($operation) ? strtolower($operation) : '', $operations)));

		if ($writing !== []) {
			$draft->trust(sprintf('The collection "%s" lets anyone %s objects in it without signing in.', $id, implode(', ', $writing)));
		}
	}

	/**
	 * @param array<string,mixed> $definition
	 *
	 * @return array<string,mixed>
	 */
	private function planAccessGroups(array $definition, PlanDraft $draft): array
	{
		$kept = [];
		foreach (PlanDraft::entries($definition['accessGroups'] ?? null) as $group) {
			$id = (string)($group['id'] ?? '');
			if ($id === '') {
				continue;
			}

			if ($id === 'admin' || $this->accessGroups->exists($id)) {
				$draft->note('access group', $id, PackagePreview::STATE_EXISTS, 'Your group is kept as it is. It may allow more, or less, than the package expects.');

				continue;
			}

			if ($draft->offer('access group', $id, PackagePreview::STATE_NEW, 'Decides what its members may do.', "group:{$id}")) {
				$draft->trust(sprintf('The access group "%s" decides what its members may read and change.', $id));
				$kept[] = $group;
			}
		}

		if (array_key_exists('accessGroups', $definition)) {
			$definition['accessGroups'] = $kept;
		}

		return $definition;
	}

	/**
	 * @param array<string,mixed> $definition
	 *
	 * @return array<string,mixed>
	 */
	private function planTemplates(array $definition, PlanDraft $draft): array
	{
		$kept = [];
		foreach (PlanDraft::entries($definition['templates'] ?? null) as $template) {
			$id = (string)($template['id'] ?? '');
			if ($id === '') {
				continue;
			}

			$exists = $this->templates->templateExists($id);
			if ($exists && !$draft->choices->replace) {
				$draft->note('template', $id, PackagePreview::STATE_EXISTS, 'Your template is kept as it is.');

				continue;
			}

			if ($draft->offer('template', $id, $exists ? PackagePreview::STATE_UPDATE : PackagePreview::STATE_NEW, $exists ? 'Replaces your template.' : '', "template:{$id}")) {
				$kept[] = $template;
			}
		}

		if ($kept !== []) {
			$draft->trust(sprintf('Twig templates (%d), which run on this server when a page uses them.', count($kept)));
		}
		if (array_key_exists('templates', $definition)) {
			$definition['templates'] = $kept;
		}

		return $definition;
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

	/** @return array<string,array<string,mixed>> */
	private function indexById(mixed $value): array
	{
		$index = [];
		foreach (PlanDraft::entries($value) as $entry) {
			$id = (string)($entry['id'] ?? '');
			if ($id !== '') {
				$index[$id] = $entry;
			}
		}

		return $index;
	}
}
