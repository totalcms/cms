<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Service;

use TotalCMS\Domain\Commerce\Service\CommerceGate;
use TotalCMS\Domain\Extension\Service\Install\ExtensionInstaller;
use TotalCMS\Domain\Extension\Service\Install\InstallException;
use TotalCMS\Domain\Extension\Service\Install\InstallPlan;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Package\Data\PackageContents;
use TotalCMS\Domain\Package\Data\PackageInstallResult;
use TotalCMS\Domain\Package\Data\PackageKind;
use TotalCMS\Domain\Package\Data\PackagePreview;
use TotalCMS\Domain\Package\PackageException;

/**
 * Preview and install a package file, whatever it holds. The command line
 * and the admin both come through here, so a package is read, checked and
 * recorded one way.
 *
 * An extension goes to the extension installer and arrives switched off. A
 * JumpStart goes to the JumpStart importer, after JumpStartPackagePlanner has
 * taken out what the site already has and what a package may not bring.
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
	) {
	}

	/**
	 * What installing the file would do. Nothing is written.
	 *
	 * @throws PackageException
	 */
	public function preview(string $path): PackagePreview
	{
		return $this->plan($this->reader->read($path))['preview'];
	}

	/**
	 * @param string $url     the address the file was downloaded from, '' for a file the operator supplied
	 * @param bool   $trusted the operator has seen the preview's trust list and said yes to it;
	 *                        only a super admin or the command line may pass true
	 *
	 * @throws PackageException
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public function install(string $path, string $url = '', bool $trusted = false): PackageInstallResult
	{
		$contents = $this->reader->read($path);
		$planned  = $this->plan($contents);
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
		if ($preview->needsTrust() && !$trusted) {
			throw PackageException::of(PackageException::CONTAINS_CODE, 'This package adds things that run code or decide who gets in. Read what it adds, then confirm that you trust it.');
		}

		$import = $this->jumpStarts->importFromDefinition($planned['definition'], false, $trusted && $preview->needsTrust());
		$result = new PackageInstallResult($contents->manifest, import: $import);
		if ($result->succeeded()) {
			$this->installed->record($contents->manifest, $url, $sha256);
		}

		return $result;
	}

	/** @return array{preview: PackagePreview, definition: array<string,mixed>} */
	private function plan(PackageContents $contents): array
	{
		if ($contents->plan instanceof InstallPlan) {
			return ['preview' => $this->extensionPreview($contents, $contents->plan), 'definition' => []];
		}

		$planned  = $this->planner->plan($contents->manifest, $contents->definition ?? []);
		$preview  = $planned['preview'];
		$warnings = $preview->warnings;
		if (in_array('commerce', $contents->manifest->requires, true) && !$this->commerce->allowed()) {
			$warnings[] = 'This package needs Commerce. ' . $this->commerce->status()->refusal();
		}

		return [
			'preview'    => new PackagePreview($preview->manifest, $preview->items, $preview->trust, $warnings),
			'definition' => $planned['definition'],
		];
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
