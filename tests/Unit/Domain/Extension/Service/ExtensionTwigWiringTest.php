<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TotalCMS\Domain\Extension\Data\AdminNavItem;
use TotalCMS\Domain\Extension\Service\ExtensionManager;
use TotalCMS\Domain\Extension\Service\ExtensionTwigWiring;
use TotalCMS\Domain\Twig\Adapter\TotalCMSTwigAdapter;
use TotalCMS\Domain\Twig\Data\FrontendAsset;
use TotalCMS\Domain\Twig\Extension\TotalCMSTwigExtension;
use TotalCMS\Domain\Twig\Service\TwigEngine;

/*
 * What extensions add to Twig, put in when the engine and the `cms` adapter
 * are built. Until 3.7 the boot steps TwigStep and AssetsStep did this.
 */

test('the engine gets extension template namespaces, and nav items as a global', function (): void {
	$manager = $this->createStub(ExtensionManager::class);
	$manager->method('getAllTwigFunctions')->willReturn([]);
	$manager->method('getAllTwigFilters')->willReturn([]);
	$manager->method('getAllTwigGlobals')->willReturn([]);
	$manager->method('getAllTemplatePaths')->willReturn(['a-x' => '/x/templates']);
	// AdminNavItem is final readonly, so PHPUnit cannot double it: a real one.
	$manager->method('getAllAdminNavItems')->willReturn([new AdminNavItem(label: 'Ext')]);
	$manager->method('getAllDashboardWidgets')->willReturn([]);

	$engine = $this->createMock(TwigEngine::class);
	$engine->expects($this->once())->method('addExtensionTemplatePath')->with('/x/templates', 'a-x');
	$engine->expects($this->once())->method('registerExtensionItems')
		->with([], [], $this->callback(fn (array $g): bool => isset($g['extensionNavItems']) && !isset($g['extensionDashWidgets'])));

	new ExtensionTwigWiring($manager, new NullLogger())->wireEngine($engine, $this->createStub(TotalCMSTwigExtension::class));
});

test('the adapter gets core assets, then extension assets', function (): void {
	$extensionAsset = new FrontendAsset('css', 'a.css', 'head');
	$manager        = $this->createStub(ExtensionManager::class);
	$manager->method('getAllAdminAssets')->willReturn([$extensionAsset]);
	$manager->method('getAllFrontendAssets')->willReturn([]);

	// Core admin assets go in first, so the last call carries the extension's.
	$adminCalls = [];
	$adapter    = $this->createMock(TotalCMSTwigAdapter::class);
	$adapter->expects($this->atLeastOnce())->method('addAdminAssets')
		->willReturnCallback(function (array $assets) use (&$adminCalls): void {
			$adminCalls[] = $assets;
		});
	// No extension frontend assets: the one call is the core's.
	$adapter->expects($this->once())->method('addFrontendAssets');

	new ExtensionTwigWiring($manager, new NullLogger())->wireAssets($adapter);

	expect(end($adminCalls))->toBe([$extensionAsset]);
});
