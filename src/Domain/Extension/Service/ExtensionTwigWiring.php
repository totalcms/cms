<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Twig\Adapter\TotalCMSTwigAdapter;
use TotalCMS\Domain\Twig\Extension\TotalCMSTwigExtension;
use TotalCMS\Domain\Twig\Service\CoreAdminAssetRegistrar;
use TotalCMS\Domain\Twig\Service\CoreFrontendAssetRegistrar;
use TotalCMS\Domain\Twig\Service\TwigEngine;

/**
 * What extensions add to Twig, put in when the Twig engine and the `cms`
 * adapter are built (their factories in config/container.php call this).
 *
 * Until 3.7 two boot steps did this, which built the engine and about 170
 * services on every request, images and the REST API included. The engine
 * is built only when something renders, which is always after boot, so the
 * extensions have registered everything by then.
 */
final readonly class ExtensionTwigWiring
{
	public function __construct(
		private ExtensionManager $manager,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Extension Twig functions, filters and globals (a name a core one has is
	 * refused and logged), template namespaces, and the admin nav items and
	 * dashboard widgets as globals.
	 */
	public function wireEngine(TwigEngine $engine, TotalCMSTwigExtension $core): void
	{
		new TwigExtensionRegistrar($this->logger)->filterAndRegister(
			$engine,
			$core,
			$this->manager->getAllTwigFunctions(),
			$this->manager->getAllTwigFilters(),
			$this->manager->getAllTwigGlobals(),
		);

		foreach ($this->manager->getAllTemplatePaths() as $namespace => $templatesDir) {
			$engine->addExtensionTemplatePath($templatesDir, $namespace);
		}

		$globals  = [];
		$navItems = $this->manager->getAllAdminNavItems();
		$widgets  = $this->manager->getAllDashboardWidgets();

		if ($navItems !== []) {
			$globals['extensionNavItems'] = $navItems;
		}

		if ($widgets !== []) {
			$globals['extensionDashWidgets'] = $widgets;
		}

		if ($globals !== []) {
			$engine->registerExtensionItems([], [], $globals);
		}
	}

	/**
	 * Admin and frontend assets for cms.adminAssetsHead/Body() and
	 * cms.assetsHead/Body(): core first, so they render before an extension's.
	 * Leaving core frontend features out of a page happens at render time
	 * (`frontendAssets.except` in tcms.php, or the helpers' options).
	 */
	public function wireAssets(TotalCMSTwigAdapter $adapter): void
	{
		new CoreAdminAssetRegistrar()->register($adapter);
		new CoreFrontendAssetRegistrar()->register($adapter);

		$adminAssets = $this->manager->getAllAdminAssets();
		if ($adminAssets !== []) {
			$adapter->addAdminAssets($adminAssets);
		}

		$frontendAssets = $this->manager->getAllFrontendAssets();
		if ($frontendAssets !== []) {
			$adapter->addFrontendAssets($frontendAssets);
		}
	}
}
