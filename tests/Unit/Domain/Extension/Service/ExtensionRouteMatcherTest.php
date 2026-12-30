<?php

declare(strict_types=1);

use TotalCMS\Domain\Extension\Service\ExtensionRouteMatcher;

function extRoute(string $method, string $path): array
{
	return ['method' => $method, 'path' => $path, 'handler' => $path, 'public' => false, 'permission' => null];
}

test('a static route wins over a placeholder pattern regardless of registration order', function (): void {
	$routes = [extRoute('GET', '/embed/{id}'), extRoute('GET', '/embed/list')];

	expect(ExtensionRouteMatcher::resolve($routes, 'GET', '/embed/list')['route']['path'])->toBe('/embed/list')
		->and(ExtensionRouteMatcher::resolve($routes, 'GET', '/embed/42'))->toBe(['route' => $routes[0], 'params' => ['id' => '42']]);
});

test('method mismatches and unmatched paths resolve to nothing', function (): void {
	$routes = [extRoute('GET', '/s/{id}')];

	expect(ExtensionRouteMatcher::resolve($routes, 'POST', '/s/1'))->toBeNull()
		->and(ExtensionRouteMatcher::resolve($routes, 'GET', '/s/1/extra'))->toBeNull();
});

test('placeholders capture one segment, honor regex constraints, and quote literals', function (): void {
	expect(ExtensionRouteMatcher::matchPath('/items/{id:\d+}', '/items/12'))->toBe(['id' => '12'])
		->and(ExtensionRouteMatcher::matchPath('/items/{id:\d+}', '/items/abc'))->toBeNull()
		->and(ExtensionRouteMatcher::matchPath('/a.b/{x}/{y}', '/a.b/1/2'))->toBe(['x' => '1', 'y' => '2'])
		->and(ExtensionRouteMatcher::matchPath('/a.b/{x}', '/aXb/1'))->toBeNull('the dot is literal, not any-char');
});

test('a constraint can use a quantifier in braces', function (): void {
	expect(ExtensionRouteMatcher::matchPath('/archive/{year:\d{4}}', '/archive/2026'))->toBe(['year' => '2026'])
		->and(ExtensionRouteMatcher::matchPath('/archive/{year:\d{4}}', '/archive/26'))->toBeNull()
		->and(ExtensionRouteMatcher::matchPath('/archive/{year:\d{4}}/{month:\d{1,2}}/{slug}', '/archive/2026/7/hello'))->toBe(['year' => '2026', 'month' => '7', 'slug' => 'hello'])
		->and(ExtensionRouteMatcher::matchPath('/code/{code:[A-Z]{2}-\d{3}}', '/code/AB-123'))->toBe(['code' => 'AB-123']);
});

test('a HEAD request falls back to the matching GET route', function (): void {
	$routes = [extRoute('GET', '/feed'), extRoute('GET', '/files/{id}')];

	expect(ExtensionRouteMatcher::resolve($routes, 'HEAD', '/feed')['route']['path'])->toBe('/feed')
		->and(ExtensionRouteMatcher::resolve($routes, 'HEAD', '/files/7'))->toBe(['route' => $routes[1], 'params' => ['id' => '7']])
		->and(ExtensionRouteMatcher::resolve($routes, 'HEAD', '/missing'))->toBeNull();
});

test('a registered HEAD route wins over the GET fallback', function (): void {
	$routes = [extRoute('GET', '/feed'), extRoute('HEAD', '/feed')];

	expect(ExtensionRouteMatcher::resolve($routes, 'HEAD', '/feed')['route'])->toBe($routes[1]);
});

test('only HEAD falls back to GET', function (): void {
	expect(ExtensionRouteMatcher::resolve([extRoute('GET', '/feed')], 'OPTIONS', '/feed'))->toBeNull();
});
