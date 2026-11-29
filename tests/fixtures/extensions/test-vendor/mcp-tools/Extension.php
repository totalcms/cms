<?php

declare(strict_types=1);

namespace TestVendor\McpTools;

use TotalCMS\Domain\Extension\ExtensionContext;
use TotalCMS\Domain\Extension\ExtensionInterface;

/**
 * Fixture extension with one MCP tool and one MCP resource, for the tests
 * that check an extension's MCP additions reach the registries.
 */
class Extension implements ExtensionInterface
{
	public function register(ExtensionContext $context): void
	{
		$context->registerMcpTool(
			name: 'acme_ping',
			description: 'Answers pong. A test tool.',
			access: 'public',
			handler: fn (): array => ['answer' => 'pong'],
		);

		$context->registerMcpResource(
			uri: 'acme://ping',
			description: 'A test resource.',
			handler: fn (): array => ['answer' => 'pong'],
			access: 'public',
			name: 'acme-ping',
		);
	}

	public function boot(ExtensionContext $context): void
	{
	}
}
