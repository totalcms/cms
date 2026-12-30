<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Install\Service;

use TotalCMS\Domain\Commerce\Store\Service\CommerceGate;
use TotalCMS\Domain\Extension\Service\Install\ExtensionInstaller;
use TotalCMS\Domain\Extension\Service\Install\InstallException;
use TotalCMS\Domain\Extension\Service\Install\InstallPlan;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageContents;
use TotalCMS\Domain\Package\Install\Data\PackageInstallResult;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Data\PackagePreview;
use TotalCMS\Domain\Package\Install\Repository\InstalledPackages;
use TotalCMS\Domain\Package\Plan\Data\ImportChoices;
use TotalCMS\Domain\Package\Plan\Service\JumpStartPackagePlanner;
use TotalCMS\Domain\Package\Theme\Data\ThemePlan;
use TotalCMS\Domain\Package\Theme\Service\ThemeInstaller;
use TotalCMS\Infrastructure\Filesystem\FileUtils;

/**
 * Preview and install a package file, whatever it holds. The command line
 * and the admin both come through here, so a package is read, checked and
 * recorded one way.
 *
 * An extension goes to the extension installer and arrives switched off. A
 * JumpStart goes to the JumpStart importer, after JumpStartPackagePlanner has
 * taken out what the site already has and what a package may not bring. A
 * theme is stored, and nothing more: `tcms builder:init` builds a site from
 * it, and plans its sample content again against the site as it is then.
 */
readonly class PackageInstaller
{
	public function __construct(
		private PackageReader $reader,
		private JumpStartPackagePlanner $planner,
		private ExtensionInstaller $extensions,
		private JumpStartImporter $jumpStarts,
		private InstalledPackages $installed,
		private CommerceGate $commerce,
		private ThemeInstaller $themes,
	) {
	}

	/**
	 * What installing the file would do. Nothing is written.
	 *
	 * @param ImportChoices|null $choices what the operator chose for a JumpStart of their own;
	 *                                    null holds the file to a package's rules
	 *
	 * @throws PackageException
	 */
	public function preview(string $path, ?ImportChoices $choices = null): PackagePreview
	{
		return $this->plan($this->reader->read($path), $choices)['preview'];
	}

	/**
	 * @param string             $url     the address the file was downloaded from, '' for a file the operator supplied
	 * @param ImportTrust        $trust   Code when the operator has seen the preview's trust list and said
	 *                                    yes to it, which only a super admin or the command line may say;
	 *                                    None until then
	 * @param ImportChoices|null $choices the choices the preview was shown with (JumpStart only)
	 *
	 * @throws PackageException
	 */
	public function install(string $path, string $url = '', ImportTrust $trust = ImportTrust::None, ?ImportChoices $choices = null): PackageInstallResult
	{
		$contents = $this->reader->read($path, $trust);
		$planned  = $this->plan($contents, $choices, $trust);
		$preview  = $planned['preview'];
		$sha256   = (string)hash_file('sha256', $path);

		if ($contents->kind() === PackageKind::Extension) {
			try {
				$result = new PackageInstallResult($contents->manifest, extension: $this->extensions->install($path));
			} catch (InstallException $e) {
				throw PackageException::of($e->codeName, $e->getMessage(), $e);
			}

			$this->installed->record($contents->manifest, $url, $sha256);

			return $result;
		}

		$this->assertRequirements($contents);
		if ($preview->needsTrust() && !$trust->allowsCode()) {
			throw PackageException::of(PackageException::CONTAINS_CODE, 'This package adds things that run code or decide who gets in. Read what it adds, then confirm that you trust it.');
		}

		if ($contents->theme instanceof ThemePlan) {
			$result = new PackageInstallResult($contents->manifest, theme: $this->themes->install($path, $contents->manifest, $contents->theme));
			$this->installed->record($contents->manifest, $url, $sha256);

			return $result;
		}

		// The yes is spent only on a file that asked for one: the command
		// line says yes to every package it installs.
		$import = $this->jumpStarts->importFromDefinition($planned['definition'], false, $preview->needsTrust() ? $trust : ImportTrust::None, $contents->files);
		$result = new PackageInstallResult($contents->manifest, import: $import);
		// A package is recorded; a plain JumpStart file the operator chose (no
		// package id, no link) is an import like any other, and is not.
		if ($result->succeeded() && ($contents->manifest->id !== '' || $url !== '')) {
			$this->installed->record($contents->manifest, $url, $sha256);
		}

		return $result;
	}

	/**
	 * What {@see importTrusted()} would do to the file. Nothing is written.
	 *
	 * @throws PackageException
	 */
	public function previewTrusted(string $path): PackagePreview
	{
		return $this->trustedPlan($path)['preview'];
	}

	/**
	 * Import a JumpStart with a shell's trust: `tcms jumpstart:import <file>`,
	 * for the operator's own export. Schemas and templates the site has are
	 * replaced by the file's, the users in it are created, what runs code is
	 * imported without a second yes, and the file is not held to the sizes of
	 * one somebody uploaded, so it can bring a whole site.
	 *
	 * It runs the plan {@see previewTrusted()} shows, so the dry run and the
	 * import cannot differ. It is not recorded as an installed package: it
	 * is an import like any other.
	 *
	 * @throws PackageException when the file is not a JumpStart, or cannot be read
	 */
	public function importTrusted(string $path): PackageInstallResult
	{
		$planned = $this->trustedPlan($path);

		return new PackageInstallResult(
			$planned['contents']->manifest,
			import: $this->jumpStarts->importFromDefinition($planned['definition'], false, ImportTrust::WholeSite, $planned['contents']->files),
		);
	}

	/**
	 * @throws PackageException
	 *
	 * @return array{contents: PackageContents, preview: PackagePreview, definition: array<string,mixed>}
	 */
	private function trustedPlan(string $path): array
	{
		$contents = $this->reader->read($path, ImportTrust::WholeSite);
		if ($contents->kind() !== PackageKind::JumpStart) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'This file is not a JumpStart. Use tcms theme:install for a theme, or tcms extension:install for an extension.');
		}

		return ['contents' => $contents] + $this->plan($contents, new ImportChoices(replace: true, users: true), ImportTrust::WholeSite);
	}

	/**
	 * The choices are for a JumpStart only. A theme's sample content is
	 * planned as a package's: it is added later, by `tcms builder:init`.
	 *
	 * @return array{preview: PackagePreview, definition: array<string,mixed>}
	 */
	private function plan(PackageContents $contents, ?ImportChoices $choices = null, ImportTrust $trust = ImportTrust::None): array
	{
		if ($contents->plan instanceof InstallPlan) {
			return ['preview' => $this->extensionPreview($contents, $contents->plan), 'definition' => []];
		}

		$planned  = $this->planner->plan($contents->manifest, $contents->definition ?? [], $contents->files, $contents->theme instanceof ThemePlan ? null : $choices, $trust);
		$preview  = $planned['preview'];
		$warnings = $preview->warnings;
		if (in_array('commerce', $contents->manifest->requires, true) && !$this->commerce->allowed()) {
			$warnings[] = 'This package needs Commerce. ' . $this->commerce->status()->refusal();
		}

		if ($contents->theme instanceof ThemePlan) {
			return [
				'preview'    => $this->themePreview($contents, $contents->theme, $planned['definition'], $preview->trust, $warnings),
				'definition' => [],
			];
		}

		return [
			'preview'    => new PackagePreview($preview->manifest, $preview->items, $preview->trust, $warnings),
			'definition' => $planned['definition'],
		];
	}

	/**
	 * A theme's review says what is stored now, and in one line what building
	 * a site from it will add. That line is counted from the sample content
	 * as planned against the site today; `tcms builder:init` plans it again.
	 *
	 * @param array<string,mixed> $definition the theme's sample content, planned
	 * @param list<string>        $trust      what in the sample content needs trust
	 * @param list<string>        $warnings
	 */
	private function themePreview(PackageContents $contents, ThemePlan $theme, array $definition, array $trust, array $warnings): PackagePreview
	{
		$id    = $contents->manifest->id;
		$row   = static fn (string $type, string $state, string $note, string $name = ''): array => ['type' => $type, 'id' => $name, 'state' => $state, 'note' => $note];
		$items = [
			$theme->installed
				? $row('theme', PackagePreview::STATE_UPDATE, sprintf('Replaces version %s. A site already built from it is not changed.', $theme->existingVersion !== '' ? $theme->existingVersion : '?'), $id)
				: $row('theme', PackagePreview::STATE_NEW, sprintf('Stored on this site. Nothing changes until you build a site from it: tcms builder:init %s', $id), $id),
			$row('templates', PackagePreview::STATE_NEW, sprintf('%d Twig %s', $theme->templates, $theme->templates === 1 ? 'template' : 'templates')),
		];
		if ($theme->assets > 0) {
			$items[] = $row('assets', PackagePreview::STATE_NEW, sprintf('%d %s, %s', $theme->assets, $theme->assets === 1 ? 'file' : 'files', FileUtils::formatBytes($theme->assetBytes)));
		}

		$content = $this->contentSummary($definition);
		if ($content !== '') {
			$items[] = $row('sample content', PackagePreview::STATE_NEW, "Added when you build a site from it: {$content}. A theme cannot create users.");
		}
		if ($theme->leftOut > 0) {
			$items[] = $row('other files', PackagePreview::STATE_REFUSED, sprintf('%d left out: a theme holds templates, assets and sample content only.', $theme->leftOut));
		}

		return new PackagePreview(
			$contents->manifest,
			$items,
			['A theme\'s templates and scripts are code. They run on this site, and in your visitors\' browsers, once you build a site from it.', ...$trust],
			$warnings,
		);
	}

	/** @param array<string,mixed> $definition */
	private function contentSummary(array $definition): string
	{
		$collections = is_array($definition['collections'] ?? null) ? $definition['collections'] : [];
		$counts      = [
			['schema', 'schemas', count((array)($definition['schemas'] ?? []))],
			['collection', 'collections', count((array)($collections['custom'] ?? [])) + count((array)($collections['reserved'] ?? []))],
			['page or object', 'pages and objects', count((array)($definition['objects'] ?? []))],
			['image or file', 'images and files', count((array)($definition['files'] ?? []))],
		];

		$parts = [];
		foreach ($counts as [$one, $many, $count]) {
			if ($count > 0) {
				$parts[] = $count === 1 ? "1 {$one}" : "{$count} {$many}";
			}
		}

		return implode(', ', $parts);
	}

	private function extensionPreview(PackageContents $contents, InstallPlan $plan): PackagePreview
	{
		$item = [
			'type'  => 'extension',
			'id'    => $plan->manifest->id,
			'state' => $plan->isUpdate() ? PackagePreview::STATE_UPDATE : PackagePreview::STATE_NEW,
			'note'  => $plan->isUpdate()
				? sprintf('Replaces version %s. Its settings are kept.', $plan->existing->version ?? '?')
				: 'Installed switched off. You enable it after looking at what it does.',
		];

		return new PackagePreview(
			$contents->manifest,
			[$item],
			['An extension is PHP code. It runs on this server once the extension is enabled.'],
			$plan->warnings,
		);
	}

	/**
	 * @throws PackageException
	 */
	private function assertRequirements(PackageContents $contents): void
	{
		$unknown = $contents->manifest->unknownRequirements();
		if ($unknown !== []) {
			throw PackageException::of(PackageException::REQUIREMENT, sprintf('This package needs %s, which this version of Total CMS does not know. Update Total CMS, then install it.', implode(', ', $unknown)));
		}

		if (in_array('commerce', $contents->manifest->requires, true) && !$this->commerce->allowed()) {
			throw PackageException::of(PackageException::REQUIREMENT, 'This package needs Commerce. ' . $this->commerce->status()->refusal());
		}
	}
}
