<?php

declare(strict_types=1);

use DI\Container;
use TotalCMS\Domain\Mcp\Resource\Data\McpResourceDefinition;
use TotalCMS\Domain\Mcp\Resource\Service\ResourceRegistry;
use TotalCMS\Domain\Mcp\Tool\Data\McpToolDefinition;
use TotalCMS\Domain\Mcp\Tool\Service\ToolRegistry;

/*
 * The MCP tool registry is built from every core tool and what each of them
 * needs: about 230 services and 360 files. Only an MCP request uses it, so
 * booting the app must not build it. Until 3.7 the boot step that adds
 * extension tools built it on every request, images included, to add none.
 */

/** Boot the app with the fixture extension that adds one MCP tool and one resource. */
function bootWithMcpToolsExtension(): Container
{
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	recursiveCopy(__DIR__ . '/../../fixtures/extensions/test-vendor/mcp-tools', cmsDataDir() . 'extensions/test-vendor/mcp-tools');
	is_dir(cmsDataDir() . '.system') || mkdir(cmsDataDir() . '.system', 0755, true);
	file_put_contents(cmsDataDir() . '.system/extensions.json', json_encode(['test-vendor/mcp-tools' => [
		'enabled'     => true,
		'permissions' => ['mcp:tools' => true, 'mcp:resources' => true],
	]]));

	$app       = bootstrap();
	$container = $app->getContainer();
	assert($container instanceof Container);

	return $container;
}

/** @return list<string> */
function builtEntries(Container $container): array
{
	return array_keys(new ReflectionProperty(Container::class, 'resolvedEntries')->getValue($container));
}

test('booting the app builds neither MCP registry', function (): void {
	$container = bootWithMcpToolsExtension();

	expect(builtEntries($container))->not->toContain(ToolRegistry::class)
		->and(builtEntries($container))->not->toContain(ResourceRegistry::class);
});

test("an extension's MCP tool is in the tool registry when it is first used", function (): void {
	$registry = bootWithMcpToolsExtension()->get(ToolRegistry::class);

	expect($registry->get('acme_ping'))->toBeInstanceOf(McpToolDefinition::class)
		// The core tools are there too.
		->and($registry->get('list_collections'))->toBeInstanceOf(McpToolDefinition::class);
});

test("an extension's MCP resource is in the resource registry when it is first used", function (): void {
	$registry = bootWithMcpToolsExtension()->get(ResourceRegistry::class);

	expect($registry->get('acme://ping'))->toBeInstanceOf(McpResourceDefinition::class);
});
