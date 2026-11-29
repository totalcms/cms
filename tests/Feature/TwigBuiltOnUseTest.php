<?php

declare(strict_types=1);

use DI\Container;
use TotalCMS\Domain\Twig\Service\TwigEngine;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\getJson;

/*
 * The Twig engine is built from every Twig adapter and what each of them
 * needs: about 170 services. A request that renders no template (an image,
 * the REST API, a feed of JSON) must not build it. Until 3.7 two boot steps
 * built it on every request, and the page router, which every request passes
 * through, asked for it in its constructor.
 *
 * The container hands out a PHP 8.4 lazy proxy: holding the engine costs
 * nothing, and the first call on it builds the real one.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
});

/** Whether the container has built a real Twig engine (not just a lazy proxy for one). */
function twigEngineIsBuilt(Container $container): bool
{
	$entries = new ReflectionProperty(Container::class, 'resolvedEntries')->getValue($container);
	$engine  = $entries[TwigEngine::class] ?? null;

	return $engine instanceof TwigEngine && !new ReflectionClass(TwigEngine::class)->isUninitializedLazyObject($engine);
}

test('booting the app does not build the Twig engine', function (): void {
	expect(twigEngineIsBuilt($this->container))->toBeFalse();
});

test('a REST API request does not build the Twig engine', function (): void {
	getJson('/api/collections')->assertOk();

	expect(twigEngineIsBuilt($this->container))->toBeFalse();
});

test('rendering a page builds it', function (): void {
	get('/admin/login');

	expect(twigEngineIsBuilt($this->container))->toBeTrue();
});
