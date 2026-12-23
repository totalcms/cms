<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Data;

use TotalCMS\Domain\Extension\Service\Install\InstallPlan;

/**
 * A package that has been read and not yet installed: what kind it is, what
 * it says about itself, and the part an installer needs.
 */
final readonly class PackageContents
{
	/**
	 * @param array<string,mixed>|null $definition the JumpStart definition, for a JumpStart
	 * @param InstallPlan|null         $plan       the extension installer's plan, for an extension
	 */
	public function __construct(
		public PackageManifest $manifest,
		public ?array $definition = null,
		public ?InstallPlan $plan = null,
	) {
	}

	public function kind(): PackageKind
	{
		return $this->manifest->kind;
	}
}
